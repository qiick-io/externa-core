### Security

- **SSO sessions end on time.** An SSO login no longer sets the remember-me cookie. A session restored from that cookie had no link to the identity provider, so a back-channel logout could not end it. Password logins keep their "Remember me" option.

### Upgrade notes

- **Existing remember-me cookies of SSO accounts end.** Externa 1.5 set them for 400 days. `php artisan migrate` (or `externa:upgrade`) clears the `remember_token` of every account linked to SSO, once. Nothing else about the account changes. If such an account also signs in with a password, its "Remember me" ends too and can be chosen again at the next password login. Accounts without SSO are not affected.
- People who use SSO sign in again through the identity provider when their session expires (`SESSION_LIFETIME`, 120 minutes without activity by default). Most providers still have a session and ask for nothing.
- Sessions that are open during the upgrade continue until they expire or the person logs out. A back-channel logout cannot end a session that started on 1.5.
