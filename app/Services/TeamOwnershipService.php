<?php

namespace App\Services;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TeamOwnershipService
{
    public function transfer(User $actor, Team $team, User $target, bool $asOperator = false, ?int $expectedOwnerId = null): void
    {
        DB::transaction(function () use ($actor, $team, $target, $asOperator, $expectedOwnerId) {
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            abort_if($team->is_personal, 403);
            abort_unless($asOperator ? $actor->isInstanceOperator() : $actor->ownsTeam($team), 403);

            $owner = $team->owner();
            abort_unless($owner && ($asOperator || $owner->id === $actor->id), 403);
            abort_if($expectedOwnerId !== null && $owner->id !== $expectedOwnerId, 409, __('Team ownership has changed. Refresh the list.'));

            $target = User::query()->lockForUpdate()->findOrFail($target->id);
            $role = $target->teamRole($team);
            abort_unless($role && $role !== TeamRole::Owner && ! $target->password_setup_pending, 403);

            $team->memberships()->where('user_id', $owner->id)->update(['role' => TeamRole::Admin->value]);
            $team->memberships()->where('user_id', $target->id)->update(['role' => TeamRole::Owner->value]);
        }, 3);
    }
}
