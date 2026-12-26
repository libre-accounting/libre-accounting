<?php

namespace App\Utilities;

use App\Events\Module\PaymentMethodShowing;
use App\Models\Module\Module;
use App\Utilities\Date;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Modules
{
    public static function getPaymentMethods($type = null)
    {
        $customer = match ($type) {
            'all' => false,
            'customer' => true,
            default => ! user() || user()->contact,
        };

        $cache_key = static::getPaymentMethodsCacheKey($customer ? 'customer' : 'admin');

        $payment_methods = Cache::get($cache_key);

        if (!empty($payment_methods)) {
            return $payment_methods;
        }

        $list = [];

        $modules = new \stdClass();
        $modules->payment_methods = [];

        // Fire the event to get the list of payment methods
        event(new PaymentMethodShowing($modules));

        // The listeners of a module also run for companies that have uninstalled or disabled it.
        // Only customers lose the methods of a disabled one, since past payments need their names.
        $aliases = Module::when($customer, fn ($query) => $query->enabled())->pluck('alias');

        foreach ((array) $modules->payment_methods as $method) {
            if (!isset($method['name']) || !isset($method['code'])) {
                continue;
            }

            if (! $aliases->contains(Str::before($method['code'], '.'))) {
                continue;
            }

            if ($customer && empty($method['customer'])) {
                continue;
            }

            $list[] = $method;
        }

        static::sortPaymentMethods($list);

        foreach ($list as $method) {
            $payment_methods[$method['code']] = $method['name'];
        }

        Cache::put($cache_key, $payment_methods, Date::now()->addHour(6));

        return ($payment_methods) ? $payment_methods : [];
    }

    public static function clearPaymentMethodsCache()
    {
        Cache::forget(static::getPaymentMethodsCacheKey('admin'));
        Cache::forget(static::getPaymentMethodsCacheKey('customer'));
    }

    public static function getPaymentMethodsCacheKey($type)
    {
        return 'payment_methods.' . company_id() . '.' . $type;
    }

    protected static function sortPaymentMethods(&$list)
    {
        $sort_order = [];

        foreach ($list as $key => $value) {
            $sort_order[$key] = !empty($value['order']) ? $value['order'] : 0;
        }

        if (empty($sort_order)) {
            return;
        }

        array_multisort($sort_order, SORT_ASC, $list);
    }
}
