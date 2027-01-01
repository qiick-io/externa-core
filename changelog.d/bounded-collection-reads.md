### Changed

- **Collection schemas.** New creation is limited to 1,000 collections per installation and 500 field definitions per collection. Collection catalogs and field schemas continue to return all permitted entries, including existing entries above the limits. See [Upgrading](UPGRADING.md).
- **Assistant history.** Conversation history loads in pages. The chat item picker can continue within a collection. See [Upgrading](UPGRADING.md) for client pagination details.

### Fixed

- **Large collections.** Field conversion, field repair, permission changes and exports process records in batches. File ZIPs and direct chat JSON exports stream content to disk.
