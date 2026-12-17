<?php

namespace App\Services;

use App\Models\Issue;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class TeamMembershipService
{
    public function remove(User $actor, Team $team, User $user): void
    {
        DB::transaction(function () use ($actor, $team, $user) {
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            Gate::forUser($actor)->authorize('removeMember', [$team, $user]);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            $team->memberships()->where('user_id', $user->id)->delete();
            Issue::query()->whereIn('project_id', $team->projects()->select('id'))
                ->where('assigned_to', $user->id)->update(['assigned_to' => null]);

            // A previously issued invitation must not silently restore access.
            $team->invitations()->whereNull('accepted_at')
                ->whereRaw('LOWER(email) = ?', [Str::lower($user->email)])->delete();

            if ($user->isCurrentTeam($team)) {
                $fallback = $user->ownedTeams()->where('is_personal', true)->first() ?? $user->fallbackTeam($team);
                if ($fallback) {
                    $user->switchTeam($fallback);
                } else {
                    $user->update(['current_team_id' => null]);
                }
            }
        }, 3);
    }
}
