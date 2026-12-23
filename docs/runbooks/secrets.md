# Secrets runbook

Every secret this product uses: where it lives, what it protects, how to rotate it and what the rotation breaks (fleet convention F20). One row per variable of `.env.example` whose name ends in `KEY`, `SECRET`, `TOKEN`, `PASSWORD` or `DSN`, and per key file. Production values never go in git.

| Secret        | Lives in                     | Protects                                                  | Rotate with                                                    | Rotation breaks                     | Rotated |
| ------------- | ---------------------------- | --------------------------------------------------------- | -------------------------------------------------------------- | ----------------------------------- | ------- |
| `APP_KEY`     | the server's `.env` (sealed) | sessions, signed URLs, encrypted casts and stored secrets | new key in `APP_KEY`, the old one first in `APP_PREVIOUS_KEYS` | nothing while the old key is listed | on leak |
| `AUDIT_CHAIN_KEY` (optional) | the server's `.env` | the signature of the [activity log hash chain](../activity-log.md#hash-chain); without it a key derived from `APP_KEY` is used | new key in `AUDIT_CHAIN_KEY`, the old one in `AUDIT_CHAIN_PREVIOUS_KEYS` while entries signed with it exist | nothing while the old key is listed | on leak |
| `DB_PASSWORD` | the server's `.env`          | the database                                              | change the database user's password, then `.env`, then restart | connections until the restart       | yearly  |
| Outbound webhook signing secret | encrypted project settings and the receiver's secret store | authenticity of outbound events | [update the receiver and save a new signing secret](../webhooks.md#secrets-and-rotation) | the previous Standard Webhooks key expires after 24 hours | on leak |

## After a leak

1. Rotate or revoke the leaked secret (table above), first in the provider, then in `.env`, then restart the app, the queue workers and the scheduler.
2. Invalidate what it signed or encrypted: sessions, issued tokens, signed URLs, webhook signatures.
3. Read the activity log for the secret's use since it leaked.
4. Write the incident down (what leaked, when, how, what was rotated) and fix the cause in a PR.
