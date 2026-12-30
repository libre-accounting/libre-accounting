<?php

namespace Tests\Feature\Common;

use App\Jobs\Common\CreateMediableForExport;
use App\Jobs\Document\CreateDocument;
use App\Models\Auth\User;
use App\Models\Banking\Transaction;
use App\Models\Common\Contact;
use App\Models\Common\Media;
use App\Models\Document\Document;
use App\Traits\Uploads;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class UploadsTest extends FeatureTestCase
{
    use Uploads;

    protected function setUp(): void
    {
        parent::setUp();

        // The address IdentifyCompany gives the disk
        Storage::fake('uploads', ['url' => url($this->company->id . '/uploads')]);

        $this->loginAs();
        $this->checkPermissions();
    }

    public function testBackupsAndExportsShouldBeForWhoeverMadeThem(): void
    {
        $this->get(route('companies.export', $this->company->id))->assertRedirect();

        $this->company->makeCurrent();

        file_put_contents(storage_path('app/temp/invoices.xlsx'), 'invoices');
        dispatch_sync(new CreateMediableForExport($this->user, 'invoices.xlsx', 'Invoices'));

        $user = $this->user->fresh();
        $files = [$user->getMedia('company-backup')->sole(), $user->getMedia('export')->sole()];

        $others = [$this->customer(), $this->createColleague('accountant'), $this->createColleague('manager')];

        foreach ($files as $file) {
            $this->assertOpens($this->user, $file);

            foreach ($others as $other) {
                $this->assertRefused($other, $file);
            }
        }
    }

    public function testCustomersShouldOpenTheirOwnFilesOnly(): void
    {
        $customer = $this->customer();

        $picture = $this->attach($customer, 'picture');
        $logo = $this->attach($customer->contact, 'logo');

        $payment = Transaction::factory()->income()->create(['contact_id' => $customer->contact->id]);

        // The files their own pages show
        $this->loginAs($customer)->get(route('portal.payments.show', $payment->id))
            ->assertOk()
            ->assertSee(route('uploads.get', $picture->id))
            ->assertSee(route('uploads.get', $logo->id));

        $this->assertOpens($customer, $picture);
        $this->assertOpens($customer, $logo);

        $this->assertRefused($customer, $this->attach($this->user, 'picture'));
        $this->assertRefused($customer, $this->attach($this->company, 'company_logo'));
        $this->assertRefused($customer, $this->attach(Document::factory()->bill()->create(), 'attachment'));
    }

    public function testReadersShouldOpenTheFilesOnTheirPages(): void
    {
        $reader = $this->createColleague('accountant');

        $this->assertOpens($reader, $this->attach($this->user, 'picture'));
        $this->assertOpens($reader, $this->attach($this->customer()->contact, 'logo'));
        $this->assertOpens($reader, $this->attach(Document::factory()->invoice()->create(), 'attachment'));
    }

    public function testFilesShouldStayWhenTheRequestSaysNothingAboutThem(): void
    {
        $vendor = Contact::factory()->vendor()->enabled()->create();
        $logo = $this->attach($vendor, 'logo');

        $user = $this->createColleague('accountant');
        $picture = $this->attach($user, 'picture');

        $this->get(route('vendors.disable', $vendor->id))->assertJson(['success' => true]);
        $this->get(route('users.disable', $user->id))->assertJson(['success' => true]);

        $this->withBasicAuth('test@company.com', '123456')
            ->patchJson("api/contacts/{$vendor->id}?search=type:vendor", ['type' => 'vendor', 'name' => 'New name', 'currency_code' => 'USD'])
            ->assertOk();

        // The receipt of an income, when it turns out to pay an invoice. The window that edits payments there shows no files
        $invoice = $this->dispatch(new CreateDocument(Document::factory()->invoice()->sent()->items()->raw()));
        $income = Transaction::factory()->income()->create(['amount' => 1, 'account_id' => setting('default.account'), 'currency_code' => $invoice->currency_code]);
        $receipt = $this->attach($income, 'attachment');

        $this->post(route('transactions.connect', $income->id), ['data' => ['items' => [['document_id' => $invoice->id]]]])
            ->assertJson(['success' => true]);

        $this->patch(route('modals.documents.document.transactions.update', [$invoice->id, $income->id]), [
            'paid_at' => $income->paid_at->format('Y-m-d H:i:s'),
            'description' => 'Paid in cash',
        ] + $income->only(['type', 'number', 'account_id', 'amount', 'currency_code', 'currency_rate', 'category_id', 'payment_method', 'contact_id']))
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('transactions', ['id' => $income->id, 'document_id' => $invoice->id, 'description' => 'Paid in cash']);

        foreach ([$logo, $picture, $receipt] as $file) {
            $this->assertNotSoftDeleted($file);
        }
    }

    public function testFilesRemovedOnTheFormShouldGo(): void
    {
        $request = Document::factory()->invoice()->sent()->items()->raw();
        $invoice = $this->dispatch(new CreateDocument($request));

        $files = [$this->attach($invoice, 'attachment'), $this->attach($invoice, 'attachment')];

        // As the form sends them: the files that are left, and an empty field once there are none
        $this->patch(route('invoices.update', $invoice->id), $request + ['attachment' => [['id' => $files[1]->id, 'dropzone' => 'edit']]])
            ->assertJson(['success' => true]);

        $this->assertSoftDeleted($files[0]);
        $this->assertNotSoftDeleted($files[1]);

        $this->patch(route('invoices.update', $invoice->id), $request + ['attachment' => ''])->assertJson(['success' => true]);

        $this->assertSoftDeleted($files[1]);
    }

    public function testCompanyLogoShouldBeSavedWithAnInvoice(): void
    {
        $file = fn (string $name) => ['setting' => ['company_logo' => UploadedFile::fake()->image($name . '.png')]];

        foreach (['invoices' => Document::factory()->invoice(), 'recurring-invoices' => Document::factory()->invoice()->recurring()] as $route => $factory) {
            $request = $factory->items()->raw();
            $invoices = DB::table('documents')->count();

            $id = $this->post(route("$route.store"), $request + $file("$route-first"))->assertJson(['success' => true])->json('data.id');

            $this->assertDatabaseCount('documents', $invoices + 1);
            $this->assertCompanyLogo("$route-first");

            // The form sends the details of a logo that stays, and an empty field without one
            $save = fn (array $setting) => $this->patch(route("$route.update", $id), $request + $setting)->assertJson(['success' => true]);

            $save(['setting' => ['company_logo' => ['id' => setting('company.logo'), 'dropzone' => 'edit']]]);
            $this->assertCompanyLogo("$route-first");

            $save($file("$route-second"));
            $this->assertCompanyLogo("$route-second");

            $save(['setting' => ['company_logo' => '']]);
            $this->assertDatabaseMissing('settings', ['company_id' => $this->company->id, 'key' => 'company.logo']);
        }
    }

    public function testCompanyLogoShouldBeCheckedBeforeTheInvoiceIsSaved(): void
    {
        $files = [
            'The logo must be a file of type: pdf, jpeg, jpg, png.' => UploadedFile::fake()->create('logo.docx'),
            'The logo dimensions must be max 1000 x 1000 px.' => UploadedFile::fake()->image('logo.png', 1001, 10),
        ];

        foreach ($files as $message => $file) {
            $this->post(route('invoices.store'), Document::factory()->invoice()->items()->raw() + ['setting' => ['company_logo' => $file]], ['Accept' => 'application/json'])
                ->assertJsonValidationErrors(['setting.company_logo' => $message]);
        }

        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseMissing('settings', ['company_id' => $this->company->id, 'key' => 'company.logo']);

        // Shown under the field
        $this->assertStringContainsString(e("form.errors.get('setting.company_logo')"), $this->get(route('invoices.create'))->getContent());
    }

    #[DataProvider('pictures')]
    public function testReplacedPicturesShouldNotComeBack(string $route, string $field): void
    {
        $model = match ($route) {
            'vendors.update' => Contact::factory()->vendor()->enabled()->create(),
            'users.update' => $this->createColleague('accountant'),
            'portal.profile.update' => $this->customer(),
        };

        $request = $model->only(['name', 'type', 'currency_code']) + [
            'email' => 'someone@company.com',
            'landing_page' => 'dashboard',
            'companies' => [$this->company->id],
            'roles' => $model->roles?->first()->id,
        ];

        if ($route == 'portal.profile.update') {
            $this->loginAs($model);
        }

        $save = fn ($picture) => $this->patch(route($route, $model->id), [$field => $picture] + $request)->assertJson(['success' => true]);
        $shown = fn () => $model->fresh()->$field ? $model->fresh()->$field->filename : null;

        // Up to version 3.7.1 the one behind stayed when a picture was replaced
        $this->attach($model, $field);
        $picture = $this->attach($model, $field);

        // The form sends the details of a picture that stays, and an empty field without one
        $save(['id' => $picture->id, 'dropzone' => 'edit']);
        $this->assertSame($picture->filename, $shown());

        $save(UploadedFile::fake()->image('new.png'));
        $this->assertSame('new', $shown());

        $save('');
        $this->assertNull($shown());
    }

    public static function pictures(): array
    {
        return [
            'a vendor' => ['vendors.update', 'logo'],
            'a user' => ['users.update', 'picture'],
            'a customer in the portal' => ['portal.profile.update', 'picture'],
        ];
    }

    protected function attach($model, string $tag): Media
    {
        $this->company->makeCurrent();

        $file = $this->getMedia(UploadedFile::fake()->image($tag . '.jpg'), $tag);

        $model->attachMedia($file, $tag);

        return $file;
    }

    protected function assertCompanyLogo(string $name): void
    {
        $logo = $this->company->fresh()->company_logo;

        $this->assertSame($name, $logo->filename);
        $this->assertDatabaseHas('settings', ['company_id' => $this->company->id, 'key' => 'company.logo', 'value' => $logo->id]);
    }

    protected function assertOpens(User $user, Media $file): void
    {
        foreach (['get', 'download'] as $link) {
            $this->loginAs($user)->get(route("uploads.$link", $file->id))->assertOk()->assertDownload($file->basename);
        }
    }

    protected function assertRefused(User $user, Media $file): void
    {
        foreach (['get', 'download', 'inline'] as $link) {
            $this->loginAs($user)->get(route("uploads.$link", $file->id))->assertForbidden();
        }
    }
}
