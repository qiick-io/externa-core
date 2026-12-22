# Privacy

The personal data this product stores, why, for how long, who else receives it, and how a person's data is exported and erased (fleet convention F29). A PR that adds a column or an outbound call with personal data updates this page.

For the cookies, browser-storage keys and third-party origins the browser contacts, see [browser-storage-and-third-parties.md](privacy/browser-storage-and-third-parties.md).

## Personal data

| Table.column                                   | What                | Why                    | Kept until                  |
| ---------------------------------------------- | ------------------- | ---------------------- | --------------------------- |
| `users` | Name, email, username, phone, preferences, last sign-in, and verification state | Account access, preferences, and security | Until account erasure |
| `user_identities`, `passkeys`, and two-factor fields on `users` | Linked identity, public-key credentials, and authenticator enrollment | Account authentication | Until the credential is removed or the account is erased |
| `sessions`, `api_keys`, and OAuth credentials | Browser and credential metadata, last activity, and IP addresses | Session and API access | Until expiry and pruning, revocation where applicable, or account erasure |
| `chat_messages`, `chat_attachments`, and chat participation | Contributions, uploads, and participation | Team and item discussion | Until removed or the account is erased |
| `agent_conversations`, `agent_conversation_messages`, and `ai_chat_attachments` | Assistant history and uploads | Assistant features | Until removed or the account is erased |
| `notifications` | Notices and read state | In-app notifications | Until pruning or account erasure |
| `activity_log` | Security events, account changes, IP addresses, and browser details | Audit trail | Until log pruning. Account erasure removes identifying attributes while retaining events. |
| `erasure_requests` | Encrypted subject snapshot, case status, and step counts | Retry and audit of erasure | The snapshot is removed when erasure completes. The case ID and counts remain. |

## Processors and outbound destinations

| Destination                   | Receives                        | Configured by |
| ----------------------------- | ------------------------------- | ------------- |
| Mail provider (`MAIL_MAILER`) | recipient address, mail content | the operator  |

## Export and erasure

- **Export.** Open **Settings → Profile → Download personal data** and confirm your identity. Externa streams a JSON file with your profile, credential metadata, browser sessions, activity metadata, notifications, and chat and assistant history. Attachment records include the contents of available uploads in Base64. The export excludes session IDs, tokens, passwords, authenticator secrets, and recovery codes.
- **Erasure.** Use **Settings → Profile → Delete account**, or ask an administrator to permanently delete the account from user trash. Externa removes the account's credentials, sessions, and contributions. Shared chats retain other participants' contributions. Activity history retains event records with identifying account data removed.
- **Interrupted erasure.** The operator can resume a case using `php artisan externa:resume-erasure <case>`. A failed case with an unreadable snapshot requires operator intervention. Completed case records contain the case ID and step counts.

## Telemetry

None. Nothing is sent off the server unless the operator turns a feature on and configures its destination; each such feature is listed under processors above.
