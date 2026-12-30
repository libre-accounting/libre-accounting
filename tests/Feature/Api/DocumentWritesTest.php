<?php

namespace Tests\Feature\Api;

use App\Jobs\Document\CreateDocument;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use App\Models\Setting\Tax;
use Tests\Feature\FeatureTestCase;

class DocumentWritesTest extends FeatureTestCase
{
    public function testCreateShouldTakeTheAmountFromTheLines()
    {
        $document = $this->createInvoice(['amount' => 300]);

        $this->assertEquals(125, $document['amount']);
    }

    public function testCreateWithoutLinesShouldKeepTheAmount()
    {
        $document = $this->createInvoice(['amount' => 80, 'items' => null]);

        $this->assertEquals(80, $document['amount']);
    }

    public function testUpdateWithoutLinesShouldKeepThemAndTheAmount()
    {
        $document = $this->createInvoice();

        $this->api()
            ->patchJson('api/documents/' . $document['id'] . '?search=type:invoice', $this->requiredFields($document) + ['notes' => 'Thanks'])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Thanks')
            ->assertJsonPath('data.amount', 125)
            ->assertJsonCount(2, 'data.items.data');
    }

    public function testUpdateWithLinesShouldReplaceThem()
    {
        $document = $this->createInvoice();

        $this->api()
            ->patchJson('api/documents/' . $document['id'] . '?search=type:invoice', $this->requiredFields($document) + [
                'items' => [['name' => 'Single', 'quantity' => 1, 'price' => 10]],
            ])
            ->assertOk()
            ->assertJsonPath('data.amount', 10)
            ->assertJsonCount(1, 'data.items.data');
    }

    public function testLineDiscountShouldNeedItsType()
    {
        $this->withExceptionHandling();

        $this->api()
            ->postJson('api/documents?search=type:invoice', $this->invoiceRequest([
                'items' => [['name' => 'Line', 'quantity' => 1, 'price' => 100, 'discount' => 10]],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.discount_type');
    }

    public function testNegativeLinesShouldStoreTheOppositeAmounts()
    {
        $tax_ids = [
            Tax::factory()->normal()->enabled()->create(['name' => 'VAT', 'rate' => 21])->id,
            Tax::factory()->withholding()->enabled()->create(['name' => 'Withheld', 'rate' => 15])->id,
        ];

        $percentage = ['discount' => 10, 'discount_type' => 'percentage'];
        $fixed = ['discount' => 10, 'discount_type' => 'fixed'];

        // Discount on each line, discount on the document, totals, amounts of the lines
        $cases = [
            [[], [], ['invoices.sub_total' => 160, 'VAT' => 33.6, 'Withheld' => 24, 'invoices.total' => 169.6], [100, 60]],
            [$percentage, [], ['invoices.sub_total' => 160, 'invoices.item_discount' => 16, 'VAT' => 30.24, 'Withheld' => 21.6, 'invoices.total' => 152.64], [90, 54]],
            [$fixed, [], ['invoices.sub_total' => 160, 'invoices.item_discount' => 20, 'VAT' => 29.4, 'Withheld' => 21, 'invoices.total' => 148.4], [90, 50]],
            [[], $percentage, ['invoices.sub_total' => 160, 'invoices.discount' => 16, 'VAT' => 30.24, 'Withheld' => 21.6, 'invoices.total' => 152.64], [90, 54]],
            [[], $fixed, ['invoices.sub_total' => 160, 'invoices.discount' => 10, 'VAT' => 31.5, 'Withheld' => 22.5, 'invoices.total' => 159], [93.75, 56.25]],
            [$fixed, $fixed, ['invoices.sub_total' => 160, 'invoices.item_discount' => 20, 'invoices.discount' => 10, 'VAT' => 27.3, 'Withheld' => 19.5, 'invoices.total' => 137.8], [83.57, 46.43]],
            // The discount on the document stays positive when only the discounts make the lines negative
            [['discount' => 150] + $fixed, $fixed, ['invoices.sub_total' => 160, 'invoices.item_discount' => 300, 'invoices.discount' => 10, 'VAT' => -31.5, 'Withheld' => -22.5, 'invoices.total' => -159], [-53.57, -96.43]],
        ];

        foreach ($cases as $case => [$line, $document, $totals, $lines]) {
            foreach ([1, -1] as $quantity) {
                $invoice = $this->createInvoice($document + ['items' => [
                    $line + ['name' => 'First', 'quantity' => $quantity, 'price' => 100, 'tax_ids' => $tax_ids],
                    $line + ['name' => 'Second', 'quantity' => $quantity, 'price' => 60, 'tax_ids' => $tax_ids],
                ]]);

                $message = 'Case ' . $case . ', quantity ' . $quantity;
                $expected = array_map(fn ($amount) => $amount * $quantity, $totals);
                $line_taxes = collect($invoice['item_taxes']['data'])->groupBy('name')->map->sum('amount')->all();

                $this->assertEquals($expected, array_column($invoice['totals']['data'], 'amount', 'name'), $message);
                $this->assertEquals([$lines[0] * $quantity, $lines[1] * $quantity], array_column($invoice['items']['data'], 'total'), $message);
                $this->assertEqualsWithDelta(['VAT' => $expected['VAT'], 'Withheld' => $expected['Withheld']], $line_taxes, 0.001, $message);
            }
        }
    }

    public function testLinesThatCancelEachOtherOutShouldLeaveNothingToDiscount()
    {
        $lines = [
            ['name' => 'Sold', 'quantity' => 1, 'price' => 25],
            ['name' => 'Returned', 'quantity' => -1, 'price' => 25],
        ];

        $invoice = $this->createInvoice(['items' => $lines, 'discount' => 10, 'discount_type' => 'fixed']);

        $this->assertEquals(['invoices.sub_total' => 0, 'invoices.total' => 0], array_column($invoice['totals']['data'], 'amount', 'name'));

        // With a discount on one line there is something left, so the invoice has a discount and a subtotal of zero
        $lines[0] += ['discount' => 10, 'discount_type' => 'percentage'];

        $invoice = $this->createInvoice(['items' => $lines, 'discount' => 10, 'discount_type' => 'percentage']);

        $this->assertEquals(-2.25, $invoice['amount']);
        $this->loginAs()->get(route('invoices.show', $invoice['id']))->assertOk();
    }

    public function testEndingARecurringInvoiceShouldKeepItsLines()
    {
        $template = $this->dispatch(new CreateDocument(Document::factory()->invoice()->items()->recurring()->raw()));
        $amount = $template->amount;
        $lines = $template->items()->count();

        $this->loginAs()->get(route('recurring-invoices.end', $template->id))->assertRedirect(route('recurring-invoices.index'));
        $this->assertFlashLevel('success');

        $template->refresh();
        $this->assertEquals($amount, $template->amount);
        $this->assertSame($lines, $template->items()->count());
    }

    public function testTaxShouldShowItsType()
    {
        $tax = Tax::factory()->compound()->create();

        $this->api()->getJson('api/taxes/' . $tax->id)->assertOk()->assertJsonPath('data.type', 'compound');
    }

    protected function createInvoice(array $overrides = []): array
    {
        return $this->api()
            ->postJson('api/documents?search=type:invoice', $this->invoiceRequest($overrides))
            ->assertCreated()
            ->json('data');
    }

    protected function invoiceRequest(array $overrides = []): array
    {
        $contact = Contact::factory()->customer()->enabled()->create();

        return array_filter($overrides + [
            'type' => 'invoice',
            'document_number' => 'INV-API-' . $contact->id,
            'status' => 'draft',
            'issued_at' => now()->format('Y-m-d H:i:s'),
            'due_at' => now()->addDays(14)->format('Y-m-d H:i:s'),
            'currency_code' => default_currency(),
            'currency_rate' => 1,
            'contact_id' => $contact->id,
            'contact_name' => $contact->name,
            'category_id' => setting('default.income_category'),
            'items' => [
                ['name' => 'Two', 'quantity' => 2, 'price' => 50],
                ['name' => 'One', 'quantity' => 1, 'price' => 25],
            ],
        ], fn ($value) => $value !== null);
    }

    protected function requiredFields(array $document): array
    {
        return array_intersect_key($document, array_flip([
            'type', 'document_number', 'status', 'currency_code', 'currency_rate', 'contact_id', 'contact_name', 'category_id',
        ])) + [
            'issued_at' => now()->format('Y-m-d H:i:s'),
            'due_at' => now()->addDays(14)->format('Y-m-d H:i:s'),
        ];
    }

    protected function api()
    {
        return $this->withBasicAuth('test@company.com', '123456');
    }
}
