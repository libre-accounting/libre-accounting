<?php

namespace Tests\Feature\Common;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstallerTest extends TestCase
{
    protected string $root;

    protected function tearDown(): void
    {
        unset($_SERVER['APP_KEY'], $_SERVER['APP_INSTALLED']);

        // Only the links go, never what they point to
        array_map('unlink', [...glob($this->root . '/*'), $this->root . '/.env']);
        rmdir($this->root);

        parent::tearDown();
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
