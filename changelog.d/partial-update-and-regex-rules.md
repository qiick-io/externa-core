### Fixed

- **Partial item updates.** `PATCH` on an item, batch updates and the GraphQL `updateItem` mutation no longer ask for a required field that the item already has. A required field that is empty is still reported.
- **Regex validation rules.** A pattern typed without delimiters, such as `^[a-z]+$`, now works. A pattern that is not valid is refused when the field is saved. Before, every save of an item with that field failed with a server error.
