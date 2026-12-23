### Security

- **API keys.** A key or connected MCP client whose stored IP allowlist cannot be read is now refused. It was treated as having no allowlist before. In the same way, a stored collection list that cannot be read now limits the key to no collection instead of allowing all of them. Existing keys, their hashes and valid lists are unchanged, and there is no new migration.
