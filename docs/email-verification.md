# Email verification

New accounts must verify their email before using Externa. Follow the link while signed in. If the link expires, request another from the verification screen or your profile. Changing the email address requires fresh proof for SSO linking.

Existing accounts keep local access after upgrading. Automatic SSO linking requires proof of the current mailbox, even when an administrator originally created the account. An existing SSO link still works.

Changing your email in profile settings removes existing passkeys, authenticator enrollment, and recovery codes. Verify the new address before enrolling replacement factors.

Verification revokes earlier browser sessions and unproven passkeys. Verify your email address before enrolling a passkey or an authenticator app. Password reset preserves enrolled factors. Until mailbox ownership is verified, a reset suspends passwordless sign-in using earlier passkeys. A reset of an unproven password or a first automatic SSO link without a prior ownership-proven reset also removes API and MCP credentials. The first automatic link withdraws any password that did not come from an emailed reset and retires passkeys that predate recovery of an unproven password.

When an operator independently verifies a mailbox with the recovery command, Externa clears the earlier passkeys, authenticator enrollment and recovery codes. The user can enroll new factors after verification.

See the [upgrade guide](../UPGRADING.md#email-verification) for operator recovery when mail is unavailable or SSO-only mode prevents a local sign-in.
