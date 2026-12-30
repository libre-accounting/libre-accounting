<div>
    <div class="d-none">
        @if (!empty($setting['name']))
            <h2>{{ $setting['name'] }}</h2>
        @endif

        @if ($setting['mode'] == 'sandbox')
            <div class="alert alert-danger"><i class="fa fa-exclamation-circle"></i> {{ trans('paypal-standard::general.test_mode') }}</div>
        @endif

        <div class="well well-sm">
            {{ trans('paypal-standard::general.description') }}
        </div>
    </div>
    <br>

    <div class="buttons">
        <div class="pull-right">
            <form action="{{ $setting['action'] }}" method="post">
                <input type="hidden" name="cmd" value="_cart" />
                <input type="hidden" name="upload" value="1" />
                <input type="hidden" name="business" value="{{ $setting['email'] }}" />
                {{-- What is due, since the items leave out taxes, discounts and earlier payments --}}
                <input type="hidden" name="item_name_1" value="{{ trans_choice('general.invoices', 1) . ' ' . $invoice->document_number }}" />
                <input type="hidden" name="amount_1" value="{{ $invoice->amount_due }}" />
                <input type="hidden" name="quantity_1" value="1" />
                <input type="hidden" name="currency_code" value="{{ $invoice->currency_code}}" />
                <input type="hidden" name="first_name" value="{{ $invoice->first_name }}" />
                <input type="hidden" name="last_name" value="{{ $invoice->last_name }}" />
                <input type="hidden" name="address1" value="{{ $invoice->contact_address }}" />
                <input type="hidden" name="address_override" value="0" />
                <input type="hidden" name="email" value="{{ $invoice->contact_email }}" />
                <input type="hidden" name="invoice" value="{{ $invoice->id . '-' . $invoice->contact_name }}" />
                <input type="hidden" name="lc" value="{{ $setting['language'] }}" />
                {{-- The customer comes back by GET, a POST from another site would sign them out --}}
                <input type="hidden" name="rm" value="1" />
                <input type="hidden" name="no_note" value="1" />
                <input type="hidden" name="no_shipping" value="1" />
                <input type="hidden" name="charset" value="utf-8" />
                <input type="hidden" name="return" value="{{ $return_url }}" />
                <input type="hidden" name="notify_url" value="{{ $confirm_url }}" />
                <input type="hidden" name="cancel_return" value="{{ $invoice_url }}" />
                <input type="hidden" name="paymentaction" value="{{ $setting['transaction'] }}" />
                <input type="hidden" name="custom" value="{{ $invoice->id }}" />
                <input type="hidden" name="bn" value="Akaunting_2.0_WPS" />

                <input type="submit" value="{{ trans('general.confirm') }}" class="btn btn-success" />
            </form>
        </div>
    </div>
</div>
