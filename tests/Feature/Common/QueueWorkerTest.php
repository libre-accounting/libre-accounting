<?php

namespace Tests\Feature\Common;

use App\Abstracts\JobShouldQueue;
use App\Models\Setting\Tax;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\FeatureTestCase;

class QueueWorkerTest extends FeatureTestCase
{
    /**
     * A worker goes on for an hour, while people change records and settings in other processes.
     */
    public function testItShouldStartEveryJobWithTheCurrentData()
    {
        config([
            'laravel-model-caching.enabled' => true,
            'queue.default' => 'database',
        ]);

        $tax = Tax::factory()->create(['name' => 'Before']);

        setting()->set('company.name', 'Before');
        setting()->save();

        dispatch(new ReadTax($tax->id));
        dispatch(new ReadTax($tax->id));

        Queue::after(function () use ($tax) {
            if (count(ReadTax::$names) == 1) {
                DB::table('taxes')->where('id', $tax->id)->update(['name' => 'After']);
                DB::table('settings')->where('key', 'company.name')->update(['value' => 'After']);
            }
        });

        Artisan::call('queue:work', ['--memory' => 1024, '--stop-when-empty' => true]);

        $this->assertSame(['Before', 'After'], ReadTax::$names);
        $this->assertDatabaseHas('settings', ['key' => 'company.name', 'value' => 'After']);
        $this->assertDatabaseHas('settings', ['key' => 'transaction.number_next', 'value' => 12]);
    }
}

class ReadTax extends JobShouldQueue
{
    public static $names = [];

    public $id;

    public function __construct($id)
    {
        $this->id = $id;
    }

    public function handle()
    {
        static::$names[] = Tax::find($this->id)->name;

        // The import of transfers does the same for their numbers, and it writes all settings
        setting()->set('transaction.number_next', 10 + count(static::$names));
        setting()->save();
    }
}
