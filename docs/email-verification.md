# Email verification

Self-registered users receive a verification link after signing up. They can sign in to resend the email. Following the link while signed in verifies the current address. If the address changes, the user must verify it again. Administrators creating an account establish the original address.

Automatic SSO linking requires a verified local email address. A user with an existing SSO link can still sign in through that link and will see the verification prompt if needed.

Configure outbound mail before opening registration or [upgrading](../UPGRADING.md#email-verification) an installation that already has users.
