# Single sign-on

## Providers on private networks

Externa connects to public HTTPS identity providers by default. To use a provider on a trusted private network, set `EXTERNA_OIDC_ALLOW_PRIVATE_HOSTS=true` on every Externa process, rebuild cached configuration, and restart the web and queue workers. Configure the provider in **Settings → Authentication & security**. The browser still needs to reach the provider to sign in.

The opt-in permits private, loopback and link-local addresses other than blocked cloud metadata destinations. It also permits plain HTTP for every provider, including public hosts. Plain HTTP can expose credentials and provider responses in transit. Prefer HTTPS, limit outbound access to the intended provider, and use only a provider you control or trust.

Instance super-admins see the warning on the dashboard’s Instance health card and Health tab while the option is on. To restore the public HTTPS default, unset the variable or set it to `false`, then rebuild the configuration cache and restart the workers.

## Redirect URIs to register

Register these addresses at the identity provider:

- **Sign-in:** `{APP_URL}/auth/oidc/callback`
- **After logout:** `{APP_URL}/auth/oidc/logged-out`. Most providers show an error after logout until it is registered. The page checks that the logout started in this browser, then opens the login page.
- **Back-channel logout (optional):** `{APP_URL}/auth/oidc/backchannel-logout`

## Relinking an account after its email changes

An email change can remove the account's SSO identity. Verify the current mailbox separately before recovering a password or relinking the account. If the user can sign in with another factor, open **Account Settings → Security → Link SSO**, confirm locally, then sign in at the configured provider using the same address.

For an SSO-only account, a deployment administrator can relink it after the user proves the mailbox. Verify the provider account's email in the provider's administration console and obtain its exact OIDC subject for Externa. Run the command from the deployment and enter the local email and provider subject when prompted:

```bash
php artisan externa:relink-sso
```

The command uses the configured provider and refuses an inactive account, an unproven email change, an already linked account for that provider, or a subject already linked to another account. The user can then sign in through SSO.

An operator relink ends previous browser sessions, disconnects OAuth apps, and revokes personal API keys covered by [the account recovery policy](../UPGRADING.md#api-keys-after-account-recovery).
