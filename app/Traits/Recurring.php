<?php

namespace App\Traits;

use App\Models\Common\Recurring as Model;
use App\Utilities\Date;
use Recurr\Rule;
use Recurr\Transformer\ArrayTransformer;
use Recurr\Transformer\ArrayTransformerConfig;

trait Recurring
{
    public function createRecurring($request)
    {
        if (empty($request['recurring_frequency']) || ($request['recurring_frequency'] == 'no')) {
            return;
        }

        $frequency = ($request['recurring_frequency'] != 'custom') ? $request['recurring_frequency'] : $request['recurring_custom_frequency'];
        $interval = (($request['recurring_frequency'] != 'custom') || ($request['recurring_interval'] < 1)) ? 1 : (int) $request['recurring_interval'];
        $started_at = !empty($request['recurring_started_at']) ? $request['recurring_started_at'] : Date::now();
        $status = !empty($request['recurring_status']) ? $request['recurring_status'] : Model::ACTIVE_STATUS;
        $limit_by = !empty($request['recurring_limit']) ? $request['recurring_limit'] : 'count';
        $limit_count = isset($request['recurring_limit_count']) ? (int) $request['recurring_limit_count'] : 0;
        $limit_date = !empty($request['recurring_limit_date']) ? $request['recurring_limit_date'] : null;
        $auto_send = !empty($request['recurring_send_email']) ? $request['recurring_send_email'] : 0;
        $source = !empty($request['created_from']) ? $request['created_from'] : source_name();
        $owner = !empty($request['created_by']) ? $request['created_by'] : user_id();

        $this->recurring()->create([
            'company_id'    => $this->company_id,
            'frequency'     => $frequency,
            'interval'      => $interval,
            'started_at'    => $started_at,
            'status'        => $status,
            'limit_by'      => $limit_by,
            'limit_count'   => $limit_count,
            'limit_date'    => $limit_date,
            'auto_send'     => $auto_send,
            'created_from'  => $source,
            'created_by'    => $owner,
        ]);
    }

    public function updateRecurring($request)
    {
        if (empty($request['recurring_frequency']) || ($request['recurring_frequency'] == 'no')) {
            $this->recurring()->delete();

            return;
        }

        $frequency = ($request['recurring_frequency'] != 'custom') ? $request['recurring_frequency'] : $request['recurring_custom_frequency'];
        $interval = (($request['recurring_frequency'] != 'custom') || ($request['recurring_interval'] < 1)) ? 1 : (int) $request['recurring_interval'];
        $started_at = !empty($request['recurring_started_at']) ? $request['recurring_started_at'] : Date::now();
        $limit_by = !empty($request['recurring_limit']) ? $request['recurring_limit'] : 'count';
        $limit_count = isset($request['recurring_limit_count']) ? (int) $request['recurring_limit_count'] : 0;
        $limit_date = !empty($request['recurring_limit_date']) ? $request['recurring_limit_date'] : null;
        $auto_send = !empty($request['recurring_send_email']) ? $request['recurring_send_email'] : 0;

        $data = [
            'company_id'    => $this->company_id,
            'frequency'     => $frequency,
            'interval'      => $interval,
            'started_at'    => $started_at,
            'limit_by'      => $limit_by,
            'limit_count'   => $limit_count,
            'limit_date'    => $limit_date,
            'auto_send'     => $auto_send,
        ];

        if (! empty($request['recurring_status'])) {
            $data['status'] = $request['recurring_status'];
        }

        if ($recurring = $this->recurring()->first()) {
            $recurring->fill($data);

            $restarted = $recurring->isDirty('status') || ($recurring->status == Model::COMPLETE_STATUS);

            // The form sends the current time with the start date, so only the day counts
            $rescheduled = $recurring->isDirty(['frequency', 'interval'])
                || ! Date::parse($recurring->started_at)->isSameDay($recurring->getOriginal('started_at'));

            // From today, or the daily check would create everything before it at once
            if ($restarted || ($rescheduled && $this->children()->exists())) {
                $recurring->resumed_at = Date::now();
            }

            // A finished template goes on when its new end leaves dates to come
            if (empty($data['status']) && ($recurring->status == Model::COMPLETE_STATUS) && $recurring->getUpcomingRecurring()->count()) {
                $recurring->status = Model::ACTIVE_STATUS;
            }

            $recurring->save();
        } else {
            $source = !empty($request['created_from']) ? $request['created_from'] : source_name();
            $owner = !empty($request['created_by']) ? $request['created_by'] : user_id();

            $this->recurring()->create(array_merge($data, [
                'status'        => Model::ACTIVE_STATUS,
                'created_from'  => $source,
                'created_by'    => $owner,
            ]));
        }
    }

    public function getRecurringSchedule()
    {
        $config = new ArrayTransformerConfig();
        $config->enableLastDayOfMonthFix();
        $config->setVirtualLimit($this->getRecurringVirtualLimit());

        $transformer = new ArrayTransformer();
        $transformer->setConfig($config);

        return $transformer->transform($this->getRecurringRule());
    }

    public function getEndlessRecurring()
    {
        return $this->replicate()->fill(['limit_by' => 'count', 'limit_count' => 0])->getRecurringSchedule();
    }

    public function getUpcomingRecurring()
    {
        return $this->getRecurringSchedule()->startsAfter($this->getRecurringRuleTodayDate(), true);
    }

    public function getRecurringRule()
    {
        $rule = (new Rule())
            ->setStartDate($this->getRecurringRuleStartDate())
            ->setTimezone($this->getRecurringRuleTimeZone())
            ->setFreq($this->getRecurringRuleFrequency())
            ->setInterval($this->getRecurringRuleInterval());

        if ($this->limit_by == 'date') {
            $rule->setUntil($this->getRecurringRuleUntilDate());
        } elseif ($this->limit_count != 0) {
            // 0 means infinite
            $rule->setCount($this->getRecurringRuleCount());
        }

        return $rule;
    }

    public function getRecurringRuleStartDate()
    {
        return $this->getRecurringRuleDate($this->started_at);
    }

    public function getRecurringRuleUntilDate()
    {
        return $this->getRecurringRuleDate($this->limit_date);
    }

    public function getRecurringRuleTodayDate()
    {
        return $this->getRecurringRuleDate(Date::today()->toDateTimeString());
    }

    public function getRecurringRuleTomorrowDate()
    {
        return $this->getRecurringRuleDate(Date::tomorrow()->toDateTimeString());
    }

    public function getRecurringRuleDate($date)
    {
        return new \DateTime($date, new \DateTimeZone($this->getRecurringRuleTimeZone()));
    }

    public function getRecurringRuleTimeZone()
    {
        return setting('localisation.timezone');
    }

    /**
     * "Ends after 5 times" means five created ones, so the dates that a restart skipped come on top.
     */
    public function getRecurringRuleCount()
    {
        if (! $this->resumed_at) {
            return $this->limit_count;
        }

        $first_day = max(Date::parse($this->started_at)->toDateString(), $this->getImportDate());

        $dates = array_map(fn ($date) => $date->getStart()->format('Y-m-d'), $this->getEndlessRecurring()->toArray());
        $created = array_filter($this->getCreatedDates(), fn ($date) => $date >= $first_day);

        $skipped = array_filter(array_diff($dates, $created), fn ($date) => ($date >= $first_day) && ($date < $this->resumed_at->toDateString()));
        $created_on_other_dates = array_diff($created, $dates);

        return max(1, $this->limit_count + count($skipped) - count($created_on_other_dates));
    }

    public function getRecurringRuleFrequency()
    {
        return strtoupper($this->frequency);
    }

    public function getRecurringRuleInterval()
    {
        return $this->interval;
    }

    /**
     * How many dates to work out: the ones so far and those of about two more years. With a fixed
     * number the dates run out, and the template stops before it should.
     */
    public function getRecurringVirtualLimit()
    {
        [$unit, $ahead] = match ($this->frequency) {
            'yearly'    => ['year', 2],
            'monthly'   => ['month', 24],
            'weekly'    => ['week', 104],
            default     => ['day', 732],
        };

        $so_far = 1 + (int) Date::parse($this->started_at)->diffInUnit($unit);

        return $ahead + max(0, $so_far);
    }

    public function getNextRecurring()
    {
        if (! $schedule = $this->getRecurringSchedule()) {
            return false;
        }

        $schedule = $schedule->startsAfter($this->getRecurringRuleTodayDate());

        if ($schedule->count() == 0) {
            return false;
        }

        if (! $next = $schedule->current()) {
            return false;
        }

        return $next->getStart();
    }

    public function getFirstRecurring()
    {
        if (! $schedule = $this->getRecurringSchedule()) {
            return false;
        }

        if (! $first = $schedule->first()) {
            return false;
        }

        return $first->getStart();
    }

    public function getLastRecurring()
    {
        if (! $schedule = $this->getRecurringSchedule()) {
            return false;
        }

        if (! $last = $schedule->last()) {
            return false;
        }

        return $last->getStart();
    }
}
