<?php

namespace App\Exports\Common\Sheets;

use App\Abstracts\Export;
use App\Models\Common\ItemTax as Model;

class ItemTaxes extends Export
{
    public function collection()
    {
        return Model::with('item', 'tax')->collectForExport($this->ids, null, 'item_id');
    }

    public function map($model): array
    {
        $item = $model->item;

        if (empty($item)) {
            return [];
        }

        $model->item_name = $model->item->name;
        $model->item_type = $model->item->type;
        $model->tax_name = $model->tax->name;
        $model->tax_rate = $model->tax->rate;
        $model->tax_type = $model->tax->type;

        return parent::map($model);
    }

    public function fields(): array
    {
        return [
            'item_name',
            'tax_name',
            'tax_rate',
            'item_type',
            'tax_type',
        ];
    }
}
