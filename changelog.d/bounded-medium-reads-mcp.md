### Changed

- **MCP OAuth administration.** Clients and blocked redirect hosts list in separate pages. Blocking unused clients acts on the current page.
- **Connected apps.** Settings → Connected apps lists your grants in pages.
- **MCP consent.** The consent form lists up to 200 roles and shows how many exist. The server checks the chosen role directly.

### Fixed

- **MCP OAuth redirect checks.** Blocked redirect hosts are looked up by index instead of reading every rule.
