<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\AccountSetupNotification;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    config(['mail.default' => 'smtp']);
    Notification::fake();

    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->member = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();

    $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
    $this->team->members()->attach($this->admin, ['role' => TeamRole::Admin->value]);
    $this->team->members()->attach($this->member, ['role' => TeamRole::Member->value]);
    $this->otherTeam->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
});

test('team admins can provision a new member only in their own team', function () {
    $this->actingAs($this->admin)->post(route('teams.members.store', $this->team), [
        'name' => 'New teammate',
        'email' => 'NEW@example.com',
        'role' => 'member',
        'team_id' => $this->otherTeam->id,
    ])->assertSessionHasNoErrors()->assertRedirect(route('teams.edit', $this->team));

    $account = User::where('email', 'new@example.com')->sole();
    expect($account->password_setup_pending)->toBeTrue()
        ->and($account->teamRole($this->team))->toBe(TeamRole::Member)
        ->and($account->belongsToTeam($this->otherTeam))->toBeFalse()
        ->and($account->current_team_id)->toBe($this->team->id)
        ->and($account->personalTeam())->not->toBeNull();

    Notification::assertSentTo($account, AccountSetupNotification::class);
});

test('existing accounts retain their password, profile and current team', function () {
    $account = User::factory()->create(['email' => 'existing@example.com']);
    $original = $account->refresh()->getAttributes();
    $this->otherTeam->members()->attach($account, ['role' => TeamRole::Member->value]);

    $this->actingAs($this->admin)->post(route('teams.members.store', $this->team), [
        'email' => 'EXISTING@example.com', 'name' => 'Ignore this', 'role' => 'member',
    ])->assertSessionHasNoErrors();

    expect($account->refresh()->getAttributes())->toEqual($original)
        ->and($account->teamRole($this->team))->toBe(TeamRole::Member)
        ->and($account->teamRole($this->otherTeam))->toBe(TeamRole::Member);

    $this->post(route('teams.members.store', $this->team), [
        'email' => $account->email, 'role' => 'member',
    ])->assertSessionHasErrors('email');

    Notification::assertNothingSent();
});

test('members and foreign team admins cannot provision users', function () {
    $payload = ['name' => 'New', 'email' => 'new@example.com', 'role' => 'member'];

    $this->actingAs($this->member)->post(route('teams.members.store', $this->team), $payload)->assertForbidden();
    $this->actingAs($this->admin)->post(route('teams.members.store', $this->otherTeam), $payload)->assertForbidden();
    $this->post(route('teams.members.store', $this->admin->personalTeam()), $payload)->assertForbidden();
    $this->post(route('instance-users.store'), $payload)->assertForbidden();
    $this->get(route('instance-users.index'))->assertForbidden();

    $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
    Notification::assertNothingSent();
});

test('only owners may grant admin access and nobody may assign ownership', function () {
    $payload = ['name' => 'New', 'email' => 'new@example.com'];

    foreach (['admin', 'owner'] as $role) {
        $this->actingAs($this->admin)->post(route('teams.members.store', $this->team), [...$payload, 'role' => $role])
            ->assertSessionHasErrors('role');
        $this->post(route('teams.invitations.store', $this->team), ['email' => $payload['email'], 'role' => $role])
            ->assertSessionHasErrors('role');
    }

    $this->actingAs($this->owner)->post(route('teams.members.store', $this->team), [...$payload, 'role' => 'owner'])
        ->assertSessionHasErrors('role');
    $this->post(route('teams.invitations.store', $this->team), ['email' => $payload['email'], 'role' => 'owner'])
        ->assertSessionHasErrors('role');

    $this->post(route('teams.members.store', $this->team), [...$payload, 'role' => 'admin'])->assertSessionHasNoErrors();

    expect(User::where('email', $payload['email'])->sole()->teamRole($this->team))->toBe(TeamRole::Admin);
});

test('team admins may resend setup emails only for pending members of their team', function () {
    $pending = User::factory()->create(['password_setup_pending' => true]);
    $foreign = User::factory()->create(['password_setup_pending' => true]);
    $privileged = User::factory()->create(['password_setup_pending' => true]);

    $this->team->members()->attach($pending, ['role' => TeamRole::Member->value]);
    $this->team->members()->attach($privileged, ['role' => TeamRole::Admin->value]);
    $this->otherTeam->members()->attach($foreign, ['role' => TeamRole::Member->value]);

    $this->actingAs($this->admin)->post(route('teams.members.resend-setup', [$this->team, $pending]))
        ->assertRedirect(route('teams.edit', $this->team));

    foreach ([$foreign, $privileged, $this->member] as $account) {
        $this->post(route('teams.members.resend-setup', [$this->team, $account]))->assertForbidden();
    }
    $this->post(route('teams.members.resend-setup', [$this->otherTeam, $foreign]))->assertForbidden();

    Notification::assertSentToTimes($pending, AccountSetupNotification::class, 1);
    Notification::assertNotSentTo($foreign, AccountSetupNotification::class);
    Notification::assertNotSentTo($privileged, AccountSetupNotification::class);
    Notification::assertNotSentTo($this->member, AccountSetupNotification::class);
});

test('team settings expose only the roles each actor may assign', function () {
    $this->actingAs($this->admin)->get(route('teams.edit', $this->team))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('availableAddRoles', 1)
            ->where('availableAddRoles.0.value', 'member')
            ->has('availableInvitationRoles', 1));

    $this->actingAs($this->member)->get(route('teams.edit', $this->team))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('availableAddRoles', 0)
            ->has('availableInvitationRoles', 0));
});

test('previously issued invitations cannot grant a role above the inviters permissions', function () {
    $account = User::factory()->create();
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $this->team->id,
        'email' => $account->email,
        'role' => TeamRole::Admin,
        'invited_by' => $this->admin->id,
    ]);

    $this->actingAs($account)->get(route('invitations.accept', $invitation))->assertSessionHasErrors('invitation');
    expect($account->belongsToTeam($this->team))->toBeFalse();
});
