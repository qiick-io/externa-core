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
the owner in. To issue an API key later, choose its resource scopes under **Settings → API keys**.
The drawer and saved key list show the access the selected role and current owner grant.

The REST API and MCP tools use the same `collections:read`, `collections:write`, `files:read`
and `files:write` scopes. A newly issued key with any resource scope can connect to an enabled
MCP server when its owner holds **Can use AI**. Each tool checks the scope for its operation,
along with the role, owner and resource limits. Existing keys keep their public-API-only,
MCP read-only, or MCP write access as described in the [upgrade notes](../UPGRADING.md).
A key carrying only historical channel values needs to be reissued with the intended resource
scopes. OAuth clients can reauthorize with resource scopes through the same consent screen.
The OAuth protocol scope `mcp:use` is unchanged.

SQLite suits small installs on a single server. While another process keeps the database busy, the
daily purge of the activity log can exceed its time limit by up to about 140 seconds. See
[Activity log](activity-log.md#sqlite).

An installation with any existing account keeps its current sign-in flow. See the
[deploy runbook](runbooks/deploy.md) for deployment and upgrade steps.

## Web server

Uploaded files must never run as code. Externa refuses uploads such as `.php` and `.html`, and the web server should be the second barrier. The Docker images already do this: their nginx serves `/storage` as static files only, with a `Content-Security-Policy: sandbox` header. If you run your own web server, check that it does the same. A common nginx setup passes every path that ends in `.php` to PHP, also below `/storage`.

For nginx, add this block. The `^~` keeps the `\.php$` location from matching:

```nginx
location ^~ /storage/ {
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'" always;
    try_files $uri =404;
}
```

For Apache 2.4, add this to the virtual host (it needs `mod_headers`):

```apache
<Location "/storage/">
    Header always set X-Content-Type-Options "nosniff"
    Header always set Content-Security-Policy "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'"
</Location>
<LocationMatch "(?i)^/storage/.*\.(php[0-9]?|phtml|phar|pht)(/|$)">
    Require all denied
</LocationMatch>
```
