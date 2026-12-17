<?php

namespace App\Http\Controllers\Settings;

use App\Concerns\ProfileValidationRules;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\AccountProvisioningService;
use App\Services\TeamMembershipService;
use App\Services\TeamOwnershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InstanceUserController extends Controller
{
    use ProfileValidationRules;

    public function __construct(private AccountProvisioningService $accounts) {}

    public function index(Request $request, AccountDeletionService $deletion): Response
    {
        $this->authorizeOperator($request);

        return Inertia::render('settings/instance-users', [
            'users' => User::query()->with('teams:id,name,is_personal')->orderBy('name')->get()
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'password_setup_pending' => $user->password_setup_pending,
                    'delete_blocked_reason' => $deletion->blockingReason($user),
                    'teams' => $user->teams->map(fn (Team $team) => [
                        'id' => $team->id,
                        'name' => $team->name,
                        'role' => $team->pivot->role,
                        'is_personal' => $team->is_personal,
                    ]),
                ]),
            'availableTeams' => Team::query()->where('is_personal', false)->orderBy('name')->get(['id', 'name']),
            'availableRoles' => TeamRole::assignable(),
            'setupExpiresMinutes' => config('auth.passwords.'.config('fortify.passwords').'.expire'),
            'mailReady' => $this->accounts->mailCanDeliver(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeOperator($request);

        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
        $validated = $request->validate([
            ...$this->profileRules(),
            'team_id' => ['nullable', 'integer', $this->teamRule()],
            'role' => ['required_with:team_id', 'nullable', $this->roleRule()],
        ]);

        if (User::query()->whereRaw('LOWER(email) = ?', [$validated['email']])->exists()) {
            throw ValidationException::withMessages(['email' => __('This email address is already in use.')]);
        }

        $user = DB::transaction(function () use ($validated) {
            User::query()->lockForUpdate()->findOrFail(auth()->id());

            $user = $this->accounts->createPendingUser($validated['name'], $validated['email']);

            if (! empty($validated['team_id'])) {
                $team = Team::query()->where('is_personal', false)->findOrFail($validated['team_id']);
                $this->attachMember($user, $team, TeamRole::from($validated['role']));
                $user->switchTeam($team);
            }

            return $user;
        });

        $this->accounts->sendSetupEmail($user, created: true);

        return to_route('instance-users.index');
    }

    public function resendSetup(Request $request, User $user): RedirectResponse
    {
        $this->authorizeOperator($request);
        abort_unless($user->password_setup_pending, 403);

        $this->accounts->sendSetupEmail($user);

        return to_route('instance-users.index');
    }

    public function addMembership(Request $request, User $user): RedirectResponse
    {
        $this->authorizeOperator($request);

        $validated = $request->validate([
            'team_id' => ['required', 'integer', $this->teamRule()],
            'role' => ['required', $this->roleRule()],
        ]);

        DB::transaction(function () use ($validated, $user) {
            $team = Team::query()->where('is_personal', false)->lockForUpdate()->findOrFail($validated['team_id']);
            $this->attachMember($user, $team, TeamRole::from($validated['role']));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team member added.')]);

        return to_route('instance-users.index');
    }

    public function removeMembership(Request $request, Team $team, User $user, TeamMembershipService $memberships): RedirectResponse
    {
        $this->authorizeOperator($request);
        $memberships->remove($request->user(), $team, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team member removed.')]);

        return to_route('instance-users.index');
    }

    public function transferOwnership(Request $request, Team $team, User $user, TeamOwnershipService $ownership): RedirectResponse
    {
        $this->authorizeOperator($request);
        $validated = $request->validate(['owner_id' => ['required', 'integer']]);
        $ownership->transfer($request->user(), $team, $user, asOperator: true, expectedOwnerId: (int) $validated['owner_id']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team ownership transferred.')]);

        return to_route('instance-users.index');
    }

    public function destroy(Request $request, User $user, AccountDeletionService $deletion): RedirectResponse
    {
        $this->authorizeOperator($request);
        $deletion->delete($user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User deleted.')]);

        return to_route('instance-users.index');
    }

    private function authorizeOperator(Request $request): void
    {
        abort_unless($request->user()?->isInstanceOperator(), 403);
    }

    private function teamRule(): Exists
    {
        return Rule::exists('teams', 'id')->where('is_personal', false)->whereNull('deleted_at');
    }

    private function roleRule(): In
    {
        return Rule::in(array_column(TeamRole::assignable(), 'value'));
    }

    private function attachMember(User $user, Team $team, TeamRole $role): void
    {
        if ($user->belongsToTeam($team)) {
            throw ValidationException::withMessages(['team_id' => __('This user is already a member of the team.')]);
        }

        $team->memberships()->create(['user_id' => $user->id, 'role' => $role]);
    }
}
