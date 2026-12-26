### Changed

- **Account erasure.** The API keys and OAuth connections of an erased person are revoked and stay in the database, as the record of what had access. They have no owner, name or IP address, and a new public ID. The keys also stay in the API keys list; the OAuth connections are not shown. Development builds of 1.6.0 deleted both. As with any revoked key, a role cannot be deleted while one of them uses it.
- The activity log shows the new public ID of these keys. Their name, prefix and IP addresses become `erased`.
