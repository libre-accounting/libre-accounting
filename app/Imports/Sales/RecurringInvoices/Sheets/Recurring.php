<?php

namespace App\Imports\Sales\RecurringInvoices\Sheets;

use App\Abstracts\Import;
use App\Models\Document\Document;
use App\Models\Common\Recurring as Model;

class Recurring extends Import
{
    public function model(array $row)
    {
        // Older files have the schedules of all recurring invoices, also of those that aren't in them and still have theirs
        return Model::firstOrNew(['recurable_type' => $row['recurable_type'], 'recurable_id' => $row['recurable_id']], $row);
    }

    public function map($row): array
    {
        $row = parent::map($row);

        $row['recurable_id'] = (int) Document::where('type', '=', Document::INVOICE_RECURRING_TYPE)
            ->number($row['invoice_number'])
            ->pluck('id')
            ->first();

        return $row;
    }
}
