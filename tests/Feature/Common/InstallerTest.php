<?php

namespace Tests\Feature\Common;

use App\Models\Auth\User;
use App\Models\Common\Company;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstallerTest extends TestCase
{
    protected string $root;

    protected function tearDown(): void
    {
        unset($_SERVER['APP_KEY'], $_SERVER['APP_INSTALLED']);

        // The installer changes the default connection, and the open transaction is on the one from before
        config(['database.default' => env('DB_CONNECTION')]);

        // Only the links go, never what they point to
        array_map('unlink', [...glob($this->root . '/*'), $this->root . '/.env']);
        rmdir($this->root);

        parent::tearDown();
    }

    public function testSetupShouldKeepWhatExistsWhenItRunsAgain()
    {
        $this->useOwnEnvFile();

        $setup = [
            '--db-connection' => 'sqlite',
            '--db-name' => $this->root . '/test.sqlite',
            '--db-prefix' => 'asd_',
            '--admin-email' => 'admin@example.com',
            '--admin-password' => Str::random(),
            '--no-interaction' => true,
        ];

        Notification::fake();

        $this->artisan('install', $setup)->assertSuccessful();

        $env = File::get(base_path('.env'));

        $this->assertMatchesRegularExpression('/^APP_KEY=base64:.{44}$/m', $env);

        $this->artisan('install', $setup)->assertSuccessful();

        $this->assertSame($env, File::get(base_path('.env')));
        $this->assertSame(1, Company::count());
        $this->assertSame(1, User::count());
    }

    public function testWebInstallerShouldStartWithoutAKeyAndWriteOne()
    {
        $this->useOwnEnvFile();

        $_SERVER['APP_KEY'] = '';
        $_SERVER['APP_INSTALLED'] = 'false';

        config(['app.key' => (require config_path('app.php'))['key']]);

        $this->expectOutputRegex('#install/language#');

        $this->get('install/requirements')->assertOk();

        $this->assertMatchesRegularExpression('/^APP_KEY=base64:.{44}$/m', File::get(base_path('.env')));

        // The key of the first page is a new one for every request, so nothing may run on it later
        $_SERVER['APP_INSTALLED'] = 'true';

        $this->assertNull((require config_path('app.php'))['key']);
    }

    /**
     * The installer writes to the .env in the app's folder, so give a new app another folder with the same content.
     */
    protected function useOwnEnvFile(): void
    {
        $this->refreshApplication();

        $this->root = sys_get_temp_dir() . '/installer-' . Str::random();

        File::makeDirectory($this->root);

        foreach (glob(base_path('*')) as $path) {
            symlink($path, $this->root . '/' . basename($path));
        }

        File::copy(base_path('.env.example'), $this->root . '/.env');

        $this->app->setBasePath($this->root);
    }
}
