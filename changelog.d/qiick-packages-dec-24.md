### Security

- **SSO account linking.** `qiick/laravel-oidc` 1.0.0-rc.6 fixes [GHSA-mx9r-g2h5-v4qc](https://github.com/qiick-io/laravel-oidc/security/advisories/GHSA-mx9r-g2h5-v4qc): it links an SSO login to an existing account only when that account has a verified email. Externa already refused such a login, so nothing changes at sign-in.

### Changed

- **Back-channel logout.** Externa reads `logout_token` from the request body only, and answers 400 instead of 500 when it cannot store the logout.

### Upgrade notes

- **MySQL and MariaDB copy the activity log table once.** The migration widens `activity_log.description` to `MEDIUMTEXT` and blocks new entries until the copy ends. Run the upgrade in a quiet period when the table is large.
