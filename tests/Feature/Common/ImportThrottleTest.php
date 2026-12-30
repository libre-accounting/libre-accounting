<?php

namespace Tests\Feature\Common;

use Illuminate\Http\UploadedFile;
use Tests\Feature\FeatureTestCase;

class ImportThrottleTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withExceptionHandling();

        config([
            'app.debug' => false,
            'app.throttles.import' => 1,
        ]);

        $this->freezeTime();
    }

    public function testItShouldCountTheImportsOfEachUser()
    {
        $this->loginAs();
        $this->import()->assertOk()->assertJson(['success' => true]);

        $this->travel(20)->seconds();

        $this->import()
            ->assertTooManyRequests()
            ->assertExactJson(['error' => trans('messages.error.throttle', ['seconds' => 40])]);

        $this->loginAs($this->createColleague());
        $this->import()->assertOk()->assertJson(['success' => true]);
    }

    public function testItShouldSayHowLongToWaitInAnOrdinaryForm()
    {
        $this->loginAs()->from(route('companies.create'));

        $this->post(route('companies.import'))->assertSessionHasErrors('backup');

        $this->post(route('companies.import'))->assertRedirect(route('companies.create'));

        $this->assertFlashLevel('danger');
        $this->assertSame(trans('messages.error.throttle', ['seconds' => 60]), session('flash_notification')->first()->message);
    }

    protected function import()
    {
        $path = public_path('files/import/categories.xlsx');

        return $this->post(route('categories.import'), [
            'import' => new UploadedFile($path, basename($path), null, null, true),
        ], ['X-Requested-With' => 'XMLHttpRequest']);
    }
}
