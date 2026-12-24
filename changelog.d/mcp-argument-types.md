### Fixed

- **MCP tools.** An argument of another type than the tool's schema is refused with a message that names it. Before, `item_id: [1, 2]` returned item 1 and `collection_id: "1 OR 1=1"` was read as 1. A number sent as text (`"12"`) or for a text argument is still accepted.
