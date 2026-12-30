<?php

namespace Tests\Feature\Portal;

use App\Jobs\Document\CreateDocument;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use Illuminate\Support\Facades\URL;
use Tests\Feature\FeatureTestCase;

class InvoicesTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAs();
        $this->checkPermissions();
    }

    public function testCustomersShouldOpenTheirIssuedInvoicesOnly(): void
    {
        $customer = $this->customer();

        // An email may still link to a cancelled one
        foreach (['sent', 'viewed', 'partial', 'paid', 'cancelled'] as $status) {
            $invoice = $this->createInvoice($status, $customer->contact);

            $this->loginAs($customer)->assertPages(200, 'portal', $invoice);
        }

        $draft = $this->createInvoice('draft', $customer->contact);
        $foreign = $this->createInvoice('sent', Contact::factory()->customer()->enabled()->create());

        $this->loginAs($customer)->assertPages(403, 'portal', $draft);
        $this->loginAs($customer)->assertPages(403, 'portal', $foreign);
    }

    public function testTheDashboardShouldShowIssuedInvoicesOnly(): void
    {
        $customer = $this->customer();
        $numbers = [];

        foreach (['sent', 'draft', 'cancelled'] as $status) {
            $numbers[$status] = $this->createInvoice($status, $customer->contact)->document_number;
        }

        $this->loginAs($customer)->get(route('portal.dashboard'))
            ->assertOk()
            ->assertSee($numbers['sent'])
            ->assertDontSee($numbers['draft'])
            ->assertDontSee($numbers['cancelled']);
    }

    public function testDraftsShouldOpenByTheirLinkAndInThePreview(): void
    {
        $customer = $this->customer();
        $draft = $this->createInvoice('draft', $customer->contact);

        $this->actingAsGuest()->assertPages(200, 'signed', $draft);
        $this->loginAs($customer)->assertPages(200, 'signed', $draft);
        $this->loginAs()->assertPages(200, 'signed', $draft);
        $this->loginAs()->assertPages(200, 'preview', $draft);
    }

    public function testCustomersShouldPayOnlyInvoicesThatTheyCanOpen(): void
    {
        $customer = $this->customer();
        $payment = ['payment_method' => 'offline-payments.cash.1', 'type' => 'income'];

        $invoices = [
            $this->createInvoice('draft', $customer->contact),
            $this->createInvoice('sent', Contact::factory()->customer()->enabled()->create()),
        ];

        $this->loginAs($customer);

        foreach ($invoices as $invoice) {
            $this->get(route('portal.offline-payments.invoices.show', [$invoice->id] + $payment))->assertForbidden();
            $this->get(route('portal.paypal-standard.invoices.show', $invoice->id))->assertForbidden();
            $this->post(route('portal.offline-payments.invoices.confirm', $invoice->id), $payment)->assertForbidden();
        }

        $this->assertDatabaseEmpty('transactions');

        // A shared link takes payments from whoever has it
        $this->actingAsGuest();

        foreach ($invoices as $invoice) {
            $this->post(URL::signedRoute('signed.offline-payments.invoices.confirm', [$invoice->id]), $payment)->assertOk();

            $this->assertSame('paid', $invoice->fresh()->status);
        }
    }

    protected function createInvoice(string $status, Contact $contact): Document
    {
        return $this->dispatch(new CreateDocument(Document::factory()->invoice()->items()->raw([
            'status' => $status,
            'contact_id' => $contact->id,
            'contact_name' => $contact->name,
        ])));
    }

    protected function assertPages(int $code, string $place, Document $invoice): void
    {
        foreach (['show', 'print', 'pdf', 'finish'] as $page) {
            // Only the signed routes look at the signature
            $response = $this->get(URL::signedRoute("$place.invoices.$page", [$invoice->id]));

            $this->assertSame($code, $response->status(), "$place $page, $invoice->status");
        }
    }
}
