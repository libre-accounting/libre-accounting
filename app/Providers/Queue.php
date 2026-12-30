<?php

namespace App\Providers;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\ServiceProvider as Provider;

class Queue extends Provider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        app('queue')->createPayloadUsing(function ($connection, $queue, $payload) {
            $company_id = company_id();

            if (empty($company_id)) {
                return [];
            }

            return ['company_id' => $company_id];
        });

        app('events')->listen(JobProcessing::class, function ($event) {
            if (! defined('APP_RUNNING_IN_QUEUE')) {
                define('APP_RUNNING_IN_QUEUE', true);
            }

            // A worker goes on for an hour, while other processes change what it has in memory
            $is_worker = ! $event->job instanceof SyncJob;

            if ($is_worker) {
                app('cache')->forgetDriver('array');
            }

            $payload = $event->job->payload();

            if (! array_key_exists('company_id', $payload)) {
                return;
            }

            $company = company($payload['company_id']);

            if (empty($company)) {
                $event->job->delete();

                throw new \Exception('Company not found. Payload: ' . json_encode($payload));
            }

            $company->makeCurrent($is_worker);
        });
    }
}
