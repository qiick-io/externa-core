# Privacy

The personal data this product stores, why, for how long, who else receives it, and how a person's data is exported and erased (fleet convention F29). A PR that adds a column or an outbound call with personal data updates this page.

For the cookies, browser-storage keys and third-party origins the browser contacts, see [browser-storage-and-third-parties.md](privacy/browser-storage-and-third-parties.md).

## Personal data

| Table.column                                   | What                | Why                    | Kept until                  |
| ---------------------------------------------- | ------------------- | ---------------------- | --------------------------- |
| `users` | Name, email, username and since when the account has them, phone, preferences, last sign-in, and verification state | Account access, preferences, and security | Until account erasure |
| `user_identities`, `passkeys`, and two-factor fields on `users` | Linked identity, public-key credentials, and authenticator enrollment | Account authentication | Until the credential is removed or the account is erased |
| `oidc_logout_revocations` | Provider, account and session identifiers of a logout sent by the identity provider | End SSO sessions and refuse replayed logout messages | Until the entry expires (hourly pruning while SSO is on) or account erasure, which keeps only a one-way replay key until then |
| `sessions`, `api_keys`, and OAuth credentials | Browser and credential metadata, last activity, and IP addresses | Session and API access | Until expiry and pruning, revocation where applicable, or account erasure |
| `chat_messages`, `chat_attachments`, and chat participation | Contributions, uploads, and participation | Team and item discussion | Until removed or the account is erased |
| `agent_conversations`, `agent_conversation_messages`, and `ai_chat_attachments` | Assistant history and uploads | Assistant features | Until removed or the account is erased |
| `notifications` | Notices and read state | In-app notifications | Until pruning or account erasure |
| `activity_log` | Security events, account changes, IP addresses, and browser details | Audit trail | [Activity log retention](activity-log.md#retention): 365 days by default, 730 for the security logs, and the newest 10,000 entries of each log. Failed sign-ins keep a keyed hash of the typed email or username, also after account erasure. Entries from 1.5 keep the typed value itself: erasure removes it only from entries written while the account is known to have had it, so entries from before the upgrade to 1.6 keep it until the purge. Account erasure replaces the other personal values and keeps the event with the internal account ID. |
| `erasure_requests` | Encrypted subject snapshot, case status, and step counts | Retry and audit of erasure | The snapshot is removed when erasure completes, or after the last legal hold on the person's activity ends. The case ID and counts remain. |

## Processors and outbound destinations

| Destination                   | Receives                        | Configured by |
| ----------------------------- | ------------------------------- | ------------- |
| Mail provider (`MAIL_MAILER`) | recipient address, mail content | the operator  |

## Export and erasure

- **Export.** Open **Settings → Profile → Download personal data** and confirm your identity. Externa streams a JSON file with your profile, roles and groups, credential metadata, linked SSO identities and their logout records, browser sessions, activity metadata, the times of failed sign-ins after the account got its current email or username (for accounts from before 1.6, after the upgrade; none while the database user [may not create triggers](../UPGRADING.md#activity-log-retention-and-audit-schema)), notifications, and chat and assistant history. Attachment records include the contents of available uploads in Base64. The export excludes session IDs, tokens, passwords, authenticator secrets, and recovery codes.
- **Erasure.** Use **Settings → Profile → Delete account**, or ask an administrator to permanently delete the account from user trash. Externa removes the account's credentials, sessions, and contributions. Shared chats retain other participants' contributions. Mentions of the account in those messages and in the activity log become "Deleted user"; a name or email address that somebody typed as plain text stays. Activity history retains event records with personal values replaced by `erased` and the internal account ID kept as audit evidence. Entries under a [legal hold](activity-log.md#legal-holds) are erased when the hold ends.
- **Interrupted erasure.** The operator can resume a case using `php artisan externa:resume-erasure <case>`. A failed case with an unreadable snapshot requires operator intervention. Completed case records contain the case ID and step counts.

## Telemetry

None. Nothing is sent off the server unless the operator turns a feature on and configures its destination; each such feature is listed under processors above.
