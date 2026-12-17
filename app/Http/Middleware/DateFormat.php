<?php

namespace App\Http\Middleware;

use App\Events\Common\DatesFormating;
use Closure;
use Date;

class DateFormat
{
    /**
     * The fields converted to Y-m-d H:i:s, besides those listeners add.
     */
    public const FIELDS = [
        'paid_at',
        'due_at',
        'issued_at',
        'started_at',
        'ended_at',
        'expire_at',
        'recurring_started_at',
        'recurring_limit_date',
    ];

    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     *
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        if (in_array($request->method(), ['POST', 'PATCH', 'PUT'])) {
            $columns = new \stdClass();
            $columns->fields = static::FIELDS;

            event(new DatesFormating($columns, $request));

            $fields = $columns->fields;

            // One time of day for every field, so dates on the same day keep their order
            $now = Date::now()->format('H:i:s');

            foreach ($fields as $field) {
                $date = $request->get($field);

                if (empty($date)) {
                    continue;
                }

                if (Date::parse($date)->format('H:i:s') == '00:00:00') {
                    $new_date = Date::parse($date)->format('Y-m-d') . ' ' . $now;
                } else {
                    $new_date = Date::parse($date)->toDateTimeString();
                }

                $request->request->set($field, $new_date);
            }
        }

        return $next($request);
    }
}
