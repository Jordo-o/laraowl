<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Teams\CreateTeam;
use App\Concerns\ProfileValidationRules;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Notifications\AccountSetupNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class InstanceUserController extends Controller
{
    use ProfileValidationRules;

    public function index(Request $request): Response
    {
        $this->authorizeOperator($request);

        return Inertia::render('settings/instance-users', [
            'users' => User::query()->with('teams:id,name,is_personal')->orderBy('name')->get()
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'password_setup_pending' => $user->password_setup_pending,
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
            'mailReady' => $this->mailCanDeliver(),
        ]);
    }

    public function store(Request $request, CreateTeam $createTeam): RedirectResponse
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

        $user = DB::transaction(function () use ($validated, $createTeam) {
            User::query()->lockForUpdate()->findOrFail(auth()->id());

            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Str::random(64),
            ]);
            $user->forceFill(['password_setup_pending' => true])->save();

            $createTeam->handle($user, $user->name."'s Team", true);

            if (! empty($validated['team_id'])) {
                $team = Team::query()->where('is_personal', false)->findOrFail($validated['team_id']);
                $this->attachMember($user, $team, TeamRole::from($validated['role']));
                $user->switchTeam($team);
            }

            return $user;
        });

        $this->sendSetupEmail($user, created: true);

        return to_route('instance-users.index');
    }

    public function resendSetup(Request $request, User $user): RedirectResponse
    {
        $this->authorizeOperator($request);
        abort_unless($user->password_setup_pending, 403);

        $this->sendSetupEmail($user);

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

    private function sendSetupEmail(User $user, bool $created = false): void
    {
        if (! $this->mailCanDeliver()) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => $created
                ? __('User created. Configure a delivery mailer, then resend the setup email.')
                : __('Configure a delivery mailer before sending setup emails.')]);

            return;
        }

        try {
            $token = DB::transaction(function () use ($user) {
                $user = User::query()->lockForUpdate()->findOrFail($user->id);
                if (! $user->password_setup_pending) {
                    return null;
                }

                return Password::broker(config('fortify.passwords'))->createToken($user);
            });

            if ($token === null) {
                return;
            }

            $user->notify(new AccountSetupNotification($token));

            Inertia::flash('toast', ['type' => 'success', 'message' => $created
                ? __('User created and setup email sent.')
                : __('Setup email sent.')]);
        } catch (Throwable $exception) {
            // Do not log transport exceptions that may contain the setup URL.
            Log::warning('Account setup email failed.', ['user_id' => $user->id, 'exception' => $exception::class]);
            Inertia::flash('toast', ['type' => 'error', 'message' => $created
                ? __('User created, but the setup email could not be sent. Please retry.')
                : __('The setup email could not be sent. Please retry.')]);
        }
    }

    private function mailCanDeliver(?string $mailer = null, array $visited = []): bool
    {
        $mailer ??= config('mail.default');
        if (! $mailer || in_array($mailer, $visited, true)) {
            return false;
        }

        $configuration = config('mail.mailers.'.$mailer, []);
        $transport = $configuration['transport'] ?? null;

        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $children = $configuration['mailers'] ?? [];

            return $children !== [] && collect($children)->every(fn ($child) => $this->mailCanDeliver($child, [...$visited, $mailer]));
        }

        return $transport !== null && ! in_array($transport, ['log', 'array'], true);
    }
}
