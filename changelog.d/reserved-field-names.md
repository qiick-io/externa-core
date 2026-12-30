### Fixed

- **Field names.** The field builder, the assistant and the MCP tools refuse a field named like a column of the item: `id`, `collection_id`, `data`, `created_at`, `updated_at`, `deleted_at`, `user_created`, `user_updated` and `board_sort`. Such a field could not be filtered or sorted, because the item's own column won. Existing fields keep their name and stay editable.
