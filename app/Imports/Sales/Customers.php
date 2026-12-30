<?php

namespace App\Imports\Sales;

use App\Abstracts\Import;
use App\Http\Requests\Common\Contact as Request;
use App\Models\Common\Contact as Model;

class Customers extends Import
{
    public $request_class = Request::class;

    public function model(array $row)
    {
        return (new Model($row))->forceFill(['user_id' => $row['user_id']]);
    }

    public function map($row): array
    {
        $row = parent::map($row);

        $country = array_search($row['country'], trans('countries'));

        $row['type'] = 'customer';
        $row['country'] = !empty($country) ? $country : null;
        $row['currency_code'] = $this->getCurrencyCode($row);
        $row['user_id'] = null;

        if (isset($row['can_login']) && isset($row['email'])) {
            // Only a login for the portal of this company that no other customer has
            $user = company()->users()->where('email', $row['email'])->whereDoesntHave('contact')->first();

            $row['user_id'] = $user?->isPortalOnly() ? $user->id : null;
        }

        return $row;
    }
}
