# Secrets runbook

Every secret this product uses: where it lives, what it protects, how to rotate it and what the rotation breaks (fleet convention F20). One row per variable of `.env.example` whose name ends in `KEY`, `SECRET`, `TOKEN`, `PASSWORD` or `DSN`, and per key file. Production values never go in git.

**Reload** in this table means two steps. A cached configuration ignores `.env`, so a restart alone keeps the old value.

1. Build the configuration cache again: `php artisan config:cache`, or `php artisan config:clear` if you do not cache it.
2. Restart the web processes and the queue workers: `php artisan queue:restart`, and with Horizon `php artisan horizon:terminate`.

With Docker Compose, run `docker compose up -d` with your Compose file. It creates the containers again with the new `.env`, and they build the cache when they start. A plain `docker compose restart` does not read `.env` again.

| Secret        | Lives in                     | Protects                                                  | Rotate with                                                    | Rotation breaks                     | Rotated |
| ------------- | ---------------------------- | --------------------------------------------------------- | -------------------------------------------------------------- | ----------------------------------- | ------- |
| `APP_KEY`     | the server's `.env` (sealed) | sessions, signed URLs, encrypted casts and stored secrets | new key in `APP_KEY`, the old one first in `APP_PREVIOUS_KEYS` | nothing while the old key is listed | on leak |
| `AUDIT_CHAIN_KEY` (optional) | the server's `.env` | the signature of the [activity log hash chain](../activity-log.md#hash-chain); without it a key derived from `APP_KEY` is used | new key in `AUDIT_CHAIN_KEY`, the old one in `AUDIT_CHAIN_PREVIOUS_KEYS` while entries signed with it exist | nothing while the old key is listed | on leak |
| `DB_PASSWORD` | the server's `.env`          | the database                                              | change the database user's password, then `.env`, then reload | connections until the reload       | yearly  |
| `REDIS_PASSWORD` | the server's `.env` | the cache, the queues and Pulse data in Redis | change it in Redis, then in `.env`, then reload | cache and queues until the reload | yearly |
| `REVERB_APP_KEY`, `VITE_REVERB_APP_KEY` | the server's `.env`; the second is also in the built frontend | public, not a secret: it names the app to the WebSocket server | new value in both, build the frontend again, then reload, Reverb too | live updates in open tabs until they are reloaded | with `REVERB_APP_SECRET` |
| `REVERB_APP_SECRET` | the server's `.env` | who may send live events and join private channels | new random value, then reload, Reverb too | live updates until the reload | yearly |
| `MAIL_PASSWORD` | the server's `.env` | the mail account that sends as this installation | new password at the mail provider, then `.env`, then reload | outgoing mail until the reload | yearly |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | the server's `.env` | user files on S3 or a compatible store; also Amazon SES and Bedrock when used | create a second access key, put it in `.env`, reload, check an upload, then delete the old key | nothing if the old key is deleted last; signed file links made with it stop working then | yearly |
| `AWS_SESSION_TOKEN` (only with temporary AWS credentials for Bedrock) | the server's `.env` | Bedrock, together with the two keys above | request new temporary credentials, replace all three values, then reload | Bedrock calls until the reload | expires by itself; replace it before that |
| `AZURE_STORAGE_CONNECTION_STRING` (`FILES_DISK=azure`) | the server's `.env` | user files on Azure; it contains the account key | regenerate the second account key, put its connection string in `.env`, reload, then regenerate the first key | nothing if the old key is regenerated last; signed file links made with it stop working then | yearly |
| The service account file named by `GOOGLE_CLOUD_KEY_FILE` (`FILES_DISK=gcs`) | a file on the server; `.env` has only its path | user files on Google Cloud Storage | create a second key for the service account, replace the file, reload, then delete the old key | nothing if the old key is deleted last; signed file links made with it stop working then | yearly |
| The SSH key file named by `GIT_EXPORT_SSH_KEY_PATH` (git export) | a file on the server; `.env` has only its path | write access to the export repository | add a second deploy key at the git host, replace the file, then remove the old key | nothing if the old key is removed last | yearly |
| `LOCAL_AI_API_KEY`, `OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, `GEMINI_API_KEY`, `AZURE_OPENAI_API_KEY`, `OLLAMA_API_KEY`, `OPENROUTER_API_KEY`, `MISTRAL_API_KEY`, `GROQ_API_KEY`, `DEEPSEEK_API_KEY`, `XAI_API_KEY`, `COHERE_API_KEY`, `JINA_API_KEY`, `VOYAGEAI_API_KEY`, `ELEVENLABS_API_KEY`, `AWS_BEARER_TOKEN_BEDROCK` (only those in use) | the server's `.env` | the account at that AI provider and its costs | new key at the provider, then `.env`, reload, then revoke the old key | nothing if the old key is revoked last | yearly |
| `AI_WEBHOOK_TOKEN`, `AI_WEBHOOK_TOKEN_PREVIOUS` | the server's `.env` and the sender's secret store | who may send collection imports to `/ai/webhooks/collection-import` | `php artisan externa:rotate-ai-webhook-token --show --write-env` (add `--force` in production), reload so the new token, the old one and its expiry apply, then give the new value to the sender | nothing for 24 hours (`--grace`), while the old token still works; after a leak use `--grace=1s` | yearly |
| `MEILISEARCH_API_KEY` | the server's `.env` | the search index of published items | new key in Meilisearch, then `.env`, reload, then delete the old key | nothing if the old key is deleted last | yearly |
| `INITIAL_SUPER_ADMIN_PASSWORD` | `.env` of a local installation only | the account that `CreateSuperAdminSeeder` creates when somebody runs it by hand | remove it from `.env`; the account's own password changes in **Account Settings → Security** | nothing | never set in production |
| The TLS key file named by `VITE_DEV_SERVER_KEY` | a file on a developer's machine; the variable has only its path and is not a secret | HTTPS of the local Vite server | create the local certificate again, then restart Vite | the local Vite server until the restart | never set in production |
| `storage/oauth-private.key` and `storage/oauth-public.key`, or `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` | the server's `storage` folder, or its `.env` | the signature of MCP access tokens | `php artisan passport:keys --force`, or a new pair in both variables, on every server at the same time, then reload | access tokens issued before; clients refresh them or connect again | on leak |
| Outbound webhook signing secret | encrypted project settings and the receiver's secret store | authenticity of outbound events | [update the receiver and save a new signing secret](../webhooks.md#secrets-and-rotation) | the previous Standard Webhooks key expires after 24 hours | on leak |

## After a leak

1. Rotate or revoke the leaked secret (table above), first in the provider, then in `.env`, then reload as described above. Restart the scheduler too if it runs as a process.
2. Invalidate what it signed or encrypted: sessions, issued tokens, signed URLs, webhook signatures.
3. Read the activity log for the secret's use since it leaked.
4. Write the incident down (what leaked, when, how, what was rotated) and fix the cause in a PR.
