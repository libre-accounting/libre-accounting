<?php

namespace App\Http\Controllers\Portal;

use App\Events\Document\PaymentReceived;
use App\Models\Document\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Modules\PaypalStandard\Http\Controllers\Payment;

/**
 * Takes the place of the module's controller, which asks PayPal to confirm an empty message and so records nothing.
 *
 * @see \App\Providers\Binding
 */
class PaypalStandard extends Payment
{
    /**
     * PayPal has no login, so its address has to be a signed one, also in the portal.
     */
    public function getConfirmUrl($invoice)
    {
        return URL::signedRoute('signed.paypal-standard.invoices.confirm', [$invoice->id]);
    }

    public function getReturnUrl($invoice)
    {
        return URL::signedRoute('signed.invoices.finish', [$invoice->id]);
    }

    /**
     * Any error in here makes PayPal send its message again, for up to four days.
     *
     * @see https://developer.paypal.com/api/nvp-soap/ipn/IPNImplementation/
     */
    public function confirm(Document $invoice, Request $request)
    {
        $host = ($this->setting['mode'] == 'live') ? 'ipnpb.paypal.com' : 'ipnpb.sandbox.paypal.com';

        // It confirms only what it has sent, to the letter
        $answer = Http::withBody('cmd=_notify-validate&' . $request->getContent(), 'application/x-www-form-urlencoded')
            ->post("https://$host/cgi-bin/webscr")
            ->throw()
            ->body();

        if (! empty($this->setting['debug'])) {
            $this->logger->info('PAYPAL_STANDARD :: IPN REQUEST: ' . $request->getContent());
            $this->logger->info('PAYPAL_STANDARD :: IPN RESPONSE: ' . $answer);
        }

        // PayPal names the main address of the account and the one that the form has sent
        $receivers = array_map('strtolower', array_filter($request->only(['receiver_email', 'business'])));

        // One at a time, since the same payment may arrive twice at once
        $result = Cache::lock('paypal-standard.' . $invoice->company_id, 60)->block(20, fn () => match (true) {
            $answer !== 'VERIFIED' => 'not verified, ' . $answer,
            $request['payment_status'] != 'Completed' => 'not completed, ' . $request['payment_status'],
            ! in_array(strtolower($this->setting['email']), $receivers) => 'receiver email mismatch, ' . implode(', ', $receivers),
            $this->isRecorded($invoice, $request) => 'already recorded',
            $request['mc_currency'] != $invoice->currency_code,
            (float) $request['mc_gross'] != $invoice->amount_due => 'total paid mismatch, ' . $request['mc_gross'] . ' ' . $request['mc_currency'],
            default => $this->record($invoice, $request),
        });

        $this->logger->info("PAYPAL_STANDARD :: Invoice: $invoice->id - Txn ID: {$request['txn_id']} - $result");
    }

    protected function record(Document $invoice, Request $request): string
    {
        event(new PaymentReceived($invoice, [
            'type' => 'income',
            'account_id' => $this->setting['account_id'] ?? setting('default.account'),
            'amount' => $request['mc_gross'],
            'payment_method' => $this->alias,
            'reference' => $request['txn_id'],
        ]));

        // The listener keeps an error to itself
        throw_unless($this->isRecorded($invoice, $request), "PayPal payment {$request['txn_id']} could not be recorded");

        return 'payment received';
    }

    /**
     * Whether any invoice of the company has the payment, or had it until somebody deleted it.
     */
    protected function isRecorded(Document $invoice, Request $request): bool
    {
        return DB::table('transactions')
            ->where('company_id', $invoice->company_id)
            ->where('payment_method', $this->alias)
            ->where('reference', $request['txn_id'])
            ->exists();
    }
}
