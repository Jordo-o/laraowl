<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('only instance operators can list projects of other users without seeing monitoring data or credentials', function () {
    $operator = User::factory()->create();
    $account = User::factory()->create();
    $personal = $account->personalTeam();
    $project = Project::factory()->create(['team_id' => $personal->id]);

    $this->actingAs($account)->get(route('instance-projects.index'))->assertForbidden();

    $this->actingAs($operator)->get(route('instance-projects.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/instance-projects')
            ->has('projects', 1)
            ->where('projects.0.name', $project->name)
            ->where('projects.0.team.is_personal', true)
            ->missing('projects.0.api_token')
            ->missing('projects.0.settings')
            ->missing('projects.0.records'));

    $this->get(route('project.settings', ['current_team' => $personal->slug, 'project' => $project->slug]))->assertForbidden();
});

test('instance operators can move personal projects to a shared team without becoming members of the source', function () {
    $operator = User::factory()->create();
    $account = User::factory()->create();
    $personal = $account->personalTeam();
    $destination = Team::factory()->create();
    $destination->members()->attach($operator, ['role' => TeamRole::Owner->value]);
    $project = Project::factory()->create(['team_id' => $personal->id]);
    $record = Record::factory()->create(['project_id' => $project->id]);
    $token = $project->api_token;
    $route = route('instance-projects.transfer', ['project' => $project->id]);

    $this->actingAs($account)->patch($route, ['source_team_id' => $personal->id, 'team_id' => $destination->id])->assertForbidden();

    $this->actingAs($operator)->patch($route, ['source_team_id' => $personal->id, 'team_id' => $operator->personalTeam()->id])
        ->assertSessionHasErrors('team_id');

    $this->patch($route, ['source_team_id' => $destination->id, 'team_id' => $destination->id])->assertStatus(409);

    $this->patch($route, ['source_team_id' => $personal->id, 'team_id' => $destination->id])
        ->assertRedirect(route('instance-projects.index'));

    expect($project->refresh()->team_id)->toBe($destination->id)
        ->and($project->api_token)->toBe($token)
        ->and($record->fresh()->project_id)->toBe($project->id)
        ->and($operator->belongsToTeam($personal))->toBeFalse();

    $this->delete(route('instance-users.destroy', $account))->assertRedirect(route('instance-users.index'));
    expect($account->fresh())->toBeNull()
        ->and($record->fresh())->not->toBeNull()
        ->and($project->fresh())->not->toBeNull();
});
