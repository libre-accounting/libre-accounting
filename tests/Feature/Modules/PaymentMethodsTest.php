<?php

namespace Tests\Feature\Modules;

use App\Jobs\Banking\CreateTransaction;
use App\Jobs\Document\CreateDocument;
use App\Models\Banking\Transaction;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use Illuminate\Support\Facades\URL;
use Tests\Feature\FeatureTestCase;

class PaymentMethodsTest extends FeatureTestCase
{
    public function testItShouldNotOfferCustomersAMethodOfADisabledModule()
    {
        $this->loginAs();

        setting()->set(['paypal-standard.name' => 'PayPal', 'paypal-standard.customer' => 1]);
        setting()->save();

        $invoice = $this->createInvoice();
        $link = URL::signedRoute('signed.invoices.show', [$invoice->id]);
        $tab = 'tabs-payment-method-paypal-standard-tab';

        $this->actingAsGuest()->get($link)->assertOk()->assertSee($tab);

        $this->artisan('module:disable', ['alias' => 'paypal-standard', 'company' => $this->company->id]);

        $this->actingAsGuest()->get($link)->assertOk()->assertDontSee($tab);

        // An admin sees the same as the customer there, but can still record a payment with it
        $this->loginAs();

        $this->get($link)->assertOk()->assertDontSee($tab);
        $this->get(route('preview.invoices.show', $invoice->id))->assertOk()->assertDontSee($tab);
        $this->get(route('transactions.create', ['type' => 'income']))->assertOk()->assertSee('PayPal');
    }

    public function testItShouldNameButNotOfferAMethodThatIsHiddenFromCustomers()
    {
        $customer = Contact::customer()->first();
        $code = 'offline-payments.bank_transfer.2';

        $this->loginAs($customer->user);

        $invoice = $this->createInvoice(['contact_id' => $customer->id]);

        $this->dispatch(new CreateTransaction(Transaction::factory()->income()->raw([
            'contact_id' => $customer->id,
            'payment_method' => $code,
        ])));

        // The second time, both lists come from the cache
        for ($i = 0; $i < 2; $i++) {
            $this->get(route('portal.payments.index'))->assertOk()->assertSee('Bank Transfer');
            $this->get(route('portal.invoices.show', $invoice->id))->assertOk()->assertDontSee($code);
        }
    }

    protected function createInvoice(array $attributes = [])
    {
        return $this->dispatch(new CreateDocument(Document::factory()->invoice()->sent()->items()->raw($attributes)));
    }
}
