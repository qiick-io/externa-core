### Fixed

- **GraphQL errors.** An unknown collection, item or field is answered with its reason ("Collection not found.", "Not Found", "Unknown field …") instead of "Internal server error", which was not written to the log either.
