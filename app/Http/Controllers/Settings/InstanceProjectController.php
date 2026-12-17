<?php

namespace App\Http\Controllers\Settings;

use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Services\ProjectTransferService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InstanceProjectController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->isInstanceOperator(), 403);

        return Inertia::render('settings/instance-projects', [
            'projects' => Project::query()->whereHas('team')
                ->with('team:id,name,is_personal')->orderBy('name')->get(['id', 'name', 'team_id'])
                ->map(fn (Project $project) => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'team' => [
                        'id' => $project->team->id,
                        'name' => $project->team->name,
                        'is_personal' => $project->team->is_personal,
                    ],
                ]),
            'availableTeams' => Team::query()->where('is_personal', false)
                ->whereHas('memberships', fn ($query) => $query->where('role', TeamRole::Owner->value))
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function transfer(Request $request, Project $project, ProjectTransferService $transfers): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor?->isInstanceOperator(), 403);

        $validated = $request->validate([
            'source_team_id' => ['required', 'integer'],
            'team_id' => ['required', 'integer', Rule::exists('teams', 'id')->where('is_personal', false)->whereNull('deleted_at')],
        ]);

        $source = $project->team()->firstOrFail();
        abort_unless($source->id === (int) $validated['source_team_id'], 409, __('The project has already moved. Refresh the list.'));
        $destination = Team::query()->where('is_personal', false)->findOrFail($validated['team_id']);
        $transfers->move($actor, $project, $source, $destination, asOperator: true);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Project moved successfully.')]);

        return to_route('instance-projects.index');
    }
}
