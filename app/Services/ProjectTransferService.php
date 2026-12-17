<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProjectTransferService
{
    public function move(User $actor, Project $project, Team $source, Team $destination, bool $asOperator = false): void
    {
        if ($source->id === $destination->id) {
            throw ValidationException::withMessages(['team_id' => __('Choose a different team.')]);
        }

        DB::transaction(function () use ($actor, $project, $source, $destination, $asOperator) {
            $teams = Team::query()->whereKey([$source->id, $destination->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $teams->get($source->id);
            $destination = $teams->get($destination->id);
            abort_unless($source && $destination, 404);

            if ($asOperator) {
                abort_unless($actor->isInstanceOperator(), 403);
                if ($destination->is_personal || ! $destination->owner()) {
                    throw ValidationException::withMessages(['team_id' => __('Choose a shared team with an owner.')]);
                }
            } else {
                abort_unless($actor->ownsTeam($source) && $actor->ownsTeam($destination), 403);
            }

            $lockedProject = $source->projects()->lockForUpdate()->findOrFail($project->id);
            $lockedProject->update(['team_id' => $destination->id]);
            $lockedProject->issues()
                ->whereNotNull('assigned_to')
                ->whereNotIn('assigned_to', $destination->members()->select('users.id')->getQuery())
                ->update(['assigned_to' => null]);
        }, 3);
    }
}
