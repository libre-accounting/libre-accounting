<?php

namespace Tests\Feature\Portal;

use App\Models\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FeatureTestCase;

class ProfileTest extends FeatureTestCase
{
    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->customer();

        $this->loginAs($this->customer);
        $this->checkPermissions();
    }

    public function testCustomersShouldChangeOnlyWhatTheFormShows(): void
    {
        Storage::fake('uploads');

        $names = ['name' => 'New Name', 'email' => 'billing@company.com'];
        $address = [
            'phone' => '600 000 000',
            'tax_number' => 'B00000000',
            'address' => 'New Street 1',
            'city' => 'Madrid',
            'zip_code' => '28001',
            'state' => 'Madrid',
            'country' => 'ES',
        ];
        $hidden = [
            'company_id' => 2,
            'type' => 'vendor',
            'user_id' => $this->user->id,
            'website' => 'https://example.com',
            'currency_code' => 'EUR',
            'language' => 'es-ES',
            'reference' => 'changed',
            'enabled' => 0,
            'landing_page' => 'invoices.index',
            'created_from' => 'changed',
            'created_by' => $this->user->id,
        ];

        $user = $this->row('users', $this->customer->id);
        $contact = $this->row('contacts', $this->customer->contact->id);

        $this->save($names + $address + $hidden + [
            'locale' => 'es-ES',
            'picture' => UploadedFile::fake()->image('me.jpg'),
        ])->assertOk();

        $this->assertEquals($names + ['locale' => 'es-ES'], array_diff_assoc($this->row('users', $user['id']), $user));
        $this->assertEquals($names + $address, array_diff_assoc($this->row('contacts', $contact['id']), $contact));
        $this->assertSame('me', $this->customer->fresh()->picture->filename);
    }

    public function testANewPasswordShouldNeedTheCurrentOne(): void
    {
        $this->customer->update(['password' => 'current']);

        $new = ['password' => 'new', 'password_confirmation' => 'new'];

        // The form keeps what was typed when the box is unticked
        foreach ([[], ['change_password' => ''], ['change_password' => 'false']] as $box) {
            $this->save($new + $box)->assertOk();
            $this->assertPassword('current');
        }

        foreach (['true', '1'] as $ticked) {
            foreach ([[], ['current_password' => ''], ['current_password' => 'wrong']] as $current) {
                $this->save($new + $current + ['change_password' => $ticked])->assertJsonValidationErrorFor('current_password');
                $this->assertPassword('current');
            }
        }

        $this->save(['change_password' => 'true', 'current_password' => 'current'])->assertJsonValidationErrorFor('password');

        $this->save($new + ['change_password' => 'true', 'current_password' => 'current'])->assertOk();
        $this->assertPassword('new');
    }

    protected function save(array $fields): TestResponse
    {
        return $this->patch(
            route('portal.profile.update', $this->customer->id),
            $fields + $this->customer->only('name', 'email'),
            ['Accept' => 'application/json'],
        );
    }

    protected function row(string $table, int $id): array
    {
        return Arr::except((array) DB::table($table)->find($id), 'updated_at');
    }

    protected function assertPassword(string $password): void
    {
        $this->assertTrue(Hash::check($password, $this->customer->fresh()->password));
    }
}
