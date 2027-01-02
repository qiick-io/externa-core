### Changed

- **File tags.** The tag catalog answers the first 50 tags. Tag pickers and the tag filter search the server when more exist, and selected filter tags stay listed.
- **Assistant file moves.** `move_many` moves up to 100 files per call and continues a folder with `next_after_id`.
- **Pinned chat messages.** Each chat feed page carries the 20 latest pins and `meta.pinned_total`.

### Fixed

- **Large folders and chats.** Folder copy and path updates, where-used scans, direct chat lookup, group membership changes, unread fan-out, attachment and upload cleanup and private-disk moves read rows in batches or match in SQL.
