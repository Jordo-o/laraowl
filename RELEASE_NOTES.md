# LaraOwl v1.3.0

## User and team management

- Instance operators can create accounts and add existing users to shared teams from **Settings → Users**.
- Team owners can add members and admins from their team settings. Team admins can add regular members to their own teams without access to instance-wide user management.
- New accounts receive a single-use password setup link by email. Pending setup emails can be resent; existing accounts retain their passwords and other team memberships.
- Team invitation roles are checked against the inviter's permissions. Public registration does not need to be enabled.

## Upgrade

1. Back up your database, storage, and environment configuration before upgrading.
2. Run database migrations for the new account setup status. Docker runs migrations when the app starts; for a native installation, run `php artisan migrate --force` and restart the workers, scheduler and Reverb.
3. Set `APP_URL` to your public HTTPS URL and configure a real mail transport (such as SMTP) to deliver password setup links. A log or array mailer will leave accounts pending.
4. Keep `ALLOW_REGISTRATION=false` if you want account creation to remain restricted to authorized instance operators and team managers.

The Laravel monitoring client does not need an update for these server-side features.
