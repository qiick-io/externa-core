# First-run setup

For a fresh Composer installation, run `php artisan externa:install` from the application
directory. Start the app using your local PHP server or web server. The installer prepares
the database and can build the frontend. `--no-owner` is accepted for scripts that explicitly
defer account creation.

On a production or environment-managed host, set the application key, database credentials
and browser-facing `APP_URL` in the deployment. Build the frontend and run
`php artisan migrate --force` through that deployment. For Docker, use the Compose
migration step and run the next command inside the app container.

```bash
php artisan externa:setup-link
```

Open the printed link in a browser. It expires after one hour, and issuing another
link invalidates the previous one. Name the organisation and enter the first owner's email
address and password. Externa creates the account with the super-admin role and signs
the owner in. To issue an API key later, choose its scopes under **Settings → API keys**.

An installation with any existing account keeps its current sign-in flow. See the
[deploy runbook](runbooks/deploy.md) for deployment and upgrade steps.
