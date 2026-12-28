### Changed

- **Second factors.** Changes to the authenticator app and passkeys of an account that already has a second factor open the identity confirmation, which accepts a passkey or the password plus a code from the app: turning the app off, showing its QR code, setup key or recovery codes, renewing the codes, adding an authenticator app or a passkey, and removing a passkey. A confirmed authenticator app is turned off before a new one is set up. Setting up the first factor still needs only the password, and the recovery codes of a new authenticator app show right after setup.
- **Own password in user administration.** The user form no longer changes the password of your own account. Change it in **Settings → Security**.

### Added

- **`php artisan externa:reset-factors`.** Removes the authenticator app, passkeys and password of an account and signs it out everywhere, for a person who lost every second factor. Verify the person's identity first; the command records your `--reason` and `--operator` in the activity log. The person sets a new password with Forgot password. See [account recovery](docs/runbooks/account-recovery.md).

### Security

- **Email address validation.** The bundled `egulias/email-validator` is updated to 4.0.6, which fixes three high-severity upstream advisories in how email addresses are parsed (PKSA-q5t3-8g8c-p7t9, PKSA-vkg8-98zx-4wms, PKSA-drj8-zmg7-q2hs).
