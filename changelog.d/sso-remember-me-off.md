### Security

- **SSO sessions end on time.** An SSO login no longer sets the remember-me cookie. A session restored from that cookie had no link to the identity provider, so a back-channel logout could not end it. Password logins keep their "Remember me" option.

### Upgrade notes

- People who use SSO sign in again through the identity provider when their session expires (`SESSION_LIFETIME`, 120 minutes without activity by default). Most providers still have a session and ask for nothing.
- Remember-me cookies from SSO logins before the upgrade keep working until the person logs out. To end them at once, clear the `remember_token` column of the `users` table. This also ends the "Remember me" of password logins.
