<?php

namespace Tests\Feature\Portal;

use App\Abstracts\Http\PaymentController;
use App\Jobs\Document\CreateDocument;
use App\Models\Banking\Account;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use App\Utilities\Modules;
use Illuminate\Http\Request;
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

        $this->offerOfflinePayments();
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

    public function testCustomersShouldChooseOnlyTheMethodOfTheirPayment(): void
    {
        $customer = $this->customer();
        $foreign = $this->createInvoice('sent', Contact::factory()->customer()->enabled()->create());

        $added = [
            'type' => 'expense',
            'number' => 'changed',
            'account_id' => Account::factory()->enabled()->create()->id,
            'paid_at' => '2020-01-01 00:00:00',
            'amount' => 1,
            'currency_code' => 'EUR',
            'document_id' => $foreign->id,
            'contact_id' => $foreign->contact_id,
            'category_id' => $this->company->categories()->expense()->first()->id,
            'description' => 'changed',
            'reference' => 'changed',
            'recurring_frequency' => 'daily',
        ];

        $this->offerOfflinePayments();

        foreach (['portal', 'signed'] as $place) {
            $invoice = $this->createInvoice('sent', $customer->contact);

            $this->loginAs($customer)->post(
                URL::signedRoute("$place.offline-payments.invoices.confirm", [$invoice->id]),
                ['payment_method' => 'offline-payments.cash.1'] + $added,
            )->assertOk();

            $this->assertPaid($invoice, 'offline-payments.cash.1');
        }

        // Offline Payments passes on the request itself, the other modules call this
        $controller = new class extends PaymentController {
            public $alias = 'paypal-standard';
        };

        $invoice = $this->createInvoice('sent', $customer->contact);

        $controller->setReference($invoice, 'from the gateway');
        $controller->dispatchPaidEvent($invoice, new Request($added));

        $this->assertPaid($invoice, 'paypal-standard', 'from the gateway');

        $this->assertDatabaseCount('transactions', 3);
        $this->assertDatabaseEmpty('recurring');
    }

    public function testCustomersShouldConfirmOfflinePaymentsOnlyWhereTheirPageOffersThem(): void
    {
        $contact = $this->customer()->contact;
        $invoices = [];

        foreach (['sent', 'partial', 'paid', 'cancelled'] as $status) {
            $invoices[$status] = $this->createInvoice($status, $contact);
        }

        $confirm = function (Document $invoice, ?string $method) {
            $codes = [];

            foreach (['portal' => $this->customer(), 'signed' => null] as $place => $customer) {
                $customer ? $this->loginAs($customer) : $this->actingAsGuest();

                $url = URL::signedRoute("$place.offline-payments.invoices.confirm", [$invoice->id]);

                $codes[] = $this->post($url, ['payment_method' => $method])->status();
            }

            return $codes;
        };

        // A new company offers none
        $this->assertSame([403, 403], $confirm($invoices['sent'], 'offline-payments.cash.1'));

        $this->offerOfflinePayments();

        $this->assertSame([403, 403], $confirm($invoices['sent'], null));
        $this->assertSame([403, 403], $confirm($invoices['sent'], 'offline-payments.other.9'));
        $this->assertSame([403, 403], $confirm($invoices['paid'], 'offline-payments.cash.1'));
        $this->assertSame([403, 403], $confirm($invoices['cancelled'], 'offline-payments.cash.1'));

        $this->assertDatabaseEmpty('transactions');
        $this->assertSame('cancelled', $invoices['cancelled']->fresh()->status);

        // The second time it's paid already
        $this->assertSame([200, 403], $confirm($invoices['sent'], 'offline-payments.cash.1'));
        $this->assertSame([200, 403], $confirm($invoices['partial'], 'offline-payments.bank_transfer.2'));
    }

    protected function offerOfflinePayments(): void
    {
        setting()->set('offline-payments.methods', str_replace('"customer":"0"', '"customer":"1"', setting('offline-payments.methods')));

        Modules::clearPaymentMethodsCache();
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

    protected function assertPaid(Document $invoice, string $method, string $reference = null): void
    {
        $this->assertSame('paid', $invoice->fresh()->status);

        $payment = $invoice->transactions()->sole();

        $this->assertNotSame('changed', $payment->number);
        $this->assertTrue($payment->paid_at->isToday());
        $this->assertEquals([
            'type' => 'income',
            'account_id' => setting('default.account'),
            'amount' => $invoice->amount,
            'currency_code' => $invoice->currency_code,
            'contact_id' => $invoice->contact_id,
            'category_id' => $invoice->category_id,
            'description' => null,
            'payment_method' => $method,
            'reference' => $reference,
        ], $payment->only([
            'type', 'account_id', 'amount', 'currency_code', 'contact_id', 'category_id', 'description', 'payment_method', 'reference',
        ]));
    }
}
