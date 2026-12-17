<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

test('the instance operator can delete an account without deleting shared monitoring data', function () {
    $operator = User::factory()->create();
    $account = User::factory()->create();
    $personalTeamId = $account->personalTeam()->id;
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $team->members()->attach($operator, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($account, ['role' => TeamRole::Member->value]);

    $token = $account->createToken('test')->accessToken;
    $resetToken = Password::broker(config('fortify.passwords'))->createToken($account);
    DB::table('sessions')->insert([
        'id' => 'deleted-account-session', 'user_id' => $account->id,
        'payload' => '', 'last_activity' => now()->timestamp,
    ]);
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => $account->email,
        'invited_by' => $operator->id,
    ]);

    $this->actingAs($operator)->delete(route('instance-users.destroy', $account))
        ->assertRedirect(route('instance-users.index'));

    expect($account->fresh())->toBeNull()
        ->and($project->fresh())->not->toBeNull()
        ->and($team->fresh())->not->toBeNull()
        ->and($token->fresh())->toBeNull()
        ->and($invitation->fresh())->toBeNull()
        ->and(Password::broker(config('fortify.passwords'))->tokenExists($account, $resetToken))->toBeFalse();

    $this->assertDatabaseMissing('team_members', ['user_id' => $account->id]);
    $this->assertDatabaseMissing('teams', ['id' => $personalTeamId]);
    $this->assertDatabaseMissing('sessions', ['id' => 'deleted-account-session']);
    $this->assertAuthenticatedAs($operator);
});

test('team admins and other users cannot delete accounts centrally', function () {
    $operator = User::factory()->create();
    $admin = User::factory()->create();
    $account = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($operator, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($account, ['role' => TeamRole::Member->value]);

    $this->actingAs($admin)->delete(route('instance-users.destroy', $account))->assertForbidden();
    $this->actingAs($account)->delete(route('instance-users.destroy', $admin))->assertForbidden();
    $this->actingAs($operator)->delete(route('instance-users.destroy', $operator))->assertForbidden();

    expect($account->fresh())->not->toBeNull()
        ->and($operator->fresh())->not->toBeNull();
});

test('shared team ownership blocks account deletion until it is transferred', function () {
    $operator = User::factory()->create();
    $owner = User::factory()->create();
    $successor = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($successor, ['role' => TeamRole::Member->value]);

    $this->actingAs($operator)->delete(route('instance-users.destroy', $owner))->assertForbidden();
    $this->actingAs($owner)->delete(route('profile.destroy'), ['password' => 'password'])->assertForbidden();

    $this->post(route('teams.members.transfer-ownership', [$team, $successor]))
        ->assertRedirect(route('teams.edit', $team));

    expect($owner->teamRole($team))->toBe(TeamRole::Admin)
        ->and($successor->teamRole($team))->toBe(TeamRole::Owner);

    $this->actingAs($operator)->delete(route('instance-users.destroy', $owner))->assertRedirect(route('instance-users.index'));
    expect($owner->fresh())->toBeNull()
        ->and($team->fresh()->owner()->id)->toBe($successor->id);
});

test('accounts with projects or other members in their personal team are protected', function () {
    $operator = User::factory()->create();
    $account = User::factory()->create();
    $other = User::factory()->create();
    $team = $account->personalTeam();
    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->actingAs($operator)->delete(route('instance-users.destroy', $account))->assertForbidden();
    expect($project->fresh())->not->toBeNull();

    $project->delete();
    $team->members()->attach($other, ['role' => TeamRole::Member->value]);

    $this->delete(route('instance-users.destroy', $account))->assertForbidden();
    expect($account->fresh())->not->toBeNull()
        ->and($team->fresh())->not->toBeNull()
        ->and($other->belongsToTeam($team))->toBeTrue();
});


test('instance operators can transfer ownership centrally when the previous owner cannot log in', function () {
    $operator = User::factory()->create();
    $owner = User::factory()->create();
    $successor = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($successor, ['role' => TeamRole::Admin->value]);

    $route = route('instance-users.transfer-ownership', ['team' => $team->id, 'user' => $successor->id]);
    $this->actingAs($successor)->post($route, ['owner_id' => $owner->id])->assertForbidden();
    $this->actingAs($operator)->post($route, ['owner_id' => $operator->id])->assertStatus(409);
    $this->post($route, ['owner_id' => $owner->id])->assertRedirect(route('instance-users.index'));

    expect($team->owner()->id)->toBe($successor->id)
        ->and($owner->teamRole($team))->toBe(TeamRole::Admin)
        ->and($operator->belongsToTeam($team))->toBeFalse();

    $this->delete(route('instance-users.destroy', $owner))->assertRedirect(route('instance-users.index'));
    expect($owner->fresh())->toBeNull();
});
