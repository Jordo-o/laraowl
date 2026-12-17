<?php

namespace App\Services;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AccountDeletionService
{
    public function blockingReason(User $user, bool $allowLastOperator = false): ?string
    {
        if ($user->isInstanceOperator() && (! $allowLastOperator || User::query()->whereKeyNot($user->id)->exists())) {
            return __('The instance operator cannot be deleted.');
        }

        foreach ($user->ownedTeams()->get() as $team) {
            if (! $team->is_personal) {
                return __('Transfer ownership of :team before deleting this account.', ['team' => $team->name]);
            }

            if ($team->projects()->exists() || $team->memberships()->where('user_id', '!=', $user->id)->exists()) {
                return __('Move the projects and remove other members from the personal team :team before deleting this account.', ['team' => $team->name]);
            }
        }

        return null;
    }

    public function delete(User $user, bool $allowLastOperator = false): void
    {
        DB::transaction(function () use ($user, $allowLastOperator) {
            // Serialize account changes with provisioning and team ownership changes.
            User::query()->orderBy('id')->lockForUpdate()->firstOrFail();
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            Team::query()->whereIn('id', $user->teamMemberships()->select('team_id'))
                ->orderBy('id')->lockForUpdate()->get();

            $reason = $this->blockingReason($user, $allowLastOperator);
            abort_if($reason !== null, 403, $reason);

            // Only empty personal teams are removed. Shared projects and teams
            // are never deleted as a side effect of account removal.
            foreach ($user->ownedTeams()->where('is_personal', true)->get() as $team) {
                $team->forceDelete();
            }

            $user->tokens()->delete();
            Password::broker(config('fortify.passwords'))->deleteToken($user);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            TeamInvitation::query()->whereNull('accepted_at')
                ->whereRaw('LOWER(email) = ?', [Str::lower($user->email)])->delete();

            $user->delete();
        }, 3);
    }
}
