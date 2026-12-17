<?php

use App\Enums\TeamRole;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;

test('instance operators can remove a member or admin from any team without joining it', function () {
    $operator = User::factory()->create();
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $admin = User::factory()->create();
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $otherTeam->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $otherTeam->members()->attach($member, ['role' => TeamRole::Member->value]);
    $member->switchTeam($team);

    $project = Project::factory()->create(['team_id' => $team->id]);
    $otherProject = Project::factory()->create(['team_id' => $otherTeam->id]);
    $issue = Issue::create(['project_id' => $project->id, 'hash' => 'a', 'title' => 'Issue', 'message' => '', 'assigned_to' => $member->id]);
    $otherIssue = Issue::create(['project_id' => $otherProject->id, 'hash' => 'b', 'title' => 'Other issue', 'message' => '', 'assigned_to' => $member->id]);
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id, 'email' => $member->email, 'invited_by' => $owner->id,
    ]);

    $this->actingAs($operator)->delete(route('instance-users.memberships.destroy', [$team->id, $member->id]))
        ->assertRedirect(route('instance-users.index'));
    $this->delete(route('instance-users.memberships.destroy', [$team->id, $admin->id]))
        ->assertRedirect(route('instance-users.index'));

    expect($member->fresh())->not->toBeNull()
        ->and($member->belongsToTeam($team))->toBeFalse()
        ->and($member->belongsToTeam($otherTeam))->toBeTrue()
        ->and($member->fresh()->current_team_id)->toBe($member->personalTeam()->id)
        ->and($admin->fresh())->not->toBeNull()
        ->and($admin->belongsToTeam($team))->toBeFalse()
        ->and($operator->belongsToTeam($team))->toBeFalse()
        ->and($project->fresh())->not->toBeNull()
        ->and($issue->fresh()->assigned_to)->toBeNull()
        ->and($otherIssue->fresh()->assigned_to)->toBe($member->id)
        ->and($invitation->fresh())->toBeNull();
});

test('central membership removal cannot be used by non operators or to remove owners', function () {
    $operator = User::factory()->create();
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $outsider = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);

    $url = route('instance-users.memberships.destroy', [$team->id, $member->id]);
    foreach ([$owner, $admin, $member, $outsider] as $actor) {
        $this->actingAs($actor)->delete($url)->assertForbidden();
    }

    $this->actingAs($operator)->delete(route('instance-users.memberships.destroy', [$team->id, $owner->id]))->assertForbidden();
    $this->delete(route('instance-users.memberships.destroy', [$team->id, $outsider->id]))->assertForbidden();

    expect($owner->belongsToTeam($team))->toBeTrue()
        ->and($member->belongsToTeam($team))->toBeTrue()
        ->and($outsider->fresh())->not->toBeNull();
});

test('operators can also remove non owners from another users personal team', function () {
    $operator = User::factory()->create();
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $personal = $owner->personalTeam();
    $personal->members()->attach($member, ['role' => TeamRole::Member->value]);
    $member->switchTeam($personal);

    $this->actingAs($operator)->delete(route('instance-users.memberships.destroy', [$personal->id, $owner->id]))->assertForbidden();
    $this->delete(route('instance-users.memberships.destroy', [$personal->id, $member->id]))
        ->assertRedirect(route('instance-users.index'));

    expect($owner->belongsToTeam($personal))->toBeTrue()
        ->and($member->belongsToTeam($personal))->toBeFalse()
        ->and($member->fresh()->current_team_id)->toBe($member->personalTeam()->id);
});

test('an instance operator who is a team member may remove a team admin from team settings', function () {
    $operator = User::factory()->create();
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $team->members()->attach($operator, ['role' => TeamRole::Member->value]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);

    $this->actingAs($operator)->delete(route('teams.members.destroy', [$team, $admin]))
        ->assertRedirect(route('teams.edit', $team));

    expect($admin->belongsToTeam($team))->toBeFalse()
        ->and($operator->teamRole($team))->toBe(TeamRole::Member);
});
