<?php

namespace Tests\Feature\Portal;

use App\Events\Banking\DocumentTransactionCreating;
use App\Jobs\Banking\CreateBankingDocumentTransaction;
use App\Jobs\Document\CreateDocument;
use App\Models\Document\Document;
use App\Models\Setting\Tax;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FeatureTestCase;

class PaypalStandardTest extends FeatureTestCase
{
    protected string $message = '';

    protected int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAs();
        $this->checkPermissions();

        setting()->set([
            'paypal-standard.name' => 'PayPal',
            'paypal-standard.email' => 'Shop@example.com',
            'paypal-standard.mode' => 'sandbox',
            'paypal-standard.transaction' => 'sale',
        ]);
        setting()->save();

        // PayPal confirms only what it has sent, to the letter
        Http::preventStrayRequests()->fake([
            'https://ipnpb.*paypal.com/cgi-bin/webscr' => fn ($request) => Http::response(
                $request->body() == 'cmd=_notify-validate&' . $this->message ? 'VERIFIED' : 'INVALID',
                $this->status,
            ),
        ]);
    }

    public function testPaymentsShouldBeRecordedOnce(): void
    {
        foreach (['portal' => 'sandbox', 'signed' => 'live'] as $place => $mode) {
            setting()->set('paypal-standard.mode', $mode);
            setting()->save();

            $invoice = $this->createInvoice();
            $form = $this->getForm($place, $invoice);

            // PayPal repeats a message until it gets an answer
            $this->notify($form, $invoice)->assertOk();
            $this->notify($form, $invoice)->assertOk();

            $this->assertRecorded($invoice);
        }

        // It names the main address of the shop's account, whichever one the form has sent
        $invoice = $this->createInvoice();
        $form = $this->getForm('signed', $invoice);

        $this->notify($form, $invoice, ['receiver_email' => 'main@example.com', 'business' => 'shop@example.com'])->assertOk();
        $this->assertRecorded($invoice);

        $hosts = Http::recorded()->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_HOST))->countBy()->all();
        $this->assertSame(['ipnpb.sandbox.paypal.com' => 2, 'ipnpb.paypal.com' => 3], $hosts);
    }

    public function testCustomersShouldComeBackToTheirInvoice(): void
    {
        $invoice = $this->createInvoice();

        foreach (['portal', 'signed'] as $place) {
            $form = $this->getForm($place, $invoice);

            $this->assertSame('1', $form['rm'], 'A POST from another site would sign the customer out');

            foreach ([null, $this->customer()] as $user) {
                $user ? $this->loginAs($user) : $this->actingAsGuest();

                $this->get($form['return'] . '&PayerID=1')->assertOk()->assertSee(route('portal.invoices.show', $invoice->id));
            }

            $this->get($form['cancel_return'])->assertOk()->assertSee($invoice->document_number);
        }
    }

    public function testOnlyTheRightPaymentShouldBeRecorded(): void
    {
        $invoice = $this->createInvoice();
        $form = $this->getForm('signed', $invoice);

        foreach ([
            ['payment_status' => 'Pending'],
            ['receiver_email' => 'customer@example.com'],
            ['mc_gross' => '1.00'],
            ['mc_currency' => 'XXX'],
        ] as $changed) {
            $this->notify($form, $invoice, $changed)->assertOk();
        }

        // Not from PayPal
        $this->post($form['notify_url'], ['payment_status' => 'Completed', 'txn_id' => 'made up'])->assertOk();

        $this->assertDatabaseEmpty('transactions');
        $this->assertSame('sent', $invoice->fresh()->status);

        // A payment pays one invoice, also after somebody has deleted it
        $other = $this->createInvoice();
        $other_form = $this->getForm('signed', $other);

        $this->notify($form, $invoice)->assertOk();
        $this->assertRecorded($invoice);
        $this->notify($other_form, $invoice)->assertOk();

        $invoice->transactions()->sole()->delete();
        $this->notify($other_form, $invoice)->assertOk();

        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame('sent', $other->fresh()->status);
    }

    public function testPaypalShouldRepeatWhatCouldNotBeRecorded(): void
    {
        $invoice = $this->createInvoice();
        $form = $this->getForm('signed', $invoice);

        $this->status = 503;
        $this->notify($form, $invoice)->assertServerError();
        $this->status = 200;

        $broken = true;
        Event::listen(DocumentTransactionCreating::class, function () use (&$broken) {
            throw_if($broken, 'Broken');
        });

        $this->notify($form, $invoice)->assertServerError();
        $this->assertDatabaseEmpty('transactions');
        $broken = false;

        $this->notify($form, $invoice)->assertOk();
        $this->assertRecorded($invoice);
    }

    public function testPaypalShouldBeAskedForWhatIsDue(): void
    {
        $tax = Tax::factory()->enabled()->create(['type' => 'normal', 'rate' => 21]);

        $invoice = $this->createInvoice(['tax_ids' => [$tax->id]], ['discount' => 10, 'discount_type' => 'percentage']);
        $this->assertEquals(108.9, $invoice->amount);

        $form = $this->getForm('portal', $invoice);
        $this->assertSame(['108.9', '1'], [$form['amount_1'], $form['quantity_1']]);
        $this->assertStringContainsString($invoice->document_number, $form['item_name_1']);
        $this->assertArrayNotHasKey('amount_2', $form);

        $this->dispatch(new CreateBankingDocumentTransaction($invoice, ['type' => 'income', 'number' => 'TRA-1', 'amount' => 8.9]));

        $form = $this->getForm('portal', $invoice);
        $this->assertSame('100', $form['amount_1']);

        $this->notify($form, $invoice, ['mc_gross' => '100.00'])->assertOk();

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertEquals([8.9, 100], $invoice->transactions()->orderBy('id')->pluck('amount')->all());
    }

    protected function createInvoice(array $item = [], array $invoice = []): Document
    {
        $contact = $this->customer()->contact;

        return $this->dispatch(new CreateDocument(Document::factory()->invoice()->sent()->raw($invoice + [
            'contact_id' => $contact->id,
            'contact_name' => $contact->name,
            'items' => array_fill(0, 2, $item + ['name' => 'Work', 'quantity' => 1, 'price' => 50]),
        ])));
    }

    protected function getForm(string $place, Document $invoice): array
    {
        $place == 'portal' ? $this->loginAs($this->customer()) : $this->actingAsGuest();

        $html = $this->get(url()->signedRoute("$place.paypal-standard.invoices.show", [$invoice->id]))->assertOk()->json('html');

        preg_match_all('/name="(\w+)" value="([^"]*)"/', $html, $fields);

        return array_map('html_entity_decode', array_combine($fields[1], $fields[2]));
    }

    protected function notify(array $form, Document $invoice, array $changed = []): TestResponse
    {
        // Empty fields, spaces and another charset have to get back to PayPal unchanged
        $fields = $changed + [
            'mc_gross' => '100.00',
            'mc_currency' => $invoice->currency_code,
            'payment_status' => 'Completed',
            'receiver_email' => 'shop@example.com',
            'txn_id' => 'PAYPAL' . $invoice->id,
            'first_name' => "Ren\xE9 ",
            'item_number1' => '',
            'charset' => 'windows-1252',
        ];

        $this->message = http_build_query($fields);

        // PayPal has no login, and nothing but the address tells the company
        $this->actingAsGuest();
        $this->company->forgetCurrent();

        return $this->call('POST', $form['notify_url'], $fields, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $this->message);
    }

    protected function assertRecorded(Document $invoice): void
    {
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->assertEquals([
            'type' => 'income',
            'amount' => 100,
            'currency_code' => $invoice->currency_code,
            'contact_id' => $invoice->contact_id,
            'payment_method' => 'paypal-standard',
            'reference' => 'PAYPAL' . $invoice->id,
        ], $invoice->transactions()->sole()->only([
            'type', 'amount', 'currency_code', 'contact_id', 'payment_method', 'reference',
        ]));
    }
}
