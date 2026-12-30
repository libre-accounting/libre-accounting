<?php

namespace Tests\Feature\Common;

use App\Abstracts\Export;
use App\Abstracts\Import;
use App\Exports\Common\Items as ItemsExport;
use App\Http\Requests\Document\DocumentTotal as TotalRequest;
use App\Imports\Common\Items as ItemsImport;
use App\Imports\Sales\Invoices\Sheets\InvoiceItemTaxes;
use App\Jobs\Common\DeleteItem;
use App\Jobs\Document\CreateDocument;
use App\Jobs\Document\DeleteDocument;
use App\Models\Common\Contact;
use App\Models\Common\Item;
use App\Models\Document\Document;
use App\Models\Setting\Tax;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\FeatureTestCase;

class DocumentReimportTest extends FeatureTestCase
{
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

        $alpha = Item::factory()->enabled()->create(['name' => 'Alpha']);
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
        ];

        foreach ([
            'invoice'           => 'Sales\Invoices\Invoices',
            'bill'              => 'Purchases\Bills\Bills',
            'invoice-recurring' => 'Sales\RecurringInvoices\RecurringInvoices',
            'bill-recurring'    => 'Purchases\RecurringBills\RecurringBills',
        ] as $type => $class) {
            $ids = array_map(fn ($lines) => $this->createDocument($type, $lines)->id, $documents);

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

    public function testTaxesThatDoNotSayTheirLineShouldGoByTheAmounts()
    {
        $this->loginAs();

        $reduced = $this->createTax('VAT', 10);
        $vat = $this->createTax('VAT', 21);
        $exempt = $this->createTax('Exempt', 0);
        $withholding = $this->createTax('Income tax', 15, 'withholding');

        [$alpha, $beta] = Item::factory()->enabled()->forEachSequence(['name' => 'Alpha'], ['name' => 'Beta'])->create();

        $reimport_taxes = function (array $lines, string $currency) {
            $invoice = $this->createDocument('invoice', $lines, $currency);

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

        $item = Item::factory()->enabled()->create(['type' => 'product']);
        $item->taxes()->create(['company_id' => $this->company->id, 'tax_id' => $exempt->id]);

        Excel::store(new ItemsExport([$item->id]), 'items.xlsx');

        $this->dispatch(new DeleteItem($item));

        (new ItemsImport())->import('items.xlsx');

        $this->assertEquals([$exempt->id], Item::name($item->name)->sole()->taxes->pluck('tax_id')->all());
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

    protected function createTax(string $name, float $rate, string $type = 'normal'): int
    {
        return Tax::factory()->enabled()->create(['name' => $name, 'rate' => $rate, 'type' => $type])->id;
    }

    protected function createDocument(string $type, array $lines, string $currency = 'USD'): Document
    {
        $is_bill = str_starts_with($type, 'bill');

        $contact = Contact::factory()->{$is_bill ? 'vendor' : 'customer'}()->enabled()->create();

        $request = [
            'company_id'        => $this->company->id,
            'type'              => $type,
            'document_number'   => uniqid('RE-'),
            'order_number'      => '-7',
            'status'            => 'draft',
            'issued_at'         => '2026-12-27 00:00:00',
            'due_at'            => '2026-12-27 00:00:00',
            'currency_code'     => $currency,
            'currency_rate'     => 1,
            'category_id'       => setting('default.' . ($is_bill ? 'expense' : 'income') . '_category'),
            'contact_id'        => $contact->id,
            'contact_name'      => $contact->name,
            'contact_email'     => $contact->email,
            'contact_phone'     => '+34600100200',
            'notes'             => '- first line',
            'items'             => array_map(fn ($line) => [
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
            'document'  => collect($document)->only(['document_number', 'order_number', 'amount', 'contact_id', 'contact_phone', 'notes'])->all(),
            'lines'     => $rows('document_items', 'document_id', $document->id, ['item_id', 'name', 'quantity', 'price', 'tax', 'total'])->map(fn ($line) => $values($line) + [
                'taxes' => $rows('document_item_taxes', 'document_item_id', $line->id, ['document_id', 'tax_id', 'name', 'amount'])
                    ->map(fn ($tax) => ['document_id' => $tax->document_id == $document->id] + $values($tax))->all(),
            ])->all(),
            'totals'    => $rows('document_totals', 'document_id', $document->id, ['code', 'name', 'amount', 'sort_order'])->map($values)->all(),
            'schedule'  => $rows('recurring', 'recurable_id', $document->id, ['recurable_type', 'frequency', 'interval', 'started_at', 'limit_by', 'limit_date'])
                ->where('recurable_type', Document::class)->map($values)->values()->all(),
        ])->all();
    }
}
