<?php

namespace Tests\Feature\Common;

use App\Exports\Sales\Customers as CustomersExport;
use App\Jobs\Document\CreateDocument;
use App\Models\Auth\User;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use App\Notifications\Common\ExportCompleted;
use App\Notifications\Common\ImportCompleted;
use App\Utilities\Export;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\FeatureTestCase;

/**
 * Exports and imports on an installation with a queue, handled by the worker that the images start.
 */
class ExcelQueueTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);

        $this->loginAs();
    }

    public function testItShouldDeliverAnExport()
    {
        $invoice = $this->createInvoice();

        $this->get(route('invoices.export'))->assertRedirect();

        $this->work();

        $this->assertSame([$invoice->document_number], $this->getColumn($this->user, 'invoice_number'));
        $this->assertNotified(ExportCompleted::class);
    }

    public function testItShouldNotMixUpExportsOfTheSameSecond()
    {
        $this->travelTo(now()->startOfSecond());

        $colleague = $this->createColleague();

        foreach ([$this->user, $colleague] as $user) {
            $customer = Contact::factory()->customer()->enabled()->create(['name' => 'For ' . $user->email]);

            $this->loginAs($user);

            Export::toExcel(new CustomersExport([$customer->id]), 'Customers');
        }

        $this->work();

        foreach ([$this->user, $colleague] as $user) {
            $this->assertSame(['For ' . $user->email], $this->getColumn($user, 'name'));
        }
    }

    public function testItShouldImport()
    {
        $this->import(public_path('files/import/invoices.xlsx'))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseCount('documents', 0);

        $this->work();

        $numbers = IOFactory::load(public_path('files/import/invoices.xlsx'))->getSheetByName('invoices')->rangeToArray('A2:A100');
        $numbers = array_filter(array_column($numbers, 0));

        $this->assertNotEmpty($numbers);
        $this->assertEqualsCanonicalizing($numbers, Document::invoice()->pluck('document_number')->all());
        $this->assertNotified(ImportCompleted::class, ['total_rows' => count($numbers)]);
    }

    protected function import(string $path)
    {
        return $this->post(route('invoices.import'), [
            'import' => new UploadedFile($path, basename($path), null, null, true),
        ]);
    }

    /**
     * Run the worker as docker/files/supervisord.conf starts it. Installations keep their own copy of its queues.
     */
    protected function work(): void
    {
        preg_match('/queue:work --queue=(\S+)/', file_get_contents(base_path('docker/files/supervisord.conf')), $matches);

        // It's a process of its own, which knows neither the user nor the page
        auth()->forgetUser();
        app()->instance('request', Request::create(config('app.url')));

        Artisan::call('queue:work', [
            '--queue' => $matches[1],
            '--tries' => 1,
            '--memory' => 1024,
            '--stop-when-empty' => true,
        ]);

        $this->assertNull(DB::table('failed_jobs')->value('exception'));
        $this->assertDatabaseCount('jobs', 0);
    }

    protected function getColumn(User $user, string $heading): array
    {
        $media = $user->fresh()->getMedia('export')->sole();

        $sheet = IOFactory::load(Storage::disk($media->disk)->path($media->getDiskPath()))->getSheet(0)->toArray();

        return array_column(array_slice($sheet, 1), array_search($heading, $sheet[0]));
    }

    protected function assertNotified(string $class, array $data = []): void
    {
        $notification = $this->user->notifications()->sole();

        $this->assertSame($class, $notification->type);
        $this->assertSame($data, array_intersect_key($notification->data, $data));
    }

    protected function createInvoice(array $attributes = []): Document
    {
        return $this->dispatchSync(new CreateDocument(Document::factory()->invoice()->items()->raw($attributes)));
    }

    protected function createColleague(): User
    {
        $colleague = $this->user->replicate();
        $colleague->email = 'colleague@example.com';
        $colleague->save();

        $colleague->companies()->attach($this->company->id);

        return $colleague;
    }
}
