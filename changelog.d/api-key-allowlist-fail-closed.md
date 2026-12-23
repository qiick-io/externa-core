### Security

- **API keys.** A key or connected MCP client whose stored IP allowlist cannot be read is now refused. It was treated as having no allowlist before. Existing keys, their hashes and valid allowlists are unchanged, and there is no migration.
