### Fixed

- **Unknown addresses.** A signed-in person who opens an address that does not exist sees the "not found" page instead of landing on the dashboard without a message.
- **List pages.** A sort, filter or search parameter sent as an array (`?sort[]=id`) is ignored instead of failing with a server error.
- **Scheduled publishing.** Publish and unpublish dates after 17 January 2038 or before 1970 are refused with a message; on MySQL they failed with a server error.
