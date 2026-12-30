<?php

namespace Tests\Feature\Common;

use App\Http\Livewire\Common\CompanyBackupProgress;
use App\Jobs\Banking\CreateTransaction;
use App\Jobs\Document\CreateDocument;
use App\Models\Banking\Account;
use App\Models\Banking\Transaction;
use App\Models\Common\Company;
use App\Models\Common\CompanyBackup;
use App\Models\Common\Contact;
use App\Models\Common\Item;
use App\Models\Common\ItemComponent;
use App\Models\Common\ItemStockMovement;
use App\Models\Common\Media;
use App\Models\Document\Document;
use App\Models\Setting\Category;
use App\Notifications\Common\ExportCompleted;
use App\Notifications\Common\ExportFailed;
use App\Notifications\Common\ImportCompleted;
use App\Notifications\Common\ImportFailed;
use App\Traits\Uploads;
use App\Utilities\CompanyArchive\ArchiveReader;
use App\Utilities\CompanyArchive\ArchiveWriter;
use App\Utilities\CompanyArchive\CompanyExporter;
use App\Utilities\CompanyArchive\CompanyImporter;
use App\Utilities\CompanyArchive\Schema;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\FeatureTestCase;
use ZipArchive;

/**
 * End-to-end round-trip of the export/import utilities: build a company with
 * real records, serialize it to a .zip, restore into a fresh company and assert
 * counts, id remapping and ownership.
 */
class CompanyBackupTest extends FeatureTestCase
{
    use Uploads;

    protected function archivePath(): string
    {
        $dir = storage_path('app/temp');
        File::ensureDirectoryExists($dir);

        return $dir . '/test-company-backup-' . uniqid() . '.zip';
    }

    /**
     * Seed the current company with a spread of related records that exercise
     * FK remapping (contact -> document -> transaction, category, item).
     */
    protected function seedSourceData(): array
    {
        $this->loginAs(null, $this->company);

        $contact = Contact::factory()->customer()->create();
        $item = Item::factory()->create();
        $invoice = Document::factory()->invoice()->create(['contact_id' => $contact->id]);
        $transaction = Transaction::factory()->income()->create([
            'document_id' => $invoice->id,
            'contact_id'  => $contact->id,
        ]);

        return compact('contact', 'item', 'invoice', 'transaction');
    }

    public function testItExportsACompanyToAValidArchive()
    {
        $this->seedSourceData();

        $path = $this->archivePath();

        $writer = new ArchiveWriter();
        $writer->open($path);

        $exporter = new CompanyExporter($this->company->id, $writer);
        $result = $exporter->run();
        $writer->writeManifest(CompanyExporter::buildManifest($this->company->id, $result));
        $writer->close();

        $this->assertFileExists($path);

        $reader = new ArchiveReader();
        $reader->open($path);

        $manifest = $reader->manifest();
        $this->assertEquals('libre-company-archive', $manifest['format']);
        $this->assertEquals($this->company->id, $manifest['company']['original_id']);
        $this->assertGreaterThan(0, $manifest['tables']['documents']);
        $this->assertGreaterThan(0, $manifest['tables']['transactions']);

        // At least one document row streams back out of the archive.
        $docs = iterator_to_array($reader->table('documents'));
        $this->assertNotEmpty($docs);

        $reader->close();
        File::delete($path);
    }

    public function testItRestoresACompanyIntoAFreshCompanyWithRemappedIds()
    {
        $seed = $this->seedSourceData();

        $sourceInvoiceCount = Document::where('company_id', $this->company->id)->count();
        $sourceTxnCount = Transaction::where('company_id', $this->company->id)->count();
        $sourceCategoryCount = Category::where('company_id', $this->company->id)->count();

        // Export.
        $path = $this->archivePath();
        $writer = new ArchiveWriter();
        $writer->open($path);
        $exporter = new CompanyExporter($this->company->id, $writer);
        $result = $exporter->run();
        $writer->writeManifest(CompanyExporter::buildManifest($this->company->id, $result));
        $writer->close();

        // Fresh target company (bare shell, no seeds).
        $target = Company::create(['domain' => '', 'enabled' => 1, 'created_by' => $this->user->id]);
        $target->makeCurrent();

        $reader = new ArchiveReader();
        $reader->open($path);

        $importer = new CompanyImporter($reader, $target->id, $this->user->id);
        DB::transaction(fn () => $importer->importData());
        $importer->restoreFiles();
        $reader->close();

        // Counts round-trip.
        $this->assertEquals(
            $sourceInvoiceCount,
            Document::withoutGlobalScopes()->where('company_id', $target->id)->count()
        );
        $this->assertEquals(
            $sourceTxnCount,
            Transaction::withoutGlobalScopes()->where('company_id', $target->id)->count()
        );
        $this->assertEquals(
            $sourceCategoryCount,
            Category::withoutGlobalScopes()->where('company_id', $target->id)->count()
        );

        // A restored transaction points at a document/contact that ALSO belongs
        // to the target company (ids were remapped, not copied verbatim).
        $txn = Transaction::withoutGlobalScopes()
            ->where('company_id', $target->id)
            ->whereNotNull('document_id')
            ->first();

        $this->assertNotNull($txn);
        $this->assertNotEquals($seed['transaction']->id, $txn->id, 'The restored row must get a fresh id.');

        $doc = Document::withoutGlobalScopes()->find($txn->document_id);
        $this->assertNotNull($doc);
        $this->assertEquals($target->id, $doc->company_id, 'FK must resolve to a row in the new company.');

        // Ownership reassigned to the importing user.
        $this->assertEquals($this->user->id, $txn->created_by);

        File::delete($path);
    }

    public function testRestoreKeepsStockMovementsAndRecipes()
    {
        $kit = Item::factory()->enabled()->create(['type' => 'product', 'track_stock' => false]);
        $part = Item::factory()->enabled()->create(['type' => 'product', 'track_stock' => true]);

        ItemComponent::factory()->forItem($kit)->component($part)->quantity(2)->create();
        ItemStockMovement::factory()->forItem($part)->quantity(10)->create();

        $request = Document::factory()->invoice()->sent()->items()->raw();
        $request['items'][0]['item_id'] = $kit->id;
        $request['items'][0]['quantity'] = 1;
        $this->dispatch(new CreateDocument($request));

        $sourceMovements = DB::table('item_stock_movements')->where('company_id', $this->company->id)->count();
        $this->assertEquals(2, $sourceMovements, 'One adjustment and one movement derived through the kit.');

        // Export.
        $path = $this->archivePath();
        $writer = new ArchiveWriter();
        $writer->open($path);
        $exporter = new CompanyExporter($this->company->id, $writer);
        $result = $exporter->run();
        $writer->writeManifest(CompanyExporter::buildManifest($this->company->id, $result));
        $writer->close();

        // Restore into a bare shell.
        $target = Company::create(['domain' => '', 'enabled' => 1, 'created_by' => $this->user->id]);
        $target->makeCurrent();

        $reader = new ArchiveReader();
        $reader->open($path);

        $importer = new CompanyImporter($reader, $target->id, $this->user->id);
        DB::transaction(fn () => $importer->importData());
        $reader->close();

        $this->assertEquals($sourceMovements, DB::table('item_stock_movements')->where('company_id', $target->id)->count());
        $this->assertEquals(1, DB::table('item_components')->where('company_id', $target->id)->count());

        // The ledger is restored as data, with every item reference pointing into the new company.
        $restored = DB::table('item_stock_movements')->where('company_id', $target->id)->whereNotNull('via_item_id')->first();

        $this->assertNotNull($restored);
        $this->assertEquals($target->id, DB::table('items')->where('id', $restored->item_id)->value('company_id'));
        $this->assertEquals($target->id, DB::table('items')->where('id', $restored->via_item_id)->value('company_id'));
        $this->assertEquals($target->id, DB::table('documents')->where('id', $restored->document_id)->value('company_id'));
        $this->assertEquals(8, Item::withoutGlobalScopes()->find($restored->item_id)->stock_quantity);

        File::delete($path);
    }

    public function testRestoreReplacesShellPlaceholderSettingsSoTheCompanyIsListedOnce()
    {
        $this->seedSourceData();

        $sourceName = setting('company.name');

        $path = $this->archivePath();
        $writer = new ArchiveWriter();
        $writer->open($path);
        $exporter = new CompanyExporter($this->company->id, $writer);
        $result = $exporter->run();
        $writer->writeManifest(CompanyExporter::buildManifest($this->company->id, $result));
        $writer->close();

        // Same shell the controller and company:import build: placeholder
        // settings + the importing user attached.
        $target = Company::create(['domain' => '', 'enabled' => 1, 'created_by' => $this->user->id]);
        $target->makeCurrent();
        setting()->set([
            'company.name'     => trans('company_backups.restoring'),
            'default.currency' => 'USD',
            'default.locale'   => 'en-GB',
        ]);
        setting()->save();
        $this->user->companies()->attach($target->id);

        $reader = new ArchiveReader();
        $reader->open($path);
        $importer = new CompanyImporter($reader, $target->id, $this->user->id);
        DB::transaction(fn () => $importer->importData());
        $reader->close();

        // Placeholders equal to the setting fallback (USD, en-GB) are never
        // stored, so company.name is the one that collides in practice; assert
        // no key at all ends up with two live rows.
        $duplicates = DB::table('settings')
            ->where('company_id', $target->id)
            ->whereNull('deleted_at')
            ->groupBy('key')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('key')
            ->all();
        $this->assertSame([], $duplicates);

        $this->assertSame($sourceName, DB::table('settings')
            ->where('company_id', $target->id)
            ->where('key', 'company.name')
            ->whereNull('deleted_at')
            ->value('value'));

        // The companies list sorts by name via a settings join; a duplicate
        // company.name row would list the restored company twice.
        $this->loginAs(null, $this->company);
        $ids = $this->user->companies()->collect()->pluck('id')->all();
        $this->assertSame(1, count(array_keys($ids, $target->id)));

        File::delete($path);
    }

    public function testRestoreLinksSubcategoriesWhenTheSourceIdsDoNotExistOnTheTarget()
    {
        $this->loginAs(null, $this->company);

        $parent = Category::factory()->expense()->create(['name' => 'Backup parent category']);
        $child = Category::factory()->expense()->create(['name' => 'Backup child category', 'parent_id' => $parent->id]);

        $path = $this->archivePath();
        $writer = new ArchiveWriter();
        $writer->open($path);
        $exporter = new CompanyExporter($this->company->id, $writer);
        $result = $exporter->run();
        $writer->writeManifest(CompanyExporter::buildManifest($this->company->id, $result));
        $writer->close();

        // On another instance the source ids don't exist, so inserting the
        // child with its old parent_id trips the categories.parent_id foreign
        // key (mysql/pgsql). Drop the source rows to reproduce that here.
        DB::table('categories')->where('id', $child->id)->delete();
        DB::table('categories')->where('id', $parent->id)->delete();

        $target = Company::create(['domain' => '', 'enabled' => 1, 'created_by' => $this->user->id]);
        $target->makeCurrent();

        $reader = new ArchiveReader();
        $reader->open($path);
        $importer = new CompanyImporter($reader, $target->id, $this->user->id);
        DB::transaction(fn () => $importer->importData());
        $reader->close();

        $restored = Category::withoutGlobalScopes()
            ->where('company_id', $target->id)
            ->whereIn('name', [$parent->name, $child->name])
            ->pluck('id', 'name');

        $this->assertCount(2, $restored);
        $this->assertEquals(
            $restored[$parent->name],
            Category::withoutGlobalScopes()->find($restored[$child->name])->parent_id
        );

        File::delete($path);
    }

    public function testRestoreKeepsFilesOfTheSameNameNextToTheOriginals()
    {
        Storage::fake('uploads');

        $invoice = $this->seedSourceData()['invoice'];

        foreach (['Monday', 'Tuesday'] as $content) {
            $file = UploadedFile::fake()->createWithContent('receipt.txt', $content);

            $invoice->attachMedia($this->getMedia($file, 'invoices'), 'attachment');

            $this->travel(1)->days();
        }

        $path = $this->archivePath();

        $this->artisan('company:export', ['company' => $this->company->id, '--path' => $path])->assertSuccessful();
        $this->artisan('company:import', ['file' => $path])->assertSuccessful();

        $restored = Document::invoice()->sole();

        $this->assertNotEquals($invoice->id, $restored->id);
        $this->assertSame(['Monday', 'Tuesday'], $restored->getMedia('attachment')->map->contents()->all());

        $this->company->makeCurrent();

        $this->assertSame(['Monday', 'Tuesday'], $invoice->fresh()->getMedia('attachment')->map->contents()->all());

        File::delete($path);
    }

    public function testExportRouteDispatchesAndRedirectsToProgress()
    {
        $this->seedSourceData();

        $response = $this->loginAs(null, $this->company)
            ->get(route('companies.export', $this->company->id));

        $response->assertRedirect();
        $this->assertDatabaseHas('company_backups', [
            'company_id' => $this->company->id,
            'type'       => 'export',
        ]);
    }

    public function testArtisanCommandsRoundTripACompany()
    {
        $this->seedSourceData();

        $sourceInvoices = Document::where('company_id', $this->company->id)->count();
        $path = $this->archivePath();

        $this->artisan('company:export', [
            'company'  => $this->company->id,
            '--path'   => $path,
            '--user'   => $this->user->id,
        ])->assertSuccessful();

        $this->assertFileExists($path);

        $companiesBefore = Company::withoutGlobalScopes()->count();

        $this->artisan('company:import', [
            'file'   => $path,
            '--user' => $this->user->id,
        ])->assertSuccessful();

        // A new company was created and carries the invoices.
        $this->assertEquals($companiesBefore + 1, Company::withoutGlobalScopes()->count());

        $newCompany = Company::withoutGlobalScopes()->orderByDesc('id')->first();
        $this->assertEquals(
            $sourceInvoices,
            Document::withoutGlobalScopes()->where('company_id', $newCompany->id)->count()
        );

        File::delete($path);
    }

    #[DataProvider('getConnections')]
    public function testItShouldBackUpAndRestoreWithoutATimeLimit(string $connection)
    {
        config(['queue.default' => $connection]);

        $this->seedSourceData();

        $timeouts = [];

        Queue::before(function ($event) use (&$timeouts) {
            $timeouts[class_basename($event->job->resolveName())] = $event->job->timeout();
        });

        $backup = $this->restore($this->backUp());

        $this->assertSame(CompanyBackup::STATUS_COMPLETED, $backup->status);
        $this->assertSame(
            Document::where('company_id', $this->company->id)->pluck('document_number')->all(),
            Document::withoutGlobalScopes()->where('company_id', $backup->company_id)->pluck('document_number')->all()
        );

        $this->assertNotified(ImportCompleted::class);

        $this->assertSame(
            ['ExportCompany' => 0, 'CreateMediableForCompanyBackup' => 0, 'ImportCompany' => 0],
            Arr::only($timeouts, ['ExportCompany', 'CreateMediableForCompanyBackup', 'ImportCompany'])
        );
    }

    public function testItShouldLeaveOutEarlierBackupsAndExports(): void
    {
        config(['queue.default' => 'database']);

        Storage::fake('uploads');

        $this->seedSourceData();

        $this->backUp();

        $this->get(route('invoices.export'));
        $this->work();

        $this->loginAs(null, $this->company)->get(route('companies.export', $this->company->id));
        $this->work();

        $this->company->makeCurrent();

        $this->assertCount(1, $this->user->fresh()->getMedia('export'));

        [$first, $second] = $this->user->fresh()->getMedia('company-backup')->map(function ($archive) {
            $zip = new ZipArchive();
            $zip->open(Storage::disk('uploads')->path($archive->getDiskPath()));

            return ['files' => $zip->numFiles] + json_decode($zip->getFromName('manifest.json'), true)['tables'];
        })->all();

        $this->assertSame($first, $second);
        $this->assertSame(1, $second['media']);

        $writer = new ArchiveWriter();
        $writer->open($path = $this->archivePath());
        $exporter = new CompanyExporter($this->company->id, $writer);

        $this->assertSame($exporter->total(), $exporter->run()['processed']);

        $writer->close();
        File::delete($path);
    }

    public function testItShouldRestoreAnArchiveWithEarlierBackups(): void
    {
        Storage::fake('uploads');

        $this->seedSourceData();
        $this->backUp();

        // Backups had the earlier ones in them up to 3.7.1
        $writer = new ArchiveWriter();
        $writer->open($path = $this->archivePath());
        $exporter = new class($this->company->id, $writer) extends CompanyExporter {
            protected function exports()
            {
                return parent::exports()->whereNull('id');
            }
        };
        $writer->writeManifest(CompanyExporter::buildManifest($this->company->id, $result = $exporter->run()));
        $writer->close();

        $this->assertSame(2, $result['counts']['media']);

        $backup = $this->restore(new UploadedFile($path, 'backup.zip', null, null, true));

        $this->assertSame(CompanyBackup::STATUS_COMPLETED, $backup->status);
        $this->assertCount(1, Document::withoutGlobalScopes()->where('company_id', $backup->company_id)->sole()->getMedia('attachment'));
    }

    public function testItShouldDeleteBackupsAndExportsAfterThirtyDays(): void
    {
        Storage::fake('uploads');

        $files = [
            'receipt'           => $this->uploadDaysAgo(90, 'invoices'),
            'old backup'        => $this->uploadDaysAgo(60, 'exports', backup: true),
            'newest backup'     => $this->uploadDaysAgo(40, 'exports', backup: true),
            'unreachable'       => $this->uploadDaysAgo(35, 'exports'),
            'old export'        => $this->uploadDaysAgo(31, 'exports'),
            'recent export'     => $this->uploadDaysAgo(29, 'exports'),
        ];

        Media::whereKey($files['unreachable']->id)->update(['disk' => 'missing']);

        $company = $this->company;
        $this->company = Company::create(['domain' => '', 'enabled' => 1, 'created_by' => $this->user->id]);
        $files['only backup of another company'] = $this->uploadDaysAgo(60, 'exports', backup: true);

        // As company:export leaves it, which saves the file elsewhere
        CompanyBackup::factory()->export()->completed()->create(['company_id' => Company::max('id') + 1]);

        $this->company = $company;

        $this->artisan('company-backups:prune')->assertSuccessful();

        $deleted = ['old backup', 'old export'];

        foreach ($files as $name => $media) {
            $kept = ! in_array($name, $deleted);

            $this->assertSame($kept, Media::withoutGlobalScopes()->whereKey($media->id)->exists(), $name);
            $this->assertSame($kept, Storage::disk('uploads')->exists($media->getDiskPath()), $name);
        }

        $this->assertEqualsCanonicalizing(
            [$files['newest backup']->id, $files['only backup of another company']->id],
            CompanyBackup::exports()->whereNotNull('media_id')->pluck('media_id')->all()
        );

        $this->loginAs(null, $this->company)->get(route('uploads.download', $files['newest backup']->id))->assertOk();

        config(['app.debug' => false]);

        $this->withExceptionHandling()->get(route('uploads.download', $files['old backup']->id))->assertNotFound();
    }

    public function testItShouldKeepAllBackupsWhenTheCleanUpIsOff(): void
    {
        config(['company_backups.retention_days' => 0]);

        Storage::fake('uploads');

        $this->uploadDaysAgo(60, 'exports', backup: true);
        $this->uploadDaysAgo(40, 'exports', backup: true);

        $this->artisan('company-backups:prune')->assertSuccessful();

        $this->assertDatabaseCount('media', 2);
        $this->assertCount(2, Storage::disk('uploads')->allFiles());
    }

    public function testItShouldDeleteOldBackupsEveryDay(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('company-backups:prune')->assertSuccessful();
    }

    #[DataProvider('getConnections')]
    public function testAFailedBackupShouldTellWhyOnce(string $connection)
    {
        config([
            'mediable.default_disk' => 'missing',
            'queue.default' => $connection,
        ]);

        $response = $this->loginAs()->get(route('companies.export', $this->company->id));

        $this->work(failures: 1);

        $backup = CompanyBackup::exports()->sole();

        $response->assertRedirect(route('company-backups.show', $backup->id));

        $this->assertSame(CompanyBackup::STATUS_FAILED, $backup->status);
        $this->assertNotEmpty($backup->error);
        $this->assertNotified(ExportFailed::class, ['message' => $backup->error]);
    }

    #[DataProvider('getConnections')]
    public function testABrokenArchiveShouldLeaveNothingBehindAndTellWhy(string $connection)
    {
        config(['queue.default' => $connection]);

        $this->loginAs();

        $writer = new ArchiveWriter();
        $writer->open($path = $this->archivePath());
        $writer->writeManifest([]);
        $writer->close();

        $this->assertItFails(new UploadedFile($path, 'backup.zip', null, null, true), trans('company_backups.errors.invalid_format'));
    }

    #[DataProvider('getConnections')]
    public function testAFailureAtTheFilesShouldLeaveNothingBehindAndTellWhy(string $connection)
    {
        config(['queue.default' => $connection]);

        $this->seedSourceData();

        $archive = $this->backUp();

        // By then all the records are there
        config(['mediable.default_disk' => 'missing']);

        $this->assertItFails($archive, 'Disk [missing] does not have a configured driver.');
    }

    public function testItShouldGiveUpWhenItsWorkerDies()
    {
        config(['queue.default' => 'database']);

        $this->seedSourceData();

        $archive = $this->backUp();
        $before = $this->countRows();

        $this->get(route('companies.export', $this->company->id));
        $this->post(route('companies.import'), ['backup' => $archive]);

        DB::table('jobs')->update($this->reservedLongAgo());

        $this->work(failures: 2);

        $this->assertSame(2, CompanyBackup::where('status', CompanyBackup::STATUS_FAILED)->count());
        $this->assertSame($before, $this->countRows());
        $this->assertEqualsCanonicalizing(
            [ExportFailed::class, ImportFailed::class],
            $this->user->notifications()->pluck('type')->all()
        );
    }

    public function testItShouldKeepACompanyThatAnotherWorkerHasRestored()
    {
        config(['queue.default' => 'database']);

        $this->seedSourceData();

        $this->post(route('companies.import'), ['backup' => $this->backUp()]);

        // A worker that is busy for that long counts as dead for the others
        DB::table('jobs')->insert($this->reservedLongAgo() + Arr::except((array) DB::table('jobs')->sole(), 'id'));

        $this->work(failures: 1);

        $backup = CompanyBackup::imports()->sole();

        $this->assertSame(CompanyBackup::STATUS_COMPLETED, $backup->status);
        $this->assertDatabaseHas('companies', ['id' => $backup->company_id]);
        $this->assertNotified(ImportCompleted::class);
    }

    #[DataProvider('getWaysToRestore')]
    public function testARestoredCompanyShouldCreateAndSendNothingUntilItIsEnabled(string $way): void
    {
        Storage::fake('uploads');

        $this->loginAs(null, $this->company);

        $schedule = ['recurring_limit' => 'count', 'recurring_limit_count' => 20, 'recurring_started_at' => now()];

        foreach (['invoice' => 'sent', 'bill' => 'received'] as $type => $status) {
            $factory = Document::factory()->$type()->items();

            $this->dispatch(new CreateDocument($schedule + $factory->recurring()->raw()));

            // Gets a reminder in the next days
            $this->dispatch(new CreateDocument(['due_at' => now()->addDays($type == 'bill' ? 4 : 0)] + $factory->$status()->raw()));
        }

        foreach (['income', 'expense'] as $type) {
            $this->dispatch(new CreateTransaction($schedule + Transaction::factory()->$type()->recurring()->raw()));
        }

        $archive = $this->backUp();
        $text = trans('company_backups.messages.import_disabled');

        if ($way == 'page') {
            $backup = $this->restore($archive);
        } else {
            $this->artisan('company:import', ['file' => $archive->getPathname(), '--user' => $this->user->id])
                ->expectsOutputToContain($text)
                ->assertSuccessful();

            $backup = CompanyBackup::imports()->sole();
        }

        $page = route('company-backups.show', [$backup->id, 'company_id' => $this->company->id]);

        $this->loginAs(null, $this->company)->get($page)->assertOk()->assertSee($text);

        // It can be opened meanwhile
        $this->get(route('companies.index'))->assertOk()->assertSee('index-line-actions-switch-company-' . $backup->company_id);
        $this->get(route('invoices.index', ['company_id' => $backup->company_id]))->assertOk();

        $this->company->makeCurrent();

        // Whatever happens from now on comes from the restored company
        $this->company->update(['enabled' => 0]);

        Notification::fake();

        $rows = $this->countRows();

        foreach (range(1, 3) as $day) {
            $this->travel(1)->days();
            $this->runSchedule();
        }

        $this->assertSame($rows, $this->countRows());
        Notification::assertNothingSent();

        $this->company->makeCurrent();

        if ($way == 'page') {
            $progress = new CompanyBackupProgress();
            $progress->mount($backup);
            $progress->enable();
        } else {
            $this->post(route('bulk-actions.action', ['common', 'companies']), ['handle' => 'enable', 'selected' => [$backup->company_id]]);
        }

        $this->get($page)->assertOk()->assertDontSee($text);

        $this->runSchedule();

        // One of each, for that day
        $created = fn ($table, $date) => DB::table($table)->where('company_id', $backup->company_id)->where('parent_id', '<>', 0)
            ->orderBy('type')->get()->map(fn ($row) => $row->type . ' ' . substr($row->$date, 0, 10))->all();

        $today = now()->toDateString();

        $this->assertSame(["bill $today", "invoice $today"], $created('documents', 'issued_at'));
        $this->assertSame(["expense $today", "income $today"], $created('transactions', 'paid_at'));
        $this->assertNotEmpty(Notification::sentNotifications());
    }

    public function testReadersShouldNotEnableARestoredCompany(): void
    {
        $this->company->update(['enabled' => 0]);

        $this->loginAs($this->createColleague('accountant'));

        $progress = new CompanyBackupProgress();
        $progress->mount(CompanyBackup::factory()->import()->completed()->create(['company_id' => $this->company->id]));

        $this->assertThrows(fn () => $progress->enable(), HttpException::class);
        $this->assertFalse($this->company->fresh()->enabled);
    }

    public static function getWaysToRestore(): array
    {
        return ['page' => ['page'], 'command' => ['command']];
    }

    protected function runSchedule(): void
    {
        foreach (['recurring:check', 'reminder:invoice', 'reminder:bill'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }
    }

    public static function getConnections(): array
    {
        return [['sync'], ['database']];
    }

    protected function backUp(): UploadedFile
    {
        $file = $this->getMedia(UploadedFile::fake()->image('receipt.jpg'), 'invoices');

        Document::invoice()->first()->attachMedia($file, 'attachment');

        $this->get(route('companies.export', $this->company->id))->assertRedirect();

        $this->work();

        $this->assertContains(ExportCompleted::class, $this->user->notifications()->pluck('type'));
        $this->user->notifications()->delete();

        $this->loginAs(null, $this->company);

        $archive = $this->user->fresh()->getMedia('company-backup')->sole();

        return new UploadedFile(Storage::disk($archive->disk)->path($archive->getDiskPath()), 'backup.zip', null, null, true);
    }

    protected function uploadDaysAgo(int $days, string $folder, bool $backup = false): Media
    {
        $this->company->makeCurrent();

        $this->travelTo(now()->subDays($days));

        $media = $this->getMedia(UploadedFile::fake()->create('file.zip', 1), $folder);

        if ($backup) {
            CompanyBackup::factory()->export()->completed()->create(['company_id' => $this->company->id, 'media_id' => $media->id]);
        }

        $this->travelBack();

        return $media;
    }

    protected function restore(UploadedFile $archive, int $failures = 0): CompanyBackup
    {
        $response = $this->post(route('companies.import'), ['backup' => $archive]);

        $this->work($failures);

        $backup = CompanyBackup::imports()->sole();

        $response->assertRedirect(route('company-backups.show', $backup->id));

        return $backup;
    }

    protected function assertItFails(UploadedFile $archive, string $reason): void
    {
        $before = $this->countRows();

        $mails = [];

        Event::listen(MessageSent::class, function ($event) use (&$mails) {
            $mails[] = $event->message->getTextBody();
        });

        $backup = $this->restore($archive, failures: 1);

        $this->assertSame([CompanyBackup::STATUS_FAILED, $reason], [$backup->status, $backup->error]);
        $this->assertSame($before, $this->countRows());
        $this->assertEmpty(Storage::disk('local')->allFiles(config('company_backups.staging_path')));

        $this->assertNotified(ImportFailed::class, ['errors' => [$reason]]);
        $this->assertCount(1, $mails);
        $this->assertStringContainsString($reason, $mails[0]);
    }

    protected function countRows(): array
    {
        $tables = ['companies', 'user_companies', ...array_keys(Schema::tables())];

        return array_combine($tables, array_map(fn ($table) => DB::table($table)->count(), $tables));
    }

    protected function reservedLongAgo(): array
    {
        return ['attempts' => 1, 'reserved_at' => now()->subMinutes(2)->timestamp];
    }
}
