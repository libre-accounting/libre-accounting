<?php

namespace Tests\Feature\Common;

use App\Abstracts\Export;
use App\Abstracts\Import;
use App\Exports\Common\Items as ItemsExport;
use App\Exports\Sales\Invoices\Invoices as InvoicesExport;
use App\Http\Requests\Document\Document as DocumentRequest;
use App\Http\Requests\Document\DocumentItem as LineRequest;
use App\Http\Requests\Document\DocumentTotal as TotalRequest;
use App\Imports\Common\Items as ItemsImport;
use App\Imports\Purchases\Bills\Sheets\Bills;
use App\Imports\Purchases\RecurringBills\Sheets\RecurringBills;
use App\Imports\Sales\Invoices\Invoices as InvoicesImport;
use App\Imports\Sales\Invoices\Sheets\InvoiceItems;
use App\Imports\Sales\Invoices\Sheets\InvoiceItemTaxes;
use App\Imports\Sales\Invoices\Sheets\Invoices;
use App\Imports\Sales\RecurringInvoices\Sheets\RecurringInvoices;
use App\Jobs\Banking\CreateBankingDocumentTransaction;
use App\Jobs\Common\DeleteItem;
use App\Jobs\Document\CreateDocument;
use App\Jobs\Document\DeleteDocument;
use App\Models\Common\Contact;
use App\Models\Common\Item;
use App\Models\Document\Document;
use App\Models\Setting\Tax;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\FeatureTestCase;

class DocumentReimportTest extends FeatureTestCase
{
    protected const TYPES = [
        'invoice'           => 'Sales\Invoices\Invoices',
        'bill'              => 'Purchases\Bills\Bills',
        'invoice-recurring' => 'Sales\RecurringInvoices\RecurringInvoices',
        'bill-recurring'    => 'Purchases\RecurringBills\RecurringBills',
    ];

    public function testExportedDocumentsShouldComeBackTheSame()
    {
        Storage::fake('uploads');

        // As deployed, the tests turn it off
        config(['laravel-model-caching.enabled' => true]);

        $this->loginAs();

        // The rate alone or the name alone finds the wrong tax for some of these
        $reduced = $this->createTax('VAT', 10);
        $vat = $this->createTax('VAT', 21);
        $this->createTax('Reverse charge', 0);
        $exempt = $this->createTax('Exempt', 0);
        $this->createTax('Surcharge', 15);
        $withholding = $this->createTax('Income tax', 15, 'withholding');

        $alpha = Item::factory()->enabled()->create(['name' => 'Alpha', 'description' => 'From the catalogue']);
        $beta = Item::factory()->enabled()->create(['name' => 'Beta']);

        // Quantity, price and taxes of the lines
        $documents = [
            [[$alpha, 1, 100, [$vat]]],
            [[$alpha, 1, 100, [$exempt]]],
            [[$alpha, 2, 100, [$reduced]], [$beta, -1, 30, [$vat]]],
            [[$alpha, -1, 100, [$vat]], [$beta, -2, 10.5, [$reduced]]],
            // One item on several lines, with different taxes and with none
            [[$alpha, 1, 10.03, [$vat, $withholding]], [$alpha, -1, 30, []], [$alpha, 5, 40, [$reduced, $withholding]]],
            [[$beta, 1, 100, []], [$alpha, 1, 100, []], [$alpha, 1, 100, [$exempt]]],
            // More lines than a page of a list has rows, with a name, a description and a discount of their own
            array_map(fn ($i) => [$alpha, 1, 100, [$vat, $withholding], [
                'name'          => 'Line ' . $i,
                'description'   => ($i % 3) ? 'Description ' . $i : '',
                'discount'      => $i % 4,
                'discount_type' => ($i < 15) ? 'percentage' : 'fixed',
            ]], range(1, 30)),
        ];

        foreach (static::TYPES as $type => $class) {
            $ids = array_map(fn ($lines) => $this->createDocument($type, $lines, [
                'title'         => 'Title',
                'subheading'    => 'Subheading',
                'footer'        => 'Footer',
                'language'      => str_starts_with($type, 'invoice') ? 'es-ES' : null,
                'discount'      => 12.5,
                'discount_type' => (count($lines) > 1) ? 'percentage' : 'fixed',
            ])->id, $documents);

            if (! str_ends_with($type, '-recurring')) {
                $this->dispatch(new CreateBankingDocumentTransaction(Document::find(end($ids)), [
                    'type'      => ($type == 'bill') ? 'expense' : 'income',
                    'number'    => uniqid('TRA-'),
                    'paid_at'   => '2026-12-27 00:00:00',
                    'amount'    => 100,
                ]));
            }

            // When it was sent or received is taken from here
            DB::table('document_histories')->whereIn('document_id', $ids)->update(['created_at' => '2026-12-27 10:11:12']);

            // Neither in the file nor deleted
            $this->createDocument($type, $documents[0]);

            $before = $this->storedDocuments($type);

            // PostgreSQL returns updated rows after the others
            foreach (['document_items', 'document_item_taxes'] as $table) {
                $first_rows = DB::table($table)->whereIn('document_id', $ids)->groupBy('document_id')->selectRaw('min(id) as id')->pluck('id');

                DB::table($table)->whereIn('id', $first_rows)->update(['updated_at' => now()]);
            }

            $export = 'App\Exports\\' . $class;
            Excel::store(new $export($ids), $type . '.xlsx');

            Document::withoutGlobalScope('App\Scopes\Document')->findMany($ids)->each(fn ($document) => $this->dispatch(new DeleteDocument($document)));

            $this->assertCount(1, $this->storedDocuments($type), $type);

            $import = 'App\Imports\\' . $class;
            (new $import())->import($type . '.xlsx');

            $this->assertCount(count($documents) + 1, $before, $type);
            $this->assertEquals($before, $this->storedDocuments($type), $type);
        }
    }

    public function testExportedPagesShouldHaveAllThatBelongsToTheirDocumentsAndNothingElse()
    {
        $this->loginAs();

        $vat = $this->createTax('VAT', 21);
        $item = Item::factory()->enabled()->create();

        foreach ([
            'invoice'           => ['invoices', 'invoice_number'],
            'bill'              => ['bills', 'bill_number'],
            'invoice-recurring' => ['recurring-invoices', 'invoice_number'],
            'bill-recurring'    => ['recurring-bills', 'bill_number'],
        ] as $type => [$route, $number]) {
            $documents = array_map(fn ($price) => $this->createDocument($type, [[$item, 1, $price, [$vat]], [$item, 1, 5, [$vat]]]), [10, 20, 30]);

            // Totals and taxes have an amount too, but have to stay in their order
            $sheets = $this->exportPage($route, ['limit' => 1, 'page' => 2, 'sort' => 'amount', 'direction' => 'desc']);

            $prefix = str_replace('-', '_', $route);
            $singular = Str::singular($prefix);

            foreach ([$prefix => 1, $singular . '_items' => 2, $singular . '_item_taxes' => 2, $singular . '_histories' => 1, $singular . '_totals' => 3] as $sheet => $count) {
                $this->assertSame(array_fill(0, $count, $documents[1]->document_number), array_column($sheets[$sheet], $number), $sheet);
            }

            $this->assertSame(['sub_total', 'tax', 'total'], array_column($sheets[$singular . '_totals'], 'code'), $type);

            if (str_ends_with($type, '-recurring')) {
                $this->assertSame([$documents[1]->document_number], array_column($sheets['recurring'], $number), $type);
            }

            // Not even the first page of the others
            $sheets = $this->exportPage($route, ['page' => 2]);

            $this->assertSame([], array_merge(...array_values($sheets)), $type);
        }
    }

    public function testExportsOfACompanyWithoutDocumentsShouldBeEmpty()
    {
        $this->loginAs();

        foreach (['invoices', 'bills', 'recurring-invoices', 'recurring-bills'] as $route) {
            $this->assertSame([], array_merge(...array_values($this->exportPage($route, []))), $route);
        }
    }

    public function testExportedPagesOfItemsShouldHaveTheirTaxesAndNoOthers()
    {
        $this->loginAs();

        $taxes = Tax::factory()->normal()->enabled()->count(3)->create();

        [$alpha, $beta] = array_map(function ($name) use ($taxes) {
            $item = Item::factory()->enabled()->create(['name' => $name]);

            $taxes->each(fn ($tax) => $item->taxes()->create(['company_id' => $this->company->id, 'tax_id' => $tax->id]));

            return $item;
        }, ['Alpha', 'Beta']);

        // The sort joins the categories, which have an id too
        foreach ([1 => $alpha, 2 => $beta] as $page => $item) {
            $sheets = $this->exportPage('items', ['limit' => 1, 'page' => $page, 'sort' => 'category.name', 'direction' => 'asc']);

            $this->assertSame([$item->name], array_column($sheets['items'], 'name'));
            $this->assertSame(array_fill(0, 3, $item->name), array_column($sheets['item_taxes'], 'item_name'));
        }
    }

    public function testTaxesThatDoNotSayTheirLineShouldGoByTheAmounts()
    {
        $this->loginAs();

        $reduced = $this->createTax('VAT', 10);
        $vat = $this->createTax('VAT', 21);
        $exempt = $this->createTax('Exempt', 0);
        $withholding = $this->createTax('Income tax', 15, 'withholding');

        [$alpha, $beta] = Item::factory()->enabled()->forEachSequence(['name' => 'Alpha'], ['name' => 'Beta'])->create();

        $reimport_taxes = function (array $lines, string $currency) {
            $invoice = $this->createDocument('invoice', $lines, ['currency_code' => $currency]);

            $before = $this->storedDocuments('invoice');

            $rows = $invoice->item_taxes()->orderBy('id')->get()->map(fn ($item_tax) => [
                'invoice_number'    => $invoice->document_number,
                'item_name'         => $item_tax->item->name,
                'tax_name'          => $item_tax->tax->name,
                'tax_rate'          => $item_tax->tax->rate,
                'amount'            => $item_tax->amount,
            ]);

            $invoice->item_taxes()->delete();

            $import = new InvoiceItemTaxes();
            $rows->each(fn ($row) => $import->model($import->map($row))->save());

            $this->assertEquals($before, $this->storedDocuments('invoice'));
        };

        // The two taxes of the first line are 0.61 and its tax is 0.60
        $reimport_taxes([[$alpha, 1, 10.03, [$vat, $withholding]], [$alpha, -1, 30, []], [$alpha, 5, 40, [$reduced, $withholding]]], 'USD');

        // A tax of zero doesn't change the sum
        $reimport_taxes([[$beta, 1, 100, []], [$alpha, 1, 100, [$vat]], [$alpha, 1, 100, [$exempt]]], 'USD');

        // The two taxes of each line are 7 and its tax is 6, so they never add up
        $reimport_taxes([[$alpha, 1, 103, [$vat, $withholding]], [$alpha, 1, 103, [$vat, $withholding]]], 'JPY');
    }

    public function testExportedItemsShouldKeepTheirTaxes()
    {
        Storage::fake('uploads');

        $this->loginAs();

        [, $exempt] = Tax::factory()->normal()->enabled()->forEachSequence(['name' => 'Reverse charge'], ['name' => 'Exempt'])->create(['rate' => 0]);

        foreach (['product', 'service'] as $type) {
            $item = Item::factory()->enabled()->create(['type' => $type, 'name' => 'A ' . $type]);
            $item->taxes()->create(['company_id' => $this->company->id, 'tax_id' => $exempt->id]);

            // One of the other type can have the same name
            $other = Item::factory()->enabled()->create(['type' => ($type == 'product') ? 'service' : 'product', 'name' => $item->name]);

            Excel::store(new ItemsExport([$item->id]), $type . '.xlsx');

            $this->dispatch(new DeleteItem($item));

            (new ItemsImport())->import($type . '.xlsx');

            $this->assertEquals([$exempt->id], Item::name($item->name)->whereKeyNot($other->id)->sole()->taxes->pluck('tax_id')->all(), $type);
            $this->assertCount(0, $other->taxes()->get(), $type);
        }
    }

    public function testFilesWithoutTheTypeOfTheItemShouldGoByItsName()
    {
        $this->loginAs();

        $import = new InvoiceItems();

        $service = Item::factory()->enabled()->create(['type' => 'service', 'name' => 'Consulting']);

        $this->assertSame($service->id, $import->getItemId(['item_name' => 'Consulting']));
        $this->assertSame($service->id, $import->getItemIdFromName(['item_name' => 'Consulting', 'item_type' => null]));

        // As before, the product where there are both
        $product = Item::factory()->enabled()->create(['type' => 'product', 'name' => 'Consulting']);

        $this->assertSame($product->id, $import->getItemId(['item_name' => 'Consulting']));
        $this->assertSame($service->id, $import->getItemId(['item_name' => 'Consulting', 'item_type' => 'service']));

        $this->assertSame('product', Item::find($import->getItemId(['item_name' => 'New']))->type);
        $this->assertSame('service', Item::find($import->getItemId(['item_name' => 'New service', 'item_type' => 'service']))->type);
    }

    public function testOnlyTextsShouldBeQuotedAndTheImportShouldTakeTheQuoteOff()
    {
        $this->loginAs();

        $export = new class extends Export {
            public function collection()
            {
                return collect();
            }

            public function fields(): array
            {
                return ['value'];
            }
        };

        $import = new class extends Import {
            public function model(array $row)
            {
            }
        };

        foreach (['=1+1', '+34 600 100 200', '+34600100200', '-1+1', '- first line', '@SUM(A1)'] as $text) {
            $this->assertSame(["'" . $text], $export->map((object) ['value' => $text]));
            $this->assertSame($text, $import->map(['value' => "'" . $text])['value']);
        }

        // PostgreSQL returns some numbers as texts
        foreach ([-1, -30.5, '-30.5', -0.0, 100, 'INV-00001', "'quoted'", null] as $value) {
            $this->assertSame([$value], $export->map((object) ['value' => $value]));
            $this->assertSame($value, $import->map(['value' => $value])['value']);
        }

        // Exports used to quote negative numbers too
        $this->assertSame('-30.5', $import->map(['value' => "'-30.5"])['value']);
    }

    public function testTextsThatLookLikeNumbersShouldStayTheSame()
    {
        Storage::fake('uploads');

        $this->loginAs();

        $vat = $this->createTax('VAT', 21);

        foreach (['2026.1' => 10, '2026.10' => 20.5, '12E3' => 30] as $number => $price) {
            $this->createDocument('invoice', [
                [Item::factory()->enabled()->create(), 1, $price, [$vat], ['name' => '1.50', 'description' => '3.0']],
            ], ['document_number' => $number, 'order_number' => '1234567890123456', 'title' => '0.10']);
        }

        $before = $this->storedDocuments('invoice');

        $sheets = $this->exportPage('invoices', []);

        // PostgreSQL returns some numbers as texts, but in the file they have to be numbers
        foreach (['invoice_items' => 'quantity', 'invoice_item_taxes' => 'amount', 'invoice_totals' => 'amount'] as $sheet => $column) {
            $this->assertNotEmpty($sheets[$sheet]);
            $this->assertNotContains('string', array_map(fn ($row) => gettype($row[$column]), $sheets[$sheet]), $sheet);
        }

        $documents = Document::invoice()->get();

        Excel::store(new InvoicesExport($documents->pluck('id')->all()), 'invoices.xlsx');

        $documents->each(fn ($document) => $this->dispatch(new DeleteDocument($document)));

        (new InvoicesImport())->import('invoices.xlsx');

        $this->assertCount(3, $before);
        $this->assertEquals($before, $this->storedDocuments('invoice'));
    }

    public function testFilesWithoutTheNameOfTheTaxShouldGoByItsRate()
    {
        $this->loginAs();

        Tax::query()->delete();

        $import = new InvoiceItemTaxes();

        $id = $import->getTaxId(['tax_rate' => 0]);

        $this->assertDatabaseHas('taxes', ['id' => $id, 'rate' => 0, 'type' => 'normal']);
        $this->assertSame($id, $import->getTaxId(['tax_rate' => 0]));
        $this->assertNotSame($id, $import->getTaxId(['tax_rate' => 21]));
        $this->assertNull($import->getTaxId(['tax_rate' => null]));
        $this->assertNull($import->getTaxId([]));
    }

    public function testTaxesShouldGoByTheirTypeWhereTheFileHasIt()
    {
        $this->loginAs();

        $normal = $this->createTax('Income tax', 15);
        $withholding = $this->createTax('Income tax', 15, 'withholding');

        $import = new InvoiceItemTaxes();

        foreach ([['tax_name' => 'Income tax', 'tax_rate' => 15], ['tax_rate' => 15]] as $row) {
            $this->assertSame($normal, $import->getTaxId($row));
            $this->assertSame($normal, $import->getTaxId($row + ['tax_type' => null]));
            $this->assertSame($normal, $import->getTaxId($row + ['tax_type' => 'normal']));
            $this->assertSame($withholding, $import->getTaxId($row + ['tax_type' => 'withholding']));
        }

        $this->expectException(ValidationException::class);

        $import->getTaxId(['tax_rate' => 15, 'tax_type' => 'unknown']);
    }

    public function testTaxesThatTheCompanyDoesNotHaveShouldGetTheirType()
    {
        Storage::fake('uploads');

        $this->loginAs();

        $this->createTax('VAT', 15);

        foreach (static::TYPES + ['item' => 'Common\Items'] as $type => $class) {
            $tax = $this->createTax('Income tax', 15, 'withholding');

            $item = Item::factory()->enabled()->create();
            $item->taxes()->create(['company_id' => $this->company->id, 'tax_id' => $tax]);

            $model = ($type == 'item') ? $item : $this->createDocument($type, [[$item, 1, 100, [$tax]]]);

            $export = 'App\Exports\\' . $class;
            Excel::store(new $export([$model->id]), $type . '.xlsx');

            $model->delete();
            Tax::whereKey($tax)->delete();

            $import = 'App\Imports\\' . $class;
            (new $import())->import($type . '.xlsx');

            $created = Tax::withholding()->sole();

            $this->assertEquals(['Income tax', 15], [$created->name, $created->rate], $type);
            $this->assertEquals($created->id, DB::table(($type == 'item') ? 'item_taxes' : 'document_item_taxes')->latest('id')->value('tax_id'), $type);

            $created->delete();
        }
    }

    public function testAFailedImportShouldLeaveNothingBehind()
    {
        Storage::fake('uploads');

        // As deployed, the tests turn it off
        config(['laravel-model-caching.enabled' => true]);

        $this->loginAs();

        $item = Item::factory()->enabled()->create();
        $tax = $this->createTax('VAT', 21);

        // The import creates the item for the first line and finds it for the second
        $invoice = $this->createDocument('invoice', [[$item, 1, 100, [$tax]], [$item, 2, 100, [$tax]]]);

        Excel::store(new InvoicesExport([$invoice->id]), 'invoices.xlsx');

        $this->dispatch(new DeleteDocument($invoice));
        $this->dispatch(new DeleteItem($item));

        $path = Storage::disk('uploads')->path('invoices.xlsx');

        // The lines, taxes and histories come before the totals
        $book = IOFactory::load($path);
        $book->getSheetByName('invoice_totals')->setCellValue('D2', 'text');
        IOFactory::createWriter($book, 'Xlsx')->save($path . '.wrong.xlsx');

        $this->importInvoices($path . '.wrong.xlsx')->assertJson(['success' => false]);

        foreach (['documents', 'document_items', 'document_item_taxes', 'document_histories', 'document_totals', 'items'] as $table) {
            $this->assertSame(0, DB::table($table)->whereNull('deleted_at')->count(), $table);
        }

        $this->importInvoices($path)->assertJson(['success' => true]);

        $this->assertEquals(array_fill(0, 2, Item::name($item->name)->sole()->id), Document::invoice()->sole()->items->pluck('item_id')->all());
    }

    public function testLinesShouldGoByTheItemOnlyWhereTheFileHasNothingOfTheirOwn()
    {
        $this->loginAs();

        $invoice = $this->createDocument('invoice', [[Item::factory()->enabled()->create(), 1, 100, []]]);

        $import = new InvoiceItems();

        $older = [
            'invoice_number'    => $invoice->document_number,
            'item_name'         => 'Item',
            'item_description'  => 'From the catalogue',
            'item_type'         => 'product',
            'quantity'          => 1,
            'price'             => 100,
            'total'             => 100,
            'tax'               => 0,
        ];

        foreach ([
            [['Item', 'From the catalogue', 0.0], []],
            [['Item', '', 0.0], ['name' => null, 'description' => null, 'discount_type' => null, 'discount_rate' => null]],
            // Texts like these are numbers in the file
            [['2026', '100', 5.0], ['name' => 2026, 'description' => 100, 'discount_type' => 'fixed', 'discount_rate' => 5]],
        ] as [$expected, $columns]) {
            $line = $import->model($import->map($older + $columns));
            $line->save();

            $this->assertSame($expected, [$line->fresh()->name, $line->fresh()->description, $line->fresh()->discount_rate]);
        }
    }

    public function testOlderDocumentsShouldBeExportedWithTheDiscountThatTheyShow()
    {
        $this->loginAs();

        $item = Item::factory()->enabled()->create();

        foreach (['invoice' => 'invoices', 'bill' => 'bills', 'invoice-recurring' => 'recurring-invoices', 'bill-recurring' => 'recurring-bills'] as $type => $route) {
            foreach ([['percentage', 12.5], ['fixed', 7.77], [null, null]] as [$discount_type, $discount]) {
                $document = $this->createDocument($type, [[$item, 1, 100, []]], ['discount_type' => $discount_type, 'discount' => $discount]);

                // It wasn't stored, only what it came to
                DB::table('documents')->where('id', $document->id)->update(['discount_type' => null, 'discount_rate' => null]);

                $row = $this->exportPage($route, ['search' => $document->document_number])[str_replace('-', '_', $route)][0];

                $this->assertEquals([$discount_type, $discount], [$row['discount_type'], $row['discount_rate']], $type);
            }
        }
    }

    public function testADiscountShouldBeANumberWithAKnownType()
    {
        $documents = array_map(fn ($class) => (new $class())->prepareRules((new DocumentRequest())->rules()), [Invoices::class, Bills::class, RecurringInvoices::class, RecurringBills::class]);

        foreach ([(new LineRequest())->rules(), ...$documents] as $rules) {
            $rules = Arr::only($rules, ['discount_type', 'discount_rate']);

            foreach ([[], ['discount_type' => 'percentage', 'discount_rate' => 10], ['discount_type' => 'fixed', 'discount_rate' => 2.5]] as $discount) {
                $this->assertTrue(Validator::make($discount, $rules)->passes(), json_encode($discount));
            }

            foreach ([['discount_rate' => 10], ['discount_type' => 'percent', 'discount_rate' => 10], ['discount_type' => 'fixed', 'discount_rate' => 'text']] as $discount) {
                $this->assertTrue(Validator::make($discount, $rules)->fails(), json_encode($discount));
            }
        }
    }

    public function testATotalShouldBeANumber()
    {
        $rules = ['amount' => (new TotalRequest())->rules()['amount']];

        foreach ([0, -121, 121.5, '-121'] as $amount) {
            $this->assertTrue(Validator::make(['amount' => $amount], $rules)->passes(), var_export($amount, true));
        }

        foreach ([null, '', 'text', "'-121"] as $amount) {
            $this->assertTrue(Validator::make(['amount' => $amount], $rules)->fails(), var_export($amount, true));
        }
    }

    /**
     * Get the rows of every sheet in the file that the "Export" link of a list downloads.
     */
    protected function exportPage(string $route, array $page): array
    {
        $file = $this->get(route($route . '.export', $page))->assertOk()->baseResponse->getFile();

        return collect(IOFactory::load($file->getPathname())->getAllSheets())->mapWithKeys(function ($sheet) {
            $rows = $sheet->toArray(null, false, false);
            $headings = array_shift($rows);

            return [$sheet->getTitle() => array_map(fn ($row) => array_combine($headings, $row), $rows)];
        })->all();
    }

    protected function importInvoices(string $path): TestResponse
    {
        // Only one import a minute is allowed
        return $this->withoutMiddleware(ThrottleRequests::class)
            ->post(route('invoices.import'), ['import' => new UploadedFile($path, 'invoices.xlsx', null, null, true)]);
    }

    protected function createTax(string $name, float $rate, string $type = 'normal'): int
    {
        return Tax::factory()->enabled()->create(['name' => $name, 'rate' => $rate, 'type' => $type])->id;
    }

    protected function createDocument(string $type, array $lines, array $attributes = []): Document
    {
        $is_bill = str_starts_with($type, 'bill');

        // Not everybody has an email
        $contact = Contact::factory()->{$is_bill ? 'vendor' : 'customer'}()->enabled()->create((count($lines) > 1) ? ['email' => null] : []);

        $request = $attributes + [
            'company_id'        => $this->company->id,
            'type'              => $type,
            'document_number'   => uniqid('RE-'),
            'order_number'      => '-7',
            'status'            => 'draft',
            'issued_at'         => '2026-12-27 00:00:00',
            'due_at'            => '2026-12-27 00:00:00',
            'currency_code'     => 'USD',
            'currency_rate'     => 1,
            'category_id'       => setting('default.' . ($is_bill ? 'expense' : 'income') . '_category'),
            'contact_id'        => $contact->id,
            'contact_name'      => $contact->name,
            'contact_email'     => $contact->email,
            'contact_phone'     => '+34600100200',
            'notes'             => '- first line',
            'items'             => array_map(fn ($line) => ($line[4] ?? []) + [
                'item_id'   => $line[0]->id,
                'name'      => $line[0]->name,
                'quantity'  => $line[1],
                'price'     => $line[2],
                'tax_ids'   => $line[3],
            ], $lines),
        ];

        if (str_ends_with($type, '-recurring')) {
            $request += [
                'recurring_frequency'   => 'monthly',
                'recurring_started_at'  => '2026-12-27 00:00:00',
                'recurring_limit'       => 'date',
                'recurring_limit_date'  => '2027-06-30 00:00:00',
            ];
        }

        return $this->dispatch(new CreateDocument($request));
    }

    protected function storedDocuments(string $type): array
    {
        $rows = fn ($table, $column, $id, $columns) => DB::table($table)
            ->where($column, $id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', ...$columns]);

        // The ids of the rows are new after an import
        $values = fn ($row) => collect($row)->except('id')->all();

        return DB::table('documents')->where('type', $type)->whereNull('deleted_at')->orderBy('document_number')->get()->map(fn ($document) => [
            'document'  => collect($document)->only([
                'document_number', 'order_number', 'status', 'amount', 'language', 'contact_id', 'contact_phone', 'title', 'subheading', 'notes', 'footer', 'discount_type', 'discount_rate',
            ])->all(),
            'lines'     => $rows('document_items', 'document_id', $document->id, ['item_id', 'name', 'description', 'quantity', 'price', 'tax', 'total', 'discount_rate'])->map(fn ($line) => $values($line) + [
                // Without a discount it doesn't matter
                'discount_type' => ($line->discount_rate != 0) ? DB::table('document_items')->where('id', $line->id)->value('discount_type') : null,
                'taxes' => $rows('document_item_taxes', 'document_item_id', $line->id, ['document_id', 'tax_id', 'name', 'amount'])
                    ->map(fn ($tax) => ['document_id' => $tax->document_id == $document->id] + $values($tax))->all(),
            ])->all(),
            'totals'    => $rows('document_totals', 'document_id', $document->id, ['code', 'name', 'amount', 'sort_order'])->map($values)->all(),
            'histories' => $rows('document_histories', 'document_id', $document->id, ['status', 'notify', 'description', 'created_at'])->map($values)->all(),
            'payments'  => $rows('transactions', 'document_id', $document->id, ['type', 'number', 'paid_at', 'amount', 'account_id', 'contact_id', 'category_id', 'payment_method'])->map($values)->all(),
            'schedule'  => $rows('recurring', 'recurable_id', $document->id, ['recurable_type', 'frequency', 'interval', 'started_at', 'limit_by', 'limit_date'])
                ->where('recurable_type', Document::class)->map($values)->values()->all(),
        ])->all();
    }
}
