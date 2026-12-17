# LaraOwl v1.3.1

## User and team management

- Instance operators can remove accounts and remove non-owner team members from any team in **Settings → Users**, without joining that team.
- Team owners can remove admins and members; team admins can remove regular members from their own teams. Removing a membership preserves the account and other team memberships.
- Transfer shared team ownership to another active member from team settings or the central user management page. Owners cannot be removed before ownership is transferred.
- Account removal revokes access and protects projects and shared teams from implicit deletion. Move personal projects and remove other personal-team members before deleting their owner.

## Project management

- Instance operators can list all active projects, including personal projects, in **Settings → Projects**.
- Move projects into shared teams while retaining their monitoring history and API tokens. Destination team members gain access to the project; the central overview does not grant automatic access to its dashboard, logs or credentials.

## Upgrade

Back up your database and configuration before upgrading. No new database migration is introduced by this version. The Laravel monitoring client does not need an update.
