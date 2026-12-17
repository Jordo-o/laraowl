<?php

namespace App\Services;

use App\Actions\Teams\CreateTeam;
use App\Models\User;
use App\Notifications\AccountSetupNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Throwable;

class AccountProvisioningService
{
    public function __construct(private CreateTeam $createTeam) {}

    /** Create an account with an unknown password and its personal workspace. */
    public function createPendingUser(string $name, string $email): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Str::random(64),
        ]);
        $user->forceFill(['password_setup_pending' => true])->save();

        $this->createTeam->handle($user, $user->name."'s Team", true);

        return $user;
    }

    public function sendSetupEmail(User $user, bool $created = false): void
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

    public function mailCanDeliver(?string $mailer = null, array $visited = []): bool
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
