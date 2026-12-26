<?php

namespace Tests\Feature\Modules;

use Akaunting\Module\Laravel\LaravelFileRepository;
use App\Jobs\Common\CreateCompany;
use App\Models\Common\Company;
use App\Models\Module\Module;
use App\Utilities\Modules;
use Illuminate\Support\Facades\File;
use Tests\Feature\FeatureTestCase;

class AppsTest extends FeatureTestCase
{
    public $alias = 'offline-payments';

    public function testItShouldUninstallForOneCompanyOnly()
    {
        $other = $this->dispatch(new CreateCompany(Company::factory()->enabled()->raw()));

        // A copy, so that a command that deletes the files can't delete them from the checkout
        $path = sys_get_temp_dir() . '/' . uniqid('modules', true);
        File::copyDirectory(base_path('modules/OfflinePayments'), $path . '/OfflinePayments');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($path));
        $this->app->instance('module', new LaravelFileRepository($this->app, $path));

        // A second method, since an empty list isn't cached
        $this->loginAs(null, $this->company);
        setting()->set('paypal-standard.name', 'PayPal');
        setting()->save();
        $this->assertContains('Cash', Modules::getPaymentMethods());

        $command = ['alias' => $this->alias, 'company' => $this->company->id];

        $this->artisan('module:uninstall', $command);

        $this->assertFileExists($path . '/OfflinePayments/module.json');
        $this->assertNull(Module::alias($this->alias)->first());
        $this->assertEquals(['paypal-standard' => 'PayPal'], Modules::getPaymentMethods());

        $other->makeCurrent();

        $this->assertTrue(module_is_enabled($this->alias));
        $this->assertContains('Cash', Modules::getPaymentMethods());
    }

    public function testItShouldShowUninstallOnlyForInstalledModules()
    {
        $this->loginAs()
            ->get(route('apps.home.index'))
            ->assertOk()
            ->assertSee(route('apps.app.uninstall', $this->alias));

        Module::alias($this->alias)->first()->delete();

        $this->loginAs()
            ->get(route('apps.home.index'))
            ->assertOk()
            ->assertSee(route('apps.app.enable', $this->alias))
            ->assertDontSee(route('apps.app.uninstall', $this->alias));
    }
}
