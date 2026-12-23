# Email verification

New accounts must verify their email before using Externa. Follow the link while signed in. If the link expires, request another from the verification screen or your profile. Changing the email address requires fresh proof for SSO linking.

Existing accounts keep local access after upgrading. Automatic SSO linking requires proof of the current mailbox, even when an administrator originally created the account. An existing SSO link still works.

Verifying or resetting the password on an unverified account revokes earlier passkeys, TOTP enrollment and API and MCP credentials. Passkey enrollment becomes available after verification. A first automatic SSO link also withdraws any local password that did not come from an emailed reset and the credentials it could have enrolled.

See the [upgrade guide](../UPGRADING.md#email-verification) for operator recovery when mail is unavailable or SSO-only mode prevents a local sign-in.
