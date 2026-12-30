<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Common\Company;
use Faker\Factory as Faker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class FeatureTestCase extends TestCase
{
    protected $faker;

    protected $user;

    protected $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutExceptionHandling();

        $this->faker = Faker::create();
        // The seed also creates a customer portal user, and PostgreSQL may
        // return that row first from an unordered query
        $this->user = User::where('email', 'test@company.com')->first();
        $this->company = $this->user->companies()->first();

        // Disable debugbar
        config(['debugbar.enabled', false]);

        // Links that change something only work from the app's own pages
        $this->withHeader('Sec-Fetch-Site', 'same-origin');
    }

    /**
     * Empty for default user.
     *
     * @param User|null $user
     * @param Company|null $company
     * @return FeatureTestCase
     */
    public function loginAs(User $user = null, Company $company = null)
    {
        if (!$user) {
            $user = $this->user;
        }

        if ($company) {
            $company->makeCurrent();
        }

        app('url')->defaults(['company_id' => company_id()]);

        return $this->actingAs($user);
    }

    public function assertFlashLevel($excepted)
    {
        $flash['level'] = null;

        if ($flashMessage = session('flash_notification')) {
            $flash = $flashMessage->first();
        }

        $this->assertEquals($excepted, $flash['level'], json_encode($flash));
    }

    protected function customer(): User
    {
        return User::where('email', 'customer@company.com')->sole();
    }

    protected function createColleague(string $role = 'admin'): User
    {
        $colleague = $this->user->replicate();
        $colleague->email = $role . '@example.com';
        $colleague->save();

        $colleague->companies()->attach($this->company->id);
        $colleague->roles()->attach(Role::where('name', $role)->value('id'));

        return $colleague;
    }

    /**
     * Send requests as a browser does. Controllers register no permission checks in the console.
     */
    protected function checkPermissions(): void
    {
        (new \ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false);

        $this->withExceptionHandling();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    /**
     * Run the worker as docker/files/supervisord.conf starts it. Installations keep their own copy of its queues.
     */
    protected function work(int $failures = 0): void
    {
        if (! should_queue()) {
            return;
        }

        preg_match('/queue:work --queue=(\S+)/', file_get_contents(base_path('docker/files/supervisord.conf')), $matches);

        // It's a process of its own, which knows neither the user nor the page
        auth()->forgetUser();
        app()->instance('request', Request::create(config('app.url')));

        Artisan::call('queue:work', [
            '--queue' => $matches[1],
            '--tries' => 1,
            '--memory' => 1024,
            '--stop-when-empty' => true,
        ]);

        $this->assertCount($failures, $exceptions = DB::table('failed_jobs')->pluck('exception'), $exceptions->implode("\n"));
        $this->assertDatabaseCount('jobs', 0);
    }

    protected function assertNotified(string $class, array $data = []): void
    {
        $notification = $this->user->notifications()->sole();

        $this->assertSame($class, $notification->type);
        $this->assertSame($data, array_intersect_key($notification->data, $data));
    }
}
