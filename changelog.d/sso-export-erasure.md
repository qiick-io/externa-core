### Fixed

- **Personal data export.** `linked_identities` now has everything Externa stores about a linked SSO identity, such as the email and name received when it was linked. Each entry has its `public_id` instead of the internal database `id`. A new `sso_logouts` section lists the logouts the identity provider sent for the person.
- **Account erasure.** Erasing an account also removes the person's identifiers from the stored SSO logout records and clears the matching cache entries.
