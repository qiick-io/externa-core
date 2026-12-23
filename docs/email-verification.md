# Email verification

New accounts must verify their email before using Externa. Follow the link while signed in. If the link expires, request another from the verification screen or your profile. Changing the email address requires fresh proof for SSO linking.

Existing accounts keep local access after upgrading. Automatic SSO linking requires proof of the current mailbox, even when an administrator originally created the account. An existing SSO link to the current address still works.

Verification revokes earlier browser sessions and unproven passkeys. Passkey enrollment becomes available after verification. A reset after a pending email change clears earlier sign-in factors and verifies the new mailbox. A reset without a pending email change preserves enrolled factors and suspends passwordless sign-in using earlier passkeys until the mailbox is verified. A reset of an unproven password or a first automatic SSO link without a prior ownership-proven reset also removes API and MCP credentials. The first automatic link withdraws any password that did not come from an emailed reset.

See the [upgrade guide](../UPGRADING.md#email-verification) for operator recovery when mail is unavailable or SSO-only mode prevents a local sign-in.
