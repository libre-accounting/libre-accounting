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
