# Secrets runbook

Every secret this product uses: where it lives, what it protects, how to rotate it and what the rotation breaks (fleet convention F20). One row per variable of `.env.example` whose name ends in `KEY`, `SECRET`, `TOKEN`, `PASSWORD` or `DSN`, and per key file. Production values never go in git.

| Secret        | Lives in                     | Protects                                                  | Rotate with                                                    | Rotation breaks                     | Rotated |
| ------------- | ---------------------------- | --------------------------------------------------------- | -------------------------------------------------------------- | ----------------------------------- | ------- |
| `APP_KEY`     | the server's `.env` (sealed) | sessions, signed URLs, encrypted casts and stored secrets | new key in `APP_KEY`, the old one first in `APP_PREVIOUS_KEYS` | nothing while the old key is listed | on leak |
| `AUDIT_CHAIN_KEY` (optional) | the server's `.env` | the signature of the [activity log hash chain](../activity-log.md#hash-chain); without it a key derived from `APP_KEY` is used | new key in `AUDIT_CHAIN_KEY`, the old one in `AUDIT_CHAIN_PREVIOUS_KEYS` while entries signed with it exist | nothing while the old key is listed | on leak |
| `DB_PASSWORD` | the server's `.env`          | the database                                              | change the database user's password, then `.env`, then restart | connections until the restart       | yearly  |
| `REDIS_PASSWORD` | the server's `.env` | the cache, the queues and Pulse data in Redis | change it in Redis, then in `.env`, then restart the app, the workers and Horizon | cache and queues until the restart | yearly |
| `REVERB_APP_KEY`, `VITE_REVERB_APP_KEY` | the server's `.env`; the second is also in the built frontend | public, not a secret: it names the app to the WebSocket server | new value in both, build the frontend again, then restart the app, the workers and Reverb | live updates in open tabs until they are reloaded | with `REVERB_APP_SECRET` |
| `REVERB_APP_SECRET` | the server's `.env` | who may send live events and join private channels | new random value, then restart the app, the workers and Reverb | live updates until the restart | yearly |
| `MAIL_PASSWORD` | the server's `.env` | the mail account that sends as this installation | new password at the mail provider, then `.env`, then restart the app and the workers | outgoing mail until the restart | yearly |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | the server's `.env` | user files on S3 or a compatible store; also Amazon SES and Bedrock when used | create a second access key, put it in `.env`, restart, check an upload, then delete the old key | nothing if the old key is deleted last; signed file links made with it stop working then | yearly |
| `LOCAL_AI_API_KEY`, and the key of each hosted AI provider in use (`OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, …) | the server's `.env` | the AI provider account and its costs | new key at the provider, then `.env`, restart the app and the workers, then revoke the old key | nothing if the old key is revoked last | yearly |
| `AI_WEBHOOK_TOKEN` | the server's `.env` and the sender's secret store | who may send collection imports to `/ai/webhooks/collection-import` | `php artisan ai:rotate-webhook-token --show --write-env` (add `--force` in production), give the new value to the sender, then restart | nothing for 24 hours (`--grace`), while the old token still works; after a leak use `--grace=1s` | yearly |
| `MEILISEARCH_API_KEY` | the server's `.env` | the search index of published items | new key in Meilisearch, then `.env`, restart the app and the workers, then delete the old key | nothing if the old key is deleted last | yearly |
| `INITIAL_SUPER_ADMIN_PASSWORD` | `.env` of a local installation only | the account that `CreateSuperAdminSeeder` creates when somebody runs it by hand | remove it from `.env`; the account's own password changes in **Account Settings → Security** | nothing | never set in production |
| `storage/oauth-private.key` and `storage/oauth-public.key`, or `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` | the server's `storage` folder, or its `.env` | the signature of MCP access tokens | `php artisan passport:keys --force`, or a new pair in both variables, on every server at the same time, then restart | access tokens issued before; clients refresh them or connect again | on leak |
| Outbound webhook signing secret | encrypted project settings and the receiver's secret store | authenticity of outbound events | [update the receiver and save a new signing secret](../webhooks.md#secrets-and-rotation) | the previous Standard Webhooks key expires after 24 hours | on leak |

## After a leak

1. Rotate or revoke the leaked secret (table above), first in the provider, then in `.env`, then restart the app, the queue workers and the scheduler.
2. Invalidate what it signed or encrypted: sessions, issued tokens, signed URLs, webhook signatures.
3. Read the activity log for the secret's use since it leaked.
4. Write the incident down (what leaked, when, how, what was rotated) and fix the cause in a PR.
