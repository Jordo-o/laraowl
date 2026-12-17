<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;

test('team member roles can be updated by owners', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($owner)
        ->patch(route('teams.members.update', [$team, $member]), [
            'role' => TeamRole::Admin->value,
        ]);

    $response->assertRedirect(route('teams.edit', $team));

    expect($team->members()->where('user_id', $member->id)->first()->pivot->role->value)->toEqual(TeamRole::Admin->value);
});

test('team member roles cannot be updated by non owners', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($admin)
        ->patch(route('teams.members.update', [$team, $member]), [
            'role' => TeamRole::Admin->value,
        ]);

    $response->assertForbidden();
});

test('team members can be removed by owners', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($owner)
        ->delete(route('teams.members.destroy', [$team, $member]));

    $response->assertRedirect(route('teams.edit', $team));

    expect($member->fresh()->belongsToTeam($team))->toBeFalse();
});

test('ordinary members cannot remove team members', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($member)
        ->delete(route('teams.members.destroy', [$team, $admin]));

    $response->assertForbidden();
});

test('team owner cannot be removed', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $response = $this
        ->actingAs($owner)
        ->delete(route('teams.members.destroy', [$team, $owner]));

    $response->assertForbidden();

    expect($owner->fresh()->belongsToTeam($team))->toBeTrue();
});

test('team member role cannot be set to owner', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $response = $this
        ->actingAs($owner)
        ->patch(route('teams.members.update', [$team, $member]), [
            'role' => TeamRole::Owner->value,
        ]);

    $response->assertSessionHasErrors('role');

    expect($team->members()->where('user_id', $member->id)->first()->pivot->role->value)->toEqual(TeamRole::Member->value);
});

test('removed member current team is set to personal team', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $personalTeam = $member->personalTeam();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $member->update(['current_team_id' => $team->id]);

    $this
        ->actingAs($owner)
        ->delete(route('teams.members.destroy', [$team, $member]));

    expect($member->fresh()->current_team_id)->toEqual($personalTeam->id);
});


test('team admins can remove regular members only from their own team', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $peer = User::factory()->create();
    $member = User::factory()->create();
    $team = Team::factory()->create();
    $foreignTeam = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($peer, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $foreignTeam->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $foreignTeam->members()->attach($member, ['role' => TeamRole::Member->value]);

    $this->actingAs($admin)->delete(route('teams.members.destroy', [$team, $owner]))->assertForbidden();
    $this->delete(route('teams.members.destroy', [$team, $peer]))->assertForbidden();
    $this->delete(route('teams.members.destroy', [$foreignTeam, $member]))->assertForbidden();

    $member->switchTeam($team);

    $this->delete(route('teams.members.destroy', [$team, $member]))
        ->assertRedirect(route('teams.edit', $team));

    expect($member->fresh())->not->toBeNull()
        ->and($member->fresh()->belongsToTeam($team))->toBeFalse()
        ->and($member->fresh()->belongsToTeam($foreignTeam))->toBeTrue()
        ->and($member->fresh()->current_team_id)->toBe($member->personalTeam()->id);
});

test('ownership can only be transferred by the owner to an existing active member of a shared team', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $pending = User::factory()->create(['password_setup_pending' => true]);
    $outsider = User::factory()->create();
    $team = Team::factory()->create();

    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $team->members()->attach($pending, ['role' => TeamRole::Member->value]);

    $this->actingAs($admin)->post(route('teams.members.transfer-ownership', [$team, $member]))->assertForbidden();
    $this->actingAs($owner)->post(route('teams.members.transfer-ownership', [$team, $outsider]))->assertForbidden();
    $this->post(route('teams.members.transfer-ownership', [$team, $pending]))->assertForbidden();
    $this->post(route('teams.members.transfer-ownership', [$team, $owner]))->assertForbidden();
    $this->patch(route('teams.members.update', [$team, $owner]), ['role' => 'admin'])->assertForbidden();
    $this->post(route('teams.members.transfer-ownership', [$team, $member]))->assertRedirect(route('teams.edit', $team));

    expect($member->teamRole($team))->toBe(TeamRole::Owner)
        ->and($owner->teamRole($team))->toBe(TeamRole::Admin);

    $this->delete(route('teams.members.destroy', [$team, $member]))->assertForbidden();
});
