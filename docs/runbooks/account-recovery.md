# Account recovery

A person who lost the phone with their authenticator app and has no usable passkey cannot confirm changes to their second factors any more. Recovery codes only sign them in. An operator with shell access restores the account.

1. Open an incident or ticket for the request.
2. Verify the person's identity outside the app, for example on a video call with an ID document or through their manager. A message from the account's own email address is not enough, because the same attacker may control it.
3. Check what the account has: `php artisan externa:reset-factors person@example.com --dry-run`.
4. Remove the factors and record how you verified the identity and who you are: `php artisan externa:reset-factors person@example.com --reason="Video call with ID" --operator="Jane Doe, ticket 123"`.

The command removes the authenticator app, its recovery codes, every passkey and the password, and signs the account out of every browser. It writes a `second_factors_reset` entry to the activity log with the reason, the operator, the shell user and the host, also when the activity log is switched off. If the entry cannot be written, nothing changes. The person then sets a new password with **Forgot password**, which proves they still read the account's mailbox, and sets up a factor again. If the project requires two-factor authentication, they are asked to do so at once.

The command refuses the last administrator account that can still sign in without SSO while SSO-only sign-in is on. Turn SSO-only sign-in off first, or recover another administrator.

## Lost device or suspected compromise

- **Lost or broken device:** the steps above are enough.
- **Suspected compromise** (someone else may have used the account, its password or its keys): after the reset, also revoke the person's API keys and connected apps in the administration, review the activity log of the account, and follow the [incident runbook](incident.md).
