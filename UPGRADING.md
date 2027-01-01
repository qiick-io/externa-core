# Upgrading Externa Core

Operator notes that do not belong in the Keep a Changelog file. Each release that needs an
extra warning gets a short section here; the full upgrade steps stay in `CHANGELOG.md`.

## 1.5.24

From 1.5.23, deploy the patch, run `php artisan externa:upgrade --force`, and restart the queue workers so they load the updated recovery and verification jobs. Use `php artisan queue:restart` for plain workers or `php artisan horizon:terminate` under a process monitor for Horizon. This patch adds no migration.

### Accounts with unverified email addresses

**Forgot password** gives the usual response but sends no reset link while the account's current email is unverified. This includes administrator-created accounts that never verified their address and accounts with a pending email change. To find the affected accounts, run this read-only query on the Externa database and prioritise active accounts:

```sql
SELECT id, email, is_active FROM users
WHERE email_verified_at IS NULL AND deleted_at IS NULL
ORDER BY id;
```

- People who can still sign in can open `/email/verify`, choose **Resend verification email**, and confirm their address from the email before using **Forgot password**.
- If a person cannot sign in to a local account, verify their identity through an independent channel, then set a temporary password in **Users** and share it securely. They can sign in and verify their address. For an SSO-only account, restore access through the identity provider or follow the [account recovery runbook](docs/runbooks/account-recovery.md). A factor reset alone does not make an unverified address eligible for a reset link.
- New administrator-created accounts receive a verification email. When a person changes their address in their profile or an administrator changes it for them, the new mailbox receives a verification link and the previous mailbox receives a notice.

When registration email verification is disabled, sign-up addresses are marked verified without separate mailbox proof and are eligible for password recovery. Enable registration email verification to require proof for new sign-ups. Changing the setting does not reverify existing addresses.

### Browser history

Externa requires history encryption on signed-in pages even if `INERTIA_ENCRYPT_HISTORY=false`. Serve Externa over HTTPS on non-loopback hosts. On an insecure origin, Inertia stores page history in plaintext even though Back and Forward still recheck access on the server. Returning to a private entry reloads the page to check the session, so browser-only state such as scroll position and unsaved form state can be lost.

## 1.5.23

This patch updates `spomky-labs/cbor-php` to 3.4.5 for GHSA-g5f9-xc77-6mhq, used by passkey registration and sign-in, `nette/utils` to 4.1.7 for GHSA-hccp-p4jh-xqp3, `league/commonmark` to 2.12.0 for GHSA-5gh6-chcf-gvwv and `nesbot/carbon` to 3.17.0 for GHSA-5cvh-686p-h46c and GHSA-3hfg-7jjg-93f8. If you changed the published email templates (`resources/views/vendor/mail`), send a test email: the CommonMark parser fixes can change the HTML of unusual Markdown. Otherwise no action is needed: it has no migration and no configuration change. From 1.5.22, deploy it, run `php artisan externa:upgrade --force` as usual and restart the queue workers.

## 1.5.22

This patch adds one nullable column, `legacy_review_key_hash`, to `api_keys`, and adds the `externa:review-legacy-api-keys` and `externa:check-trusted-proxies` commands. It makes no configuration or dependency changes. From 1.5.21, deploy it, run `php artisan externa:upgrade --force` as usual, which runs the migration, and restart the queue workers. Then follow the two steps below.

### API keys after account recovery

Account recovery now ends every browser session of the account and revokes the person's own API keys, in the same transaction, with an `account_recovered` entry in the activity log. This covers a sign-in with a recovery code, a password reset through the emailed link, a password set by an administrator in **Users** or through the assistant, `php artisan externa:reset-factors` and `php artisan externa:relink-sso`. People reissue the personal keys they still need and update the integrations that used them. Keys of other people and keys without an owner do not change.

Externa 1.4 gave keys without an owner to a person, usually their creator or the first administrator, and did not record which keys it changed, so a key of a shared integration can look personal. The migration records the active keys from before 1.5.0 (prefix `ek_`) that have an owner. Pause key changes in **API keys** while the migration runs. Until the review below is complete, recovery keeps those keys while they still use the recorded secret, and logs a warning when it keeps any. A key issued by 1.5, or a recorded key after a rotation or any change of its owner, role, scopes, collections or IP allowlist, is revoked on recovery.

1. After the upgrade, run `php artisan externa:review-legacy-api-keys --dry-run`. Check each listed key UUID, prefix, owner, creator and date against your integration records or a backup from before 1.4.
2. If no listed key belongs to a shared integration, confirm the review: `php artisan externa:review-legacy-api-keys --confirm --operator="name and evidence reference"`. From then on, recovery revokes every key that has a human owner. The decision is recorded in the activity log, also when the activity log is switched off.
3. If a listed key belongs to a shared integration, leave the review pending. Externa 1.6.0 turns confirmed shared keys into service keys with `--shared=<uuid>`; 1.5.x refuses that option. Until then, recovery keeps the listed keys. To make one listed key personal, rotate it in **API keys**.

### Catch-all TRUSTED_PROXIES

In production, Externa now warns when `TRUSTED_PROXIES` trusts every address: `*`, `**`, `0.0.0.0/0`, `::/0`, or any list that covers public addresses. With such a value, any client that reaches the app directly can choose the IP address that rate limits, IP allowlists and the activity log see. The app logs a warning when it starts, at most once an hour, `php artisan externa:check-trusted-proxies` prints it, and **Settings → Authentication & security** shows it to administrators. Nothing is blocked in 1.5.x.

**Externa 1.6.0 will refuse to start with a catch-all `TRUSTED_PROXIES` in production.** Before you upgrade to 1.6.0:

1. Keep the app port private: put the reverse proxy and the app on a private network, or bind the app to loopback, and check that other hosts cannot reach it directly.
2. Set `TRUSTED_PROXIES` to the addresses of your reverse proxy as Externa sees them, or a CIDR dedicated to your proxies, as a comma-separated list. Leave it unset when clients connect to the app directly.
3. Restart the app (with Docker, recreate the app container) and run `php artisan externa:check-trusted-proxies`: it prints nothing when the setting is safe.

## 1.5.19

This patch adds one nullable column to `users` and one table, `factor_confirmations`, updates `egulias/email-validator` to 4.0.6 and makes no configuration changes. From 1.5.18, deploy it, run `php artisan externa:upgrade --force` as usual, which runs the migrations, and restart the queue workers. The scheduler removes expired rows of the new table every hour, in batches (`model:prune`).

**Second factors.** People who have an authenticator app or a passkey confirm again before they change one: with their password and a current code from the app, or with a passkey. This covers turning the app off, showing its QR code, setup key or recovery codes, renewing the codes, adding an authenticator app or a passkey, and removing a passkey. The confirmation page names the change it confirms. One confirmation lasts five minutes and covers that one change, so a person who changes two things confirms twice. To replace an authenticator app, turn it off first and then set up the new one. Setting up the first factor does not change.

**Lost factors.** Someone who lost the phone with the app and has no usable passkey cannot confirm these changes; recovery codes only sign them in. Follow [account recovery](docs/runbooks/account-recovery.md): verify the person's identity, then run `php artisan externa:reset-factors` with a `--reason` and an `--operator`. The command records both in the activity log, replaces the password, signs every browser of the account out, and the person then sets a new password with **Forgot password**.

**Own password.** The user form in the administration no longer shows the password field for your own account, and the server and the assistant refuse it there. Change your own password in **Settings → Security**.

## 1.5.18

This patch makes no schema, configuration or dependency changes. From 1.5.17, deploy it, run `php artisan externa:upgrade --force` as usual and restart the queue workers.

**CSV exports (GHSA-w464-5xjw-gqcv).** The exports of the activity log and of collection items change in three ways:

- A value that starts with `=`, `+`, `-`, `@`, a tab or a line break, also after spaces, gets an apostrophe in front, so a spreadsheet shows it as text. Plain numbers such as `-5` stay as they are.
- Inside a value, an apostrophe also follows a semicolon, tab or line break that comes before one of these signs: `a;=1` becomes `a;'=1`, and a text with the lines `- one` and `- two` gets an apostrophe before each hyphen. Excel splits the file on semicolons in Italian, German and many other languages, and would start a new cell there.
- Every value is in double quotes, and the files follow RFC 4180: a double quote is always written twice and the backslash has no special meaning. A script that reads them must not set an escape character. In PHP, call `fgetcsv($stream, escape: '')`.

The spreadsheet import of the assistant reads files the same way and removes those apostrophes, so an exported file imports with its original values. A CSV file exported before this version can hold a backslash before a double quote: export it again before you import it.

Files exported before the upgrade stay as they are. Do not open an older activity log export in a spreadsheet; export it again. If a program needs the exact values, use the JSON export.

The files stay separated by commas. If your spreadsheet shows a whole row in one cell, import the file and choose the comma as separator (in Excel: **Data → From Text/CSV**).

**Tables in the assistant.** An answer with a table no longer has the buttons that copy or download it. They come from a library that writes CSV and TSV without this protection. The collection export gives the same rows in a safe file.

## 1.5.17

This patch makes no schema, configuration or dependency changes. From 1.5.16, deploy it, run `php artisan externa:upgrade --force` as usual and restart the queue workers.

**Deleting accounts (GHSA-mg2w-956q-69x8).** A person can delete an account, also permanently, only when they hold every permission and grant of that account. Changing an account already worked this way. If a support role deletes accounts that have more access than the role itself, use a super-admin account for that. A bulk action with one account out of reach changes nothing.

**API clients (GHSA-pvc6-rx6c-2qr3).** `PATCH` and `DELETE` on an item outside the filter of the key, or of public access, answer 404 instead of 403, like `GET` does. In a batch, such an entry has the status 404 and the message "Item not found." An item the caller may read but not change still answers 403. The GraphQL mutations `updateItem` and `deleteItem` change in the same way.

**File names (GHSA-qhjc-3x6q-p2x8).** Names with invisible formatting characters are refused, for example U+202E and U+200B. The joiners U+200C and U+200D stay allowed, because emoji and several scripts need them. The extension itself may not contain any invisible character. Names stored earlier do not change in the file manager. To find them, run this read-only check in `php artisan tinker` and change what it prints:

```php
foreach (App\Models\File::withTrashed()->lazyById() as $file) {
    foreach (array_filter([$file->name, $file->download_name]) as $name) {
        if (App\Services\Files\SafeFileNameService::displayName($name) !== $name) {
            echo $file->id, ' ', json_encode($name), PHP_EOL;
        }
    }
}
```

**Web server: uploaded files must never run as code.** Externa refuses uploads such as `.php` and `.html`, and the web server should be the second barrier. The Docker images already do this: their nginx serves `/storage` as static files only, with a `Content-Security-Policy: sandbox` header. If you run your own web server, check that it does the same. A common nginx setup passes every path that ends in `.php` to PHP, also below `/storage`.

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

## 1.5.16

This patch makes no schema or configuration changes. It updates two PHP packages: when you deploy from source, run `composer install --no-dev` first. From 1.5.15, deploy it, run `php artisan externa:upgrade --force` as usual and restart the queue workers.

**Password reset mails are now queued.** Check three things:

- **A queue worker must be running** (Horizon or `php artisan queue:work`), otherwise no reset mail is sent. With `QUEUE_CONNECTION=sync` the mail is still sent during the request, and the response time can again tell whether an address has an account: use `redis` or `database`.
- **`APP_URL` must be the public address of the app.** The link in the mail is built from it, no longer from the address of the request.
- **Delivery errors no longer reach the form.** The job tries three times and then appears among the failed jobs.

The form now gives the same answer for every address: "If an account exists for this email address, we have sent it a password reset link." People who mistype their address no longer see an error.

**Webhooks, Slack and SSO.** Requests to these URLs connect to the address that was checked, so a changed DNS answer can no longer send them to an internal host (DNS rebinding, GHSA-mh7j-m248-pwj5). You do not have to change anything, but note:

- **One address is used per request**, IPv4 first. If a host name has several addresses and the first does not answer, the others are not tried in that request.
- **Token and user info requests to the SSO provider are now checked each time**, not only when its configuration is read. If your provider has an internal address, `OIDC_ALLOW_PRIVATE_HOSTS=true` must be set, as before. Requests to `OIDC_SERVER_ORIGIN` are not checked, because you set that address yourself.

**MCP clients:** `columns` in the answer of `list_items` lists only the fields the role of the key and its owner may read.

## 1.5.15

This patch makes no schema, configuration or dependency changes. If you keep private files on the local disk, block the public path **before** you deploy it: the steps below start with that.

**Until you deploy it, do not permanently delete files, empty the trash, move files to another disk or change who can see them.** When the same content is uploaded more than once, the files share one stored copy. Earlier releases removed that copy as soon as one of the files was permanently deleted or moved between disks, which also happens when a file or its folder becomes private or public. The others then failed to open or download.

The patch prevents new losses and does not bring back bytes that are already gone. Follow these steps in order.

**1. Block the public path, before deploying.** If you have, or ever had, private files on the local disk, block `/storage/assets` at the web server. Keep it blocked until step 5. Direct links of public files do not work during that time.

**2. Deploy.** From 1.5.14, deploy the patch and run `php artisan externa:upgrade --force` as usual. Restart web and queue workers after deploying, because the "Empty trash" job runs in a queue worker.

**3. Find and restore missing bytes.** Run this read-only check in `php artisan tinker`. It covers files, the trash and earlier versions. On a remote disk it makes one request per row:

```php
foreach ([App\Models\File::withTrashed(), App\Models\FileVersion::whereNotNull('file_id')] as $rows) {
    $rows->whereNotNull('storage_path')->lazyById()
        ->reject(fn ($row) => Storage::disk($row->disk)->exists($row->storage_path))
        ->each(fn ($row) => print(class_basename($row)." {$row->id} file ".($row->file_id ?? $row->id)." {$row->disk}:{$row->storage_path}\n"));
}
```

Each line ends with the disk and the storage path. Restore the bytes from a storage backup under that storage path. **Restore a private file that is listed on `assets` to the private disk instead** (`storage/app/private/assets/<storage path>`), so that nobody can read it during the recovery; the next step finds it there. If you have no backup, open the file and replace it with the original. An earlier version without a backup stays lost.

**4. Take private files off the public disk.** Earlier releases could keep a private file on the public `assets` disk, where anyone with its direct `/storage/assets` link can read it. This happened when

- a public file with the same content already existed,
- a file was copied from a public folder into a private one,
- a folder became private during a chunked upload,
- a private file had earlier versions from when it was public, or was in the trash when its folder became private, or
- the copy to the private disk or the removal of the public one failed.

Copying such a file left the copy on the public disk as well. Cached images of a private file could stay there too, and the parts of a chunked upload were stored there until it ended.

Only installs that serve the local `assets` disk are affected. Files on S3, GCS or Azure stay on their disk whatever their visibility is: their access depends on how you configured the bucket.

Run the command while nobody uploads files:

```bash
php artisan files:migrate-private-disk
```

The command moves private files and their earlier versions, also in the trash. It removes cached images, unfinished uploads and stored bytes that no file or version uses any more from the public disk; images are made again when needed, and unfinished uploads can still be completed. It never makes a file public.

- **It succeeds** when nothing it knows to be private or obsolete is left on the public disk, and no unknown object either.
- **It ends with an error** when something could not be moved or removed, and may still be public. The log names the file or version, the disk and the path. Fix the cause, usually permissions or disk space, and run it again until it succeeds.
- **It warns about missing bytes** only for private files and versions that are still recorded on the public disk. The check in step 3 covers all of them.
- **It also ends with an error when it finds unknown objects** on the public disk, for example after a process was killed during an upload. Their paths are in the log. It does not delete them, because they may belong to something else.

**5. Review the unknown objects, then open the public path again.** Look at every path the command logged as unknown. Remove each object that may hold private content, or move it out of `storage/app/public/assets`. If some have to stay public, run the command once more to confirm that you checked them:

```bash
php artisan files:migrate-private-disk --unknown-reviewed
```

Open `/storage/assets` again only after this review and a run that succeeds. Success with `--unknown-reviewed` relies on your review: the command cannot tell what those objects contain.

If a link may have been shared, treat the content as disclosed.

**What changes for users.** A copy of a private file or folder is now private, also in a public folder. If the bytes cannot be copied for a change of visibility or place, nothing changes and the request ends with an error. The old public bytes are removed right after the change. If that fails, they stay readable by direct link: the log says so, and the command above removes them. A file whose bytes are missing can no longer be copied.

**Public copies.** If a public file has the same content as a file you make private, the public file keeps its copy and its link still works. The same applies while such a file is in the trash. To take the content offline, make every copy private or delete it permanently.

**Collection grants now cover the collection itself.** Once a role has grants on some collections, its members need the matching grant on a collection as well as the global permission:

- **Read** to open its fields.
- **Update** to change settings, fields, layout and existing singleton content, or to restore the collection.
- **Create** to save singleton content for the first time.
- **Delete** to delete it.

Before, the global permissions were enough for every collection. Super-admins and roles without any collection grant are unchanged. Do not remove the last collection grant of a role to work around this: such a role reaches every collection its global permissions allow.

**Collection packs and assistant imports.** Adding fields to an existing collection now needs the global edit permission plus Read and Update on that collection. Updating items of an existing collection with `upsert_key` needs Create and the global show permission as well. An import that creates its collection needs only the global create permission, with or without `upsert_key`. Both apply also to roles without collection grants, which need only the global permissions. Importing rows into existing fields needs only the global create permission plus Read and Create. An upsert matches only items and key fields the person can read and change; any other row is added as a new item.

**API keys.** Three checks apply to a schema change over MCP:

- The key's scope: `collections:write`, which includes reading, and its collection list if it has one.
- The grants of the key's role: once the role has any collection grant, it needs Read and Update on the collection. The scope does not replace the Read grant. A key can therefore add fields to a collection it just created only after you grant that collection in **Settings → Roles**. A role without any collection grant works as before.
- The grants of the key's owner, by the same rule.

The answer to a write now contains only what the caller may read. A key or person that may create or change an item but not read it, because of a missing Read grant or an item filter, gets an empty `data`. The assistant also needs the global show permission of the person to return values. The write itself still succeeds.

**Item filters of API keys.** An item must now pass the item filter of the key's role and that of the key's owner. Before, the owner's filter replaced the key's. Integrations can therefore see fewer items after the upgrade. If a key's filter was meant to keep items away from an integration, treat those items as disclosed to it, and check the activity log for changes to them.

**Several roles.** Field and item rules are now combined per action. A role that may only update a collection no longer widens what another role lets the person read, and the other way round. Check people with several roles if they relied on that.

**Field rules now apply on the server to the pages and answers listed here.** Roles whose field rules hide a field could still find its value in the page source of an item, a singleton or a revision, and in item drafts in the activity log. Sorting, the calendar, similarity search, import matching and field conversion could reveal it indirectly. If such a field held secrets, treat them as disclosed to the members of those roles. For these roles, similarity search now compares text only, and the calendar needs a readable date field. Converting a field type is refused for roles with an item filter or without Read and Update on that field, because it reads and rewrites the value of every item.

**Chat and ZIP downloads.** People without a name appear in chat as `#` and their number, unless the viewer may list users. Names in ZIP downloads are adapted so that every system can extract them, and a second file of the same name gets a number, such as `report (2).txt`.

Review the activity log for collections or fields that members of such roles changed, created or deleted without a grant.

## 1.5.14

Deploy the patch and run `php artisan externa:upgrade --force` to add credential ownership tracking before resuming web traffic. Restart web and queue workers after deploying.

An account email change clears verification and unlinks SSO identities tied to the previous address. Verifying or resetting a changed, unproven address revokes passkeys, authenticator secrets, and recovery codes that predate proof, including unconfirmed authenticator enrollment. Accounts without a pending email change keep their factors when resetting a password.

After proving the mailbox, sign in with another factor and open **Account Settings → Security → Link SSO**. For SSO-only accounts, a deployment administrator relinks the verified address from the configured provider using `php artisan externa:relink-sso`. See [OIDC administration](docs/oidc.md#relinking-an-account-after-its-email-changes).

## 1.5.13

From 1.5.12, deploy the patch and run `php artisan externa:upgrade --force` to add the SSO linking eligibility column before resuming web traffic. Rebuild any configuration cache and restart the web and queue workers as part of the rollout.

Existing SSO links and password sign-in continue to work. Accounts created by administrators after the upgrade can be linked automatically while their original email address stays the same. Self-registered accounts and older accounts without recorded administrator provenance must use password sign-in or ask an administrator for help.

Review existing SSO links where public registration was enabled. For links that cannot be confirmed, verify ownership and rotate local credentials, including associated sessions and tokens, before restoring access.

Use an instance administrator to restore accounts whose permissions exceed those of the delegated administrator. If a bulk selection includes such an account, ask an instance administrator to restore it or select only accounts within your access. Delegated administrators now receive HTTP 403 when they edit an account whose access exceeds their own, including access the account would regain if an archived group were restored.

## 1.5.12

From 1.5.11, deploy the new code and run `php artisan externa:upgrade --force` as usual. Rebuild any configuration cache and restart the web and queue workers as part of the rollout. This patch makes no schema or dependency changes.

- **Recent confirmation.** Externa asks for a password or an enrolled passkey before sensitive actions. Confirmation lasts five minutes. After confirming, return to the original page and retry a pending change. SSO sign-in by itself does not satisfy this prompt. Before deploying, ensure each administrator has a supported confirmation method or another instance administrator can perform the operation.
- **Delegated administration.** Use an instance administrator to change authentication settings, role and permission definitions, or group membership. The same role is required to permanently delete collections or to create or edit users through AI tools. Delegated user editors may still assign roles and groups within their effective access. Review role assignments and existing API key ownership before the change. Delegated key managers may issue keys for themselves within their own access and may rotate keys they own.
- **Sessions and data visibility.** Deactivated accounts lose browser access. Password changes end other database-backed sessions and invalidate previously tracked sessions. The relation picker, item list labels and AI approval inbox apply the viewer's access rules.

## 1.5.11

1.5.11 is the required step before 1.6.0. Externa 1.6.0 hashes passwords with Argon2id, and a
release before 1.5.11 cannot read those hashes: Laravel's default makes the bcrypt hasher throw
on them, so those users could not sign in.

- **What changes.** 1.5.11 registers its own bcrypt-driver hasher. It writes bcrypt as before,
  reads bcrypt and Argon2id hashes (an Argon2id hash is checked against the NFKC form of the
  password first, then the raw bytes, as 1.6.0 does), and refuses every other hash format.
  `config/hashing.php` turns off rehashing at sign-in, so no sign-in rewrites a hash and an
  Argon2id hash written by 1.6.0 stays Argon2id. `BCRYPT_ROUNDS` and `BCRYPT_LIMIT` still apply
  to new hashes. A failed sign-in is held for at least `AUTH_TIMEBOX_DURATION` microseconds (default 500000) because a password that NFKC changes can cost two Argon2id checks. This is a floor that depends on the host, not a guarantee: a host where two checks take longer than the floor still answers more slowly, so raise it above twice the time of one check on your hardware. No schema change. Do not set `HASH_DRIVER`; this release ignores it.
  Releases before 1.5.11 reject Argon2id hashes because of Laravel's own default
  (`bcrypt.verify` on, so the bcrypt hasher throws on them); an install that overrides
  `HASH_DRIVER` or `HASH_VERIFY` may behave differently, but must not be relied on.
- **Required path.** 1.5.x, then 1.5.11, then 1.6.0. A release older than 1.5.11 must never run
  next to 1.6.0, and a rollback from 1.6.0 goes to 1.5.11 and no further.
- **Cut over every process before 1.6.0.** After deploying 1.5.11, rebuild the configuration
  cache (`php artisan config:cache`, or your pipeline's `optimize` step) and check it with
  `php artisan config:show hashing`: `driver` is `bcrypt` and `rehash_on_login` is `false`. Restart every web and queue process: PHP-FPM or the web
  container, `php artisan octane:reload` under Octane, `php artisan horizon:terminate` under
  Horizon and `php artisan queue:restart` for plain workers. Then upgrade to 1.6.0 only after
  every older process has stopped.
- **Password writes during an overlap.** While 1.5.11 and 1.6.0 serve traffic side by side,
  pause every password write (registration, first-run setup, Forgot password resets, password
  changes, administrator user create and edit). A password written then is bcrypt or Argon2id
  depending on which process served it. Alternatively stop every process of one release before
  any process of the other serves traffic.
- **Passwords of 72 bytes or more.** bcrypt keeps only the first 72 bytes. 1.6.0 refuses an old
  bcrypt hash of such a password, and those users reset it with Forgot password. Check that
  `/forgot-password` is reachable and that the application can send mail before you upgrade.

## 1.5.1

Do not run `migrate:rollback` through the `owner_id` API-key migration: it refuses and would
erase every recorded API key owner. Restore a pre-upgrade backup instead.
