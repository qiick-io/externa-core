# Email verification

New accounts must verify their email before using Externa. Follow the link while signed in. If the link expires, request another from the verification screen or your profile. Changing the email address requires fresh proof for SSO linking.

Existing accounts keep local access after upgrading. Automatic SSO linking requires proof of the current mailbox, even when an administrator originally created the account. An existing SSO link to the current address still works.

Changing your email in profile settings removes existing passkeys, authenticator enrollment, and recovery codes. Verify the new address before enrolling replacement factors.

Verification revokes earlier browser sessions and unproven passkeys. Verify your email address before enrolling a passkey or an authenticator app. A reset after a pending email change clears passkeys, TOTP and recovery codes and verifies the new mailbox. A reset without a pending email change preserves enrolled factors and suspends passwordless sign-in using earlier passkeys until the mailbox is verified. Every emailed reset revokes credentials as described in [API keys after account recovery](../UPGRADING.md#api-keys-after-account-recovery). A first automatic SSO link without a prior ownership-proven reset also removes API and MCP credentials. The first automatic link withdraws any password that did not come from an emailed reset and retires passkeys that predate recovery of an unproven password.

When an operator independently verifies a mailbox with the recovery command, Externa clears the earlier passkeys, authenticator enrollment and recovery codes. It ends previous browser sessions and revokes connected apps and personal API keys covered by the recovery policy. The user can enroll new factors, issue new keys and reconnect apps after verification.

See the [upgrade guide](../UPGRADING.md#email-verification) for operator recovery when mail is unavailable or SSO-only mode prevents a local sign-in.
