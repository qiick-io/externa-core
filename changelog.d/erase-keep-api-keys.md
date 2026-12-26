### Changed

- **Account erasure.** The API keys and OAuth connections of an erased person stay in the list as revoked, without owner, name or IP address. They are the record of what had access. Development builds of 1.6.0 deleted them. As with any revoked key, a role cannot be deleted while such a key uses it.
