# 0012 Roles, Groups, Initial Admin and Username

## Status
Accepted

## Context
Every product needs roles, permissions and (usually) groups, plus the usual seeder for the initial super admin with its credentials in `.env`. Each product had built these its own way. Externa-core's `externa:install` asks "Run db:seed (roles + super admin)?" with default yes, and config defaults to `superadmin@example.com` / `password`. An install accepting defaults in production gets a super admin whose credentials everyone knows.

## Decision
- Every product has roles and permissions through `spatie/laravel-permission`: `RoleEnum` (`super-admin` through `Gate::before`, `admin`, `reader`, plus product roles), `PermissionEnum`, and `<app>:sync-permissions`.
- Every product has user groups, with externa-core's shape: instance-level groups, soft deletes, pivot to users and pivot to roles. A product that truly has no use for groups declares it as a divergence.
- The initial super admin comes from `.env` with the same four keys everywhere: `INITIAL_SUPER_ADMIN_FIRST_NAME=Super`, `INITIAL_SUPER_ADMIN_LAST_NAME=Admin`, `INITIAL_SUPER_ADMIN_EMAIL=superadmin@example.com`, `INITIAL_SUPER_ADMIN_PASSWORD`, read through `config/super_admin.php`, and seeded by `CreateSuperAdminSeeder`.
- The default email is `superadmin@example.com` (RFC 2606 reserved, never receives mail). A real domain would receive password-reset and verification mail of every self-hosted install left on defaults.
- The default password `password` applies **only in `local` and `testing`**. Outside those environments the seeder creates the admin **only when `INITIAL_SUPER_ADMIN_PASSWORD` is explicitly set, is not `password` (case-insensitive) and passes `Password::defaults()`**; otherwise it creates nothing and says why. It never modifies an existing user. `<app>:install` asks for credentials, or fails closed under `--no-interaction`, using the same validation.
- Every product has `users.username`: string, nullable, unique, stored lowercase. Login stays by email. Uses: @mentions, OIDC `preferred_username` claim (Signaculum), directory account name for LDAP users.
- signaculum-core adopts Spatie roles and permissions and user groups before its beta. Instance-level roles move from `is_instance_admin` to `RoleEnum`. Organisation roles stay JSON on the membership (declared divergence, feeds OIDC claims). So Signaculum runs Spatie with `teams => false`.

## Alternatives Considered
- Keep per-product auth setup: rejected as it creates inconsistency and drift
- Real domain for default admin email: rejected as it would receive mail from every default install
- Default password `password` in all environments: rejected as it would reach production

## Consequences
- Consistent auth setup across all qiick products
- Secure defaults: no known credentials in production
- Username field available for future features (@mentions, OIDC, LDAP)
- Open question: instance-level roles when Spatie teams are on (team column is part of PK, cannot be null)

## Links
- Refines: 0011 Fleet Core Schema
- Follows: Standards Register
- Part of: Knowledge Base