<?php

namespace Tests\Feature\Common;

use App\Imports\Sales\Customers;
use App\Jobs\Document\CreateDocument;
use App\Models\Auth\Permission;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use App\Notifications\Auth\Invitation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\FeatureTestCase;

class ContactsTest extends FeatureTestCase
{
    #[DataProvider('types')]
    public function testRecurringTemplateShouldFollowItsContact(string $type, string $group, string $types, string $document_type): void
    {
        $this->loginAs();

        $contact = Contact::factory()->$type()->enabled()->create();

        $template = $this->dispatch(new CreateDocument(Document::factory()->$document_type()->items()->recurring()->raw([
            'contact_id' => $contact->id,
            'contact_name' => $contact->name,
            'contact_phone' => $contact->phone,
            'contact_city' => 'Madrid',
        ])));

        // Switching the contact off and on says nothing about its name or address
        $before = $template->fresh()->getAttributes();

        foreach (['disable' => false, 'enable' => true] as $action => $enabled) {
            $this->get(route("$types.$action", $contact->id))->assertJson(['success' => true]);
            $this->assertSame($enabled, (bool) $contact->fresh()->enabled);

            $this->post(route('bulk-actions.action', [$group, $types]), ['handle' => $action, 'selected' => [$contact->id]]);
            $this->assertSame($enabled, (bool) $contact->fresh()->enabled);

            $this->api()->getJson("api/contacts/{$contact->id}/$action?search=type:$type")->assertOk();
            $this->assertSame($enabled, (bool) $contact->fresh()->enabled);
        }

        $this->assertSame($before, $template->fresh()->getAttributes());

        // An API client may leave fields out, and those stay
        $required = ['type' => $type, 'name' => 'New name', 'currency_code' => $contact->currency_code];

        $this->api()->patchJson("api/contacts/{$contact->id}?search=type:$type", $required)->assertOk();

        $this->assertDatabaseHas('documents', [
            'id' => $template->id,
            'contact_name' => 'New name',
            'contact_phone' => $contact->phone,
            'contact_city' => 'Madrid',
        ]);

        // The form sends them all, and an empty one empties it
        $this->patch(route("$types.update", $contact->id), $required + ['phone' => '', 'city' => 'Valencia'])->assertJson(['success' => true]);

        $this->assertDatabaseHas('documents', [
            'id' => $template->id,
            'contact_phone' => null,
            'contact_city' => 'Valencia',
        ]);
    }

    #[DataProvider('types')]
    public function testRequestsShouldNotLinkAContactToALogin(string $type): void
    {
        $this->loginAsManager();

        foreach ([$this->user, $this->customer()] as $user) {
            foreach (['page', 'modal', 'api'] as $way) {
                $this->save($way, $type, null, ['user_id' => $user->id])->assertSuccessful();
                $this->assertNull(Contact::latest('id')->first()->user_id, "$way, new");

                $contact = Contact::factory()->$type()->enabled()->create();

                $this->save($way, $type, $contact, ['user_id' => $user->id])->assertSuccessful();
                $this->assertNull($contact->fresh()->user_id, $way);
            }
        }
    }

    #[DataProvider('types')]
    public function testStaffLoginsShouldStayAsTheyAre(string $type, string $group, string $types): void
    {
        // Older versions let anybody link them
        $contact = Contact::factory()->$type()->enabled()->create(['user_id' => $this->user->id]);
        $login = $this->row($this->user);

        $this->loginAsManager();

        foreach (['page', 'modal', 'api'] as $way) {
            $this->save($way, $type, $contact, ['name' => "By $way", 'email' => "$way@company.com", 'password' => 'changed', 'locale' => 'de-DE', 'enabled' => 0])->assertSuccessful();

            $this->assertSame("By $way", $contact->fresh()->name);
            $this->assertSame($login, $this->row($this->user), $way);
        }

        foreach (['disable', 'enable'] as $action) {
            $this->get(route("$types.$action", $contact->id))->assertJson(['success' => true]);
            $this->post(route('bulk-actions.action', [$group, $types]), ['handle' => $action, 'selected' => [$contact->id]])->assertOk();

            $this->assertSame($login, $this->row($this->user), $action);
        }

        $this->delete(route("$types.destroy", $contact->id))->assertJson(['success' => true]);

        $this->assertSoftDeleted($contact);
        $this->assertSame($login, $this->row($this->user));
    }

    public function testLoginShouldFollowTheNameAndEmailOfItsCustomer(): void
    {
        $customer = $this->customer();
        $login = $this->row($customer);

        $this->loginAsManager();

        foreach (['page', 'modal', 'api'] as $way) {
            $names = ['name' => "By $way", 'email' => "$way@company.com"];

            $this->save($way, 'customer', $customer->contact, $names + [
                'password' => 'changed',
                'locale' => 'de-DE',
                'landing_page' => 'invoices.index',
            ])->assertSuccessful();

            $this->assertSame($names, array_diff_assoc($this->row($customer), $login), $way);
            $this->assertSame($customer->id, $customer->contact->fresh()->user_id);
        }

        $this->delete(route('customers.destroy', $customer->contact->id))->assertJson(['success' => true]);

        $this->assertSoftDeleted($customer);
    }

    #[DataProvider('types')]
    public function testANewLoginShouldOpenThePortalOnly(string $type): void
    {
        Notification::fake();

        $this->loginAsManager();

        $more = [
            'create_user' => 'true',
            'language' => 'de-DE',
            'password' => 'chosen',
            'landing_page' => 'invoices.index',
            'permissions' => [Permission::where('name', 'update-auth-users')->value('id')],
            'dashboards' => [$this->user->dashboards()->value('id')],
        ];

        $address = ['roles' => Role::where('name', 'admin')->value('id')];

        foreach (['page', 'modal', 'api'] as $way) {
            foreach (['new' => null, 'old' => Contact::factory()->$type()->enabled()->create()] as $which => $contact) {
                $email = "$way-$which@company.com";

                $this->save($way, $type, $contact, ['email' => $email] + $more, $address)->assertSuccessful();

                $user = User::where('email', $email)->sole();

                $this->assertSame($user->id, Contact::where('email', $email)->sole()->user_id);
                $this->assertSame(['customer'], $user->roles->pluck('name')->all());
                $this->assertEmpty($user->permissions);
                $this->assertEmpty($user->dashboards);
                $this->assertSame([$this->company->id], $user->companies->pluck('id')->all());
                $this->assertSame('de-DE', $user->locale);
                $this->assertSame('dashboard', $user->landing_page);
                $this->assertTrue($user->enabled);
                $this->assertFalse(Hash::check('chosen', $user->password));

                Notification::assertSentTo($user, Invitation::class);
            }
        }
    }

    public function testImportShouldOnlyLinkAFreePortalLogin(): void
    {
        $elsewhere = $this->createColleague('customer');
        $elsewhere->update(['email' => 'elsewhere@example.com']);
        $elsewhere->companies()->detach();

        $free = $this->createColleague('customer');
        $taken = $this->customer();

        $this->loginAsManager();

        $logins = [$free->email => $free->id, $elsewhere->email => null, $taken->email => null, $this->user->email => null];

        $this->assertSame($logins, collect($logins)->map(function ($id, $email) {
            $import = new Customers();

            return $import->model($import->map(['name' => 'Imported', 'email' => $email, 'country' => '', 'currency_code' => 'USD', 'can_login' => true]))->user_id;
        })->all());
    }

    public static function types(): array
    {
        return [
            'customer' => ['customer', 'sales', 'customers', 'invoice'],
            'vendor' => ['vendor', 'purchases', 'vendors', 'bill'],
        ];
    }

    protected function api()
    {
        return $this->withBasicAuth('test@company.com', '123456');
    }

    /**
     * Somebody who may edit contacts, not users, also as an API client
     */
    protected function loginAsManager(): void
    {
        $manager = $this->createColleague('manager');
        $manager->permissions()->attach(Permission::where('name', 'read-api')->value('id'));

        $this->loginAs($manager);
        $this->checkPermissions();
    }

    protected function save(string $way, string $type, ?Contact $contact, array $fields, array $address = []): TestResponse
    {
        $fields += ['type' => $type, 'name' => 'New name', 'currency_code' => 'USD'];
        $method = $contact ? 'PATCH' : 'POST';

        if ($way == 'api') {
            return $this->withBasicAuth('manager@example.com', '123456')
                ->json($method, 'api/contacts' . ($contact ? "/$contact->id" : '') . '?' . http_build_query(['search' => "type:$type"] + $address), $fields);
        }

        $route = ($way == 'modal' ? 'modals.' : '') . "{$type}s." . ($contact ? 'update' : 'store');

        return $this->call($method, route($route, array_filter([$contact?->id]) + $address), $fields, [], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    protected function row(User $user): array
    {
        return Arr::except((array) DB::table('users')->find($user->id), 'updated_at');
    }
}
