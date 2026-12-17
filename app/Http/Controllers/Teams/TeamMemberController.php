<?php

namespace App\Http\Controllers\Teams;

use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\UpdateTeamMemberRequest;
use App\Models\Issue;
use App\Models\Team;
use App\Models\User;
use App\Services\AccountProvisioningService;
use App\Services\TeamOwnershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TeamMemberController extends Controller
{
    public function store(Request $request, Team $team, AccountProvisioningService $accounts): RedirectResponse
    {
        Gate::authorize('addMember', $team);

        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', 'string', Rule::in(array_column(TeamRole::assignableBy($request->user()->teamRole($team)), 'value'))],
        ]);

        [$user, $created] = DB::transaction(function () use ($team, $request, $accounts, $validated) {
            // The route determines the team; never accept a team ID from the form.
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            Gate::authorize('addMember', $team);
            $role = TeamRole::from($validated['role']);
            abort_unless(in_array($role->value, array_column(TeamRole::assignableBy($request->user()->teamRole($team)), 'value'), true), 403);

            $matches = User::query()->whereRaw('LOWER(email) = ?', [$validated['email']])->limit(2)->get();
            if ($matches->count() > 1) {
                throw ValidationException::withMessages(['email' => __('Contact the instance administrator to resolve this email address.')]);
            }

            $user = $matches->first();
            $created = $user === null;
            if ($created) {
                if (empty($validated['name'])) {
                    throw ValidationException::withMessages(['name' => __('Enter a name to create a new account.')]);
                }

                $user = $accounts->createPendingUser($validated['name'], $validated['email']);
            }

            if ($user->belongsToTeam($team)) {
                throw ValidationException::withMessages(['email' => __('This user is already a member of the team.')]);
            }

            $team->memberships()->create(['user_id' => $user->id, 'role' => $role]);

            if ($created) {
                $user->switchTeam($team);
            }

            return [$user, $created];
        });

        if ($created) {
            $accounts->sendSetupEmail($user, created: true);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Team member added.')]);
        }

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    public function resendSetup(Team $team, User $user, AccountProvisioningService $accounts): RedirectResponse
    {
        Gate::authorize('addMember', $team);

        $role = $user->teamRole($team);
        abort_unless($role && in_array($role->value, array_column(TeamRole::assignableBy(auth()->user()->teamRole($team)), 'value'), true), 403);
        abort_unless($user->password_setup_pending, 403);

        $accounts->sendSetupEmail($user);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Update the specified team member's role.
     */
    public function update(UpdateTeamMemberRequest $request, Team $team, User $user): RedirectResponse
    {
        Gate::authorize('updateMember', $team);

        $newRole = TeamRole::from($request->validated('role'));

        DB::transaction(function () use ($team, $user, $newRole) {
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            Gate::authorize('updateMember', $team);
            $membership = $team->memberships()->where('user_id', $user->id)->firstOrFail();
            abort_if($membership->role === TeamRole::Owner, 403, __('Transfer ownership instead of changing the owner role.'));
            $membership->update(['role' => $newRole]);
        }, 3);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member role updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Transfer a shared team to another active member; the former owner remains an admin.
     */
    public function transferOwnership(Request $request, Team $team, User $user, TeamOwnershipService $ownership): RedirectResponse
    {
        $ownership->transfer($request->user(), $team, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team ownership transferred.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Remove the specified team member.
     */
    public function destroy(Team $team, User $user): RedirectResponse
    {
        DB::transaction(function () use ($team, $user) {
            $team = Team::query()->lockForUpdate()->findOrFail($team->id);
            Gate::authorize('removeMember', [$team, $user]);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            $team->memberships()->where('user_id', $user->id)->delete();
            Issue::query()->whereIn('project_id', $team->projects()->select('id'))
                ->where('assigned_to', $user->id)->update(['assigned_to' => null]);

            // A previously issued invitation must not silently restore access.
            $team->invitations()->whereNull('accepted_at')
                ->whereRaw('LOWER(email) = ?', [Str::lower($user->email)])->delete();

            if ($user->isCurrentTeam($team)) {
                $fallback = $user->personalTeam() ?? $user->fallbackTeam($team);
                if ($fallback) {
                    $user->switchTeam($fallback);
                } else {
                    $user->update(['current_team_id' => null]);
                }
            }
        }, 3);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member removed.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }
}
