<?php

namespace App\Http\Requests\Document;

use App\Abstracts\Http\FormRequest;
use App\Models\Document\Document as Model;
use App\Utilities\Date;
use Illuminate\Support\Str;

class Document extends FormRequest
{
    protected $items_quantity_size = [];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $company_logo = 'nullable';
        $attachment = 'nullable';

        $type = $this->request->get('type', Model::INVOICE_TYPE);

        $type = config('type.document.' . $type . '.route.parameter');

        // Check if store or update
        if (in_array($this->getMethod(), ['PATCH', 'PUT'])) {
            $model = $this->isApi() ? 'document' : $type;

            // The API documentation reads these rules without a route, so without the model too
            $id = is_numeric($this->$model) ? $this->$model : $this->{$model}?->getAttribute('id');
        } else {
            $id = null;
        }

        // Laravel's unique rule treats the literal string "NULL" as "ignore nothing".
        // An empty id would instead build `where id <> ''`, which PostgreSQL rejects
        // because '' is not a valid integer (MySQL/SQLite silently coerce it).
        $ignore_id = empty($id) ? 'NULL' : $id;

        if ($this->file('setting.company_logo')) {
            $company_logo = 'mimes:' . config('filesystems.mimes')
                    . '|between:0,' . config('filesystems.max_size') * 1024
                    . '|dimensions:max_width=' . config('filesystems.max_width') . ',max_height=' . config('filesystems.max_height');
        }

        if ($this->files->get('attachment')) {
            $attachment = 'mimes:' . config('filesystems.mimes') . '|between:0,' . config('filesystems.max_size') * 1024;
        }

        // Get company id
        $company_id = (int) $this->request->get('company_id');

        $rules = [
            'type'                  => 'required|string',
            'document_number'       => 'required|string|unique:documents,NULL,' . $ignore_id . ',id,type,' . $type . ',company_id,' . $company_id . ',deleted_at,NULL',
            /**
             * Invoices go draft, sent, viewed, partial, paid; bills draft, received, partial, paid. Either can be cancelled.
             *
             * @var 'draft'|'sent'|'viewed'|'received'|'partial'|'paid'|'cancelled'
             */
            'status'                => 'required|string',
            'issued_at'             => 'required|date_format:Y-m-d H:i:s|before_or_equal:due_at',
            'due_at'                => 'required|date_format:Y-m-d H:i:s|after_or_equal:issued_at',
            // The lines make the amount when they are sent, and an update without lines keeps it
            /** @var float */
            'amount'                => empty($id) ? 'required_without:items' : 'nullable',
            /**
             * Anything but `percentage` takes the discount as an amount, spread over the lines.
             *
             * @var 'percentage'|'fixed'|null
             */
            'discount_type'         => 'required_with:discount',
            'items.*.name'          => 'required|string',
            'items.*.price'         => 'required|amount',
            // Without it a line discount is applied as a fixed amount but stored as a percentage
            /**
             * Anything but `percentage` takes the discount as an amount.
             *
             * @var 'percentage'|'fixed'|null
             */
            'items.*.discount_type' => 'required_with:items.*.discount',
            'currency_code'         => 'required|string|currency',
            'currency_rate'         => 'required|gt:0',
            'language'              => 'nullable|string|in:' . implode(',', array_keys(language()->allowed())),
            'contact_id'            => 'required|integer',
            'contact_name'          => 'required|string',
            'category_id'           => 'required|integer',
            /**
             * A new logo for the company, not only for this document. Empty removes the logo, so leave it out to keep it.
             */
            'setting.company_logo'  => $company_logo,
            'attachment.*'          => $attachment,
            'recurring_count'       => 'gte:0',
            'recurring_interval'    => 'exclude_unless:recurring_frequency,custom|gt:0',
            /**
             * At most 10 characters, 12 with a decimal mark.
             *
             * @var float
             */
            'items.*.quantity'      => 'required',
            // The jobs read the fields below without checking them; they are here for the API documentation
            /**
             * The catalogue item the line sells or buys. Leave it out for a line of its own.
             *
             * @var int|null
             */
            'items.*.item_id'       => 'nullable',
            /** @var string|null */
            'items.*.description'   => 'nullable',
            /**
             * The taxes on the line.
             *
             * @var int[]|null
             */
            'items.*.tax_ids'       => 'nullable',
            /** @var float|null */
            'items.*.discount'      => 'nullable',
            /**
             * A discount on the whole document, after the line discounts.
             *
             * @var float|null
             */
            'discount'              => 'nullable',
            /**
             * Where the document is emailed. The `contact_*` fields are kept as sent: the contact's own record does not fill them in.
             */
            'contact_email'         => 'nullable',
            'contact_tax_number'    => 'nullable',
            'contact_phone'         => 'nullable',
            'contact_address'       => 'nullable',
            'contact_city'          => 'nullable',
            'contact_zip_code'      => 'nullable',
            'contact_state'         => 'nullable',
            'contact_country'       => 'nullable',
            'order_number'          => 'nullable',
            'title'                 => 'nullable',
            'subheading'            => 'nullable',
            'notes'                 => 'nullable',
            'footer'                => 'nullable',
        ];

        // Is Recurring
        if ($this->request->has('recurring_frequency')) {
            // first line of the recurring rule
            if ($this->request->get('recurring_frequency') == 'custom') {
                $rules['recurring_interval'] = 'required|gte:1';
                $rules['recurring_custom_frequency'] = 'required|string|in:daily,weekly,monthly,yearly';
            }

            // second line of the recurring rule
            $rules['recurring_started_at'] = 'required|date_format:Y-m-d H:i:s';

            switch($this->request->get('recurring_limit')) {
                case 'date':
                    $rules['recurring_limit_date'] = 'required|date_format:Y-m-d H:i:s|after_or_equal:recurring_started_at';
                    break;
                case 'count':
                    $rules['recurring_limit_count'] = 'required|gte:0';
                    break;
            }
        }

        $items = $this->request->all('items');

        if ($items) {
            foreach ($items as $key => $item) {
                $size = 10;

                if (Str::contains($item['quantity'], ['.', ','])) {
                    $size = 12;
                }

                // Added, not assigned: the API documentation cannot follow a key built here, and would lose every rule
                $rules += ['items.' . $key . '.quantity' => 'required|max:' . $size];

                $this->items_quantity_size[$key] = $size;
            }
        }

        return $rules;
    }

    public function withValidator($validator)
    {
        if ($validator->errors()->count()) {
            // Set date
            $issued_at = Date::parse($this->request->get('issued_at'))->format('Y-m-d');
            $due_at = Date::parse($this->request->get('due_at'))->format('Y-m-d');

            $this->request->set('issued_at', $issued_at);
            $this->request->set('due_at', $due_at);

            if ($this->request->has('recurring_started_at')) {
                $recurring_started_at = Date::parse($this->request->get('recurring_started_at'))->format('Y-m-d');

                $this->request->set('recurring_started_at', $recurring_started_at);
            }

            if ($this->request->has('recurring_limit_date')) {
                $recurring_limit_date = Date::parse($this->request->get('recurring_limit_date'))->format('Y-m-d');

                $this->request->set('recurring_limit_date', $recurring_limit_date);
            }
        }
    }

    public function messages()
    {
        $messages = [
            'items.*.name.required' => trans('validation.required', ['attribute' => Str::lower(trans('general.name'))]),
            'items.*.quantity.required' => trans('validation.required', ['attribute' => Str::lower(trans('invoices.quantity'))]),
            'items.*.price.required' => trans('validation.required', ['attribute' => Str::lower(trans('invoices.price'))]),
            'items.*.currency.required' => trans('validation.custom.invalid_currency'),
            'items.*.currency.string' => trans('validation.custom.invalid_currency'),
        ];

        if ($this->items_quantity_size) {
            foreach ($this->items_quantity_size as $key => $quantity_size) {
                $messages['items.' . $key . '.quantity.max'] = trans('validation.size', ['attribute' => Str::lower(trans('invoices.quantity')), 'size' => $quantity_size]);
            }
        }

        $messages['setting.company_logo.dimensions'] = trans('validation.custom.invalid_dimension', [
            'attribute'     => Str::lower(trans('settings.company.logo')),
            'width'         => config('filesystems.max_width'),
            'height'        => config('filesystems.max_height'),
        ]);

        return $messages;
    }

    public function attributes()
    {
        return [
            'setting.company_logo' => Str::lower(trans('settings.company.logo')),
        ];
    }
}
