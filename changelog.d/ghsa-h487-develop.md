### Security

- **Managing the authenticator app.** Turning off a confirmed authenticator app and showing its QR code, setup key or recovery codes now opens the identity confirmation, which accepts a passkey or the password plus a code from the app. Setting up a first authenticator app still needs only the password, and its new recovery codes show right after setup (GHSA-h487-5gvg-jwx5).
- **Own password in user administration.** User administration no longer changes the password of the signed-in administrator. Change your own password in **Settings → Security**, which asks for the current password (GHSA-h487-5gvg-jwx5).
