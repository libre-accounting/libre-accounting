<?php

namespace App\Exports\Sales\RecurringInvoices;

use App\Exports\Sales\RecurringInvoices\Sheets\Recurring;
use App\Exports\Sales\RecurringInvoices\Sheets\RecurringInvoices as Base;
use App\Exports\Sales\RecurringInvoices\Sheets\RecurringInvoiceItems;
use App\Exports\Sales\RecurringInvoices\Sheets\RecurringInvoiceItemTaxes;
use App\Exports\Sales\RecurringInvoices\Sheets\RecurringInvoiceHistories;
use App\Exports\Sales\RecurringInvoices\Sheets\RecurringInvoiceTotals;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class RecurringInvoices implements WithMultipleSheets
{
    use Exportable;

    public $ids;

    public function __construct($ids = null)
    {
        $this->ids = $ids;
    }

    public function sheets(): array
    {
        // The other sheets belong to the invoices on the page
        $this->ids ??= (new Base())->collection()->pluck('id')->all();

        return [
            new Recurring($this->ids),
            new Base($this->ids),
            new RecurringInvoiceItems($this->ids),
            new RecurringInvoiceItemTaxes($this->ids),
            new RecurringInvoiceHistories($this->ids),
            new RecurringInvoiceTotals($this->ids),
        ];
    }
}
