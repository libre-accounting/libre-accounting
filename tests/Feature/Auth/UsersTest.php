<?php

namespace Tests\Feature\Auth;

use App\Jobs\Auth\CreateUser;
use App\Models\Auth\Role;
use App\Models\Auth\User;
use App\Notifications\Auth\Invitation;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\FeatureTestCase;

class UsersTest extends FeatureTestCase
{
    public function testItShouldSeeUserListPage()
    {
        $this->loginAs()
            ->get(route('users.index'))
            ->assertOk()
            ->assertSeeText(trans_choice('general.users', 2));
    }

    public function testItShouldSeePendingUserListPage()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $this->loginAs()
            ->get(route('users.index'))
            ->assertOk()
            ->assertSeeTextInOrder([
                $user->name,
                trans('documents.statuses.pending')
            ])
            ->assertSee(route('users.invite', $user->id));
    }

    public function testItShouldSeeUserCreatePage()
    {
        $this->loginAs()
            ->get(route('users.create'))
            ->assertOk()
            ->assertSeeText(trans('general.title.invite', ['type' => trans_choice('general.users', 1)]));
    }

    public function testItShouldCreateUser()
    {
        Notification::fake();

        $request = $this->getRequest();

        $response = $this->loginAs()
            ->post(route('users.store'), $request)
            ->assertOk()
            ->assertJson([
                'success' => true,
                'error' => false,
                'message' => '',
                'redirect' => route('users.show', User::max('id')),
            ])
            ->json();

        $user = User::findOrFail($response['data']['id']);

        $this->assertFlashLevel('success');

        $this->assertModelExists($user);

        $this->assertModelExists($user->invitation);

        Notification::assertSentTo([$user], Invitation::class);
    }

    public function testItShouldSeeUserUpdatePage()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $this->loginAs()
            ->get(route('users.edit', $user->id))
            ->assertOk()
            ->assertSee($user->email);
    }

    public function testItShouldUpdateUser()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $request['email'] = $this->faker->freeEmail;

        $this->loginAs()
            ->patch(route('users.update', $user->id), $request)
            ->assertOk()
            ->assertSee($request['email']);

        $this->assertFlashLevel('success');

        $this->assertDatabaseHas('users', $this->getAssertRequest($request));
    }

    public function testItShouldNotLetUsersGiveThemselvesARole()
    {
        $user = $this->createColleague('accountant');

        $request = [
            'name' => 'Colleague',
            'email' => $this->faker->freeEmail,
            'landing_page' => 'dashboard',
        ];

        $role = ['roles' => (string) Role::where('name', 'admin')->value('id')];

        $this->checkPermissions();
        $this->loginAs($user);

        foreach (['profile.update', 'users.update'] as $route) {
            $this->get(route(str_replace('update', 'edit', $route), $user->id))->assertOk()->assertDontSee('name="roles"', false);
            $this->patchJson(route($route, $user->id), $request)->assertJson(['success' => true]);

            $this->patchJson(route($route, $user->id), $request + $role)->assertForbidden();
            $this->patchJson(route($route, [$user->id] + $role), $request)->assertForbidden();
        }

        $this->assertSame(['accountant'], $user->roles()->pluck('name')->all());

        // Those who see the field still can
        $this->loginAs();

        $this->get(route('users.edit', $user->id))->assertOk()->assertSee('name="roles"', false);
        $this->patchJson(route('users.update', $user->id), $request + $role)->assertJson(['success' => true]);

        $this->assertSame(['admin'], $user->roles()->pluck('name')->all());
    }

    public function testANewPasswordShouldNeedTheCurrentOne()
    {
        $user = $this->createColleague();
        $user->update(['password' => 'current']);

        $this->checkPermissions();
        $this->loginAs($user);

        $profile = [
            'name' => 'Colleague',
            'email' => $this->faker->freeEmail,
            'landing_page' => 'dashboard',
            'companies' => [(string) $this->company->id],
        ];

        $new = ['password' => 'new', 'password_confirmation' => 'new'];

        foreach (['profile.update', 'users.update'] as $route) {
            $save = fn (array $fields, array $query = []) => $this->patchJson(route($route, [$user->id] + $query), $fields + $profile);

            // The form keeps what was typed when the box is unticked
            foreach ([[], ['change_password' => ''], ['change_password' => 'false']] as $box) {
                $save($new + $box)->assertJson(['success' => true]);
                $save($box, $new)->assertJson(['success' => true]);
                $this->assertPassword('current', $user);
            }

            foreach (['true', '1'] as $ticked) {
                foreach ([[], ['current_password' => ''], ['current_password' => 'wrong']] as $current) {
                    $save($new + $current + ['change_password' => $ticked])->assertJsonValidationErrorFor('current_password');
                }
            }

            $box = ['change_password' => 'true', 'current_password' => 'current'];

            foreach ([[], ['password' => 'new'], ['password' => 'new', 'password_confirmation' => 'other']] as $typed) {
                $save($typed + $box)->assertJsonValidationErrorFor('password');
            }

            $this->assertPassword('current', $user);

            $save($new + $box)->assertJson(['success' => true]);
            $this->assertPassword('new', $user);

            $user->update(['password' => 'current']);
        }
    }

    public function testSwitchingAUserOffAndOnShouldChangeNothingElse()
    {
        $user = $this->createColleague('accountant');
        $user->update(['password' => 'current']);

        $changes = [
            'name' => 'Changed',
            'email' => 'changed@example.com',
            'password' => 'new',
            'roles' => (string) Role::where('name', 'admin')->value('id'),
        ];

        $this->checkPermissions();
        $this->loginAs();

        foreach (['disable' => false, 'enable' => true, 'bulk' => false] as $action => $enabled) {
            $action == 'bulk'
                ? $this->post(route('bulk-actions.action', ['auth', 'users']), $changes + ['handle' => 'disable', 'selected' => [$user->id]])->assertOk()
                : $this->get(route('users.' . $action, [$user->id] + $changes))->assertJson(['success' => true]);

            $this->assertSame($enabled, $user->fresh()->enabled);
            $this->assertSame($user->only('name', 'email'), $user->fresh()->only('name', 'email'));
            $this->assertSame(['accountant'], $user->roles()->pluck('name')->all());
            $this->assertPassword('current', $user);
        }
    }

    public function testItShouldDeleteUser()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $this->loginAs()
            ->delete(route('users.destroy', $user->id))
            ->assertOk();

        $this->assertFlashLevel('success');

        $this->assertSoftDeleted('users', $this->getAssertRequest($request));

        $this->assertSoftDeleted('user_invitations', ['user_id' => $user->id]);
    }

    public function testItShouldSeeLoginPage()
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSeeText(trans('auth.login_to'));
    }

    public function testItShouldLoginUser()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $this->post(route('login'), ['email' => $user->email, 'password' => $user->password])
            ->assertOk();

        $this->isAuthenticated($user->user);
    }

    public function testItShouldNotLoginUser()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $this->post(route('login'), ['email' => $user->email, 'password' => $this->faker->password()])
            ->assertOk();

        $this->assertGuest();
    }

    public function testItShouldSendAGuestToLoginAndBackToTheRequestedPage()
    {
        // Render exceptions as production does: a guest, such as a visitor whose session expired, used to get a 500 here
        $this->withExceptionHandling();
        config(['app.debug' => false]);

        $request = array_merge($this->getRequest(), [
            'password' => 'guest-redirect',
            'password_confirmation' => 'guest-redirect',
            'companies' => [(string) $this->company->id],
        ]);

        $this->dispatch(new CreateUser($request));

        $url = route('statement-imports.index', ['company_id' => $this->company->id]);

        $this->get($url)
            ->assertRedirect(route('login'));

        $this->assertGuest();

        $this->post(route('login'), ['email' => $request['email'], 'password' => $request['password']])
            ->assertOk()
            ->assertJson(['success' => true, 'redirect' => $url]);

        $this->assertAuthenticated();
    }

    public function testItShouldLogoutUser()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $this->loginAs()
            ->get(route('logout', $user->id))
            ->assertStatus(302)
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function testItShouldSeeRegisterPage()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $this->get(route('register', ['token' => $user->invitation->token]))
            ->assertOk();

        $this->assertGuest();
    }

    public function testItShouldNotSeeRegisterPage()
    {
        $this->withExceptionHandling()
            ->get(route('register', ['token' => $this->faker->uuid]))
            ->assertForbidden();

        $this->assertGuest();
    }

    public function testItShouldRegisterUser()
    {
        $request = $this->getRequest();

        $user = $this->dispatch(new CreateUser($request));

        $password = $this->faker->password;

        $data = [
            'token' => $user->invitation->token,
            'password' => $password,
            'password_confirmation' => $password,
        ];

        $this->post(route('register.store'), $data)
            ->assertOk()
            ->assertJson([
                'redirect' => url('/'),
            ]);

        $this->assertFlashLevel('success');

        $this->assertSoftDeleted('user_invitations', ['user_id' => $user->id]);

        $this->isAuthenticated($user->user);
    }

    public function testItShouldNotRegisterUser()
    {
        $password = $this->faker->password;

        $data = [
            'token' => $this->faker->uuid,
            'password' => $password,
            'password_confirmation' => $password,
        ];

        $this->withExceptionHandling()
            ->post(route('register.store'), $data)
            ->assertForbidden();

        $this->assertGuest();
    }

    protected function assertPassword(string $password, User $user)
    {
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
    }

    public function getRequest()
    {
        return User::factory()->enabled()->raw();
    }

    public function getAssertRequest($request)
    {
        unset($request['password']);
        unset($request['password_confirmation']);
        unset($request['remember_token']);
        unset($request['roles']);
        unset($request['companies']);

        return $request;
    }
}
