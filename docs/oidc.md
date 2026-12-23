# OIDC administration

## Relinking an account after its email changes

An email change can remove the account's SSO identity. The user proves the current mailbox using password recovery or email verification. If the user can sign in with another factor, open **Account Settings → Security → Link SSO**, confirm locally, then sign in at the configured provider using the same address.

For an SSO-only account, a deployment administrator can relink it after the user proves the mailbox. Verify the provider account's email in the provider's administration console and obtain its exact OIDC subject for Externa. Run the command from the deployment and enter the local email and provider subject when prompted:

```bash
php artisan externa:relink-sso
```

The command uses the configured provider and refuses an inactive account, an unproven email change, an already linked account for that provider, or a subject already linked to another account. The user can then sign in through SSO.
