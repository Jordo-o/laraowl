<?php

use App\Enums\TeamRole;
use App\Http\Middleware\CheckOnboarding;
use App\Models\Team;
use App\Models\User;
use App\Notifications\AccountSetupNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Features;

beforeEach(function () {
    config(['mail.default' => 'smtp']);
    Notification::fake();
});

test('only the instance operator may view or modify accounts', function () {
    $operator = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create(['is_personal' => false]);

    $this->get(route('instance-users.index'))->assertRedirect(route('login'));

    $this->actingAs($member)->get(route('instance-users.index'))->assertForbidden();
    $this->post(route('instance-users.store'), ['name' => 'Other', 'email' => 'other@example.com'])->assertForbidden();
    $this->post(route('instance-users.memberships.store', $operator), ['team_id' => $team->id, 'role' => 'admin'])->assertForbidden();
    $this->post(route('instance-users.resend-setup', $operator))->assertForbidden();

    $this->actingAs($operator)->get(route('instance-users.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/instance-users')
            ->where('auth.isInstanceOperator', true)
            ->has('users', 2)
            ->has('availableTeams', 1)
            ->missing('users.0.password'));
});

test('an operator provisions an account and emails a one-time password setup link', function () {
    $operator = User::factory()->create();
    $team = Team::factory()->create(['is_personal' => false]);
    config(['fortify.features' => array_values(array_diff(config('fortify.features'), [Features::registration()]))]);

    $this->actingAs($operator)->post(route('instance-users.store'), [
        'name' => 'New colleague',
        'email' => 'Colleague@example.com',
        'team_id' => $team->id,
        'role' => 'member',
    ])->assertSessionHasNoErrors()->assertRedirect(route('instance-users.index'));

    $account = User::where('email', 'colleague@example.com')->sole();
    expect($account->password_setup_pending)->toBeTrue()
        ->and($account->current_team_id)->toBe($team->id)
        ->and($account->teamRole($team))->toBe(TeamRole::Member)
        ->and($account->personalTeam())->not->toBeNull();

    $notification = Notification::sent($account, AccountSetupNotification::class)->sole();
    expect(Password::broker(config('fortify.passwords'))->tokenExists($account, $notification->token))->toBeTrue();

    Auth::logout();
    $this->post(route('password.update'), [
        'email' => $account->email,
        'token' => $notification->token,
        'password' => 'new-secure-password',
        'password_confirmation' => 'new-secure-password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect($account->refresh()->password_setup_pending)->toBeFalse()
        ->and(Hash::check('new-secure-password', $account->password))->toBeTrue()
        ->and(Password::broker(config('fortify.passwords'))->tokenExists($account, $notification->token))->toBeFalse();

    $this->actingAs($operator)->post(route('instance-users.resend-setup', $account))->assertForbidden();
});

test('the setup email can be resent for pending accounts and invalidates the previous link', function () {
    $operator = User::factory()->create();
    $account = User::factory()->create();
    $account->forceFill(['password_setup_pending' => true])->save();
    $oldToken = Password::broker(config('fortify.passwords'))->createToken($account);

    $this->actingAs($operator)->post(route('instance-users.resend-setup', $account))
        ->assertRedirect(route('instance-users.index'));

    $notification = Notification::sent($account, AccountSetupNotification::class)->sole();

    expect(Password::broker(config('fortify.passwords'))->tokenExists($account, $oldToken))->toBeFalse()
        ->and(Password::broker(config('fortify.passwords'))->tokenExists($account, $notification->token))->toBeTrue();
});

test('duplicate emails and owner roles are rejected', function () {
    $operator = User::factory()->create(['email' => 'owner@example.com']);
    $team = Team::factory()->create(['is_personal' => false]);

    $this->actingAs($operator)->post(route('instance-users.store'), [
        'name' => 'Duplicate', 'email' => 'OWNER@example.com',
    ])->assertSessionHasErrors('email');

    $this->post(route('instance-users.store'), [
        'name' => 'Invalid', 'email' => 'invalid@example.com', 'team_id' => $team->id, 'role' => 'owner',
    ])->assertSessionHasErrors('role');

    expect(User::count())->toBe(1);
    Notification::assertNothingSent();
});

test('operators can add existing users to shared teams without overwriting existing roles', function () {
    $operator = User::factory()->create();
    $account = User::factory()->create();
    $team = Team::factory()->create(['is_personal' => false]);

    $this->actingAs($operator)->post(route('instance-users.memberships.store', $account), [
        'team_id' => $team->id, 'role' => 'member',
    ])->assertSessionHasNoErrors();

    $this->post(route('instance-users.memberships.store', $account), [
        'team_id' => $team->id, 'role' => 'admin',
    ])->assertSessionHasErrors('team_id');

    $this->post(route('instance-users.memberships.store', $account), [
        'team_id' => $operator->personalTeam()->id, 'role' => 'member',
    ])->assertSessionHasErrors('team_id');

    expect($account->teamRole($team))->toBe(TeamRole::Member);
    Notification::assertNothingSent();
});

test('a log mailer leaves a pending account without generating or exposing a setup token', function () {
    config(['mail.default' => 'log']);
    $operator = User::factory()->create();

    $this->actingAs($operator)->post(route('instance-users.store'), [
        'name' => 'Pending', 'email' => 'pending@example.com',
    ])->assertRedirect(route('instance-users.index'));

    $account = User::where('email', 'pending@example.com')->sole();
    expect($account->password_setup_pending)->toBeTrue();
    $this->assertDatabaseMissing('password_reset_tokens', ['email' => $account->email]);
    Notification::assertNothingSent();
});

test('user management is available during instance onboarding', function () {
    $operator = User::factory()->create();

    $this->withMiddleware(CheckOnboarding::class)
        ->actingAs($operator)
        ->get(route('instance-users.index'))
        ->assertOk();
});

test('the instance operator cannot transfer operator privileges by deleting their account', function () {
    $operator = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($operator)->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertForbidden();

    expect($operator->fresh())->not->toBeNull()
        ->and($other->isInstanceOperator())->toBeFalse();
});
