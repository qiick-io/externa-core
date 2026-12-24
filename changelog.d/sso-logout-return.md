### Fixed

- **SSO logout.** After a logout at the identity provider, the browser returns to `/auth/oidc/logged-out`. Externa checks there that the logout started in the same browser (`state`, OpenID Connect RP-Initiated Logout 1.0), then opens the login page.

### Upgrade notes

- Register `{APP_URL}/auth/oidc/logged-out` as a post-logout redirect URI at the identity provider. Externa 1.5 did not log out at the provider, so 1.5 installs have nothing to replace. If you ran a development build and registered `{APP_URL}/login`, add the new address before you upgrade.
