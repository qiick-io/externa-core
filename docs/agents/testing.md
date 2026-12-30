> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Testing

- Pest for PHP (`*Test.php`), Vitest or `node:test` for TypeScript / scripts. Test behaviour, not private structure.
- Every behaviour change adds or updates a test that fails without the change. Pure copy, styling or layout changes need none.
- Never delete, skip or weaken an existing test to get green; ask the maintainer first.
- No real network, AI provider or external process in tests: `Http::fake()`, `Process::fake()`, recorded fixtures, fake providers.
- Use model factories (and their states) for test data.
- UI flows that only a browser proves (navigation, dialogs, keyboard, focus) get a Pest browser test (`tests/Browser`, `pestphp/pest-plugin-browser`) where the repo has the plugin; check light and dark.
- `tests/Arch/NamingArchitectureTest.php` stays green. A new class satisfies its role suffix; scaffolding is listed in `tests/Arch/naming-architecture.php`, never renamed.
- Run the narrowest tests while iterating (`--filter`, a file path), and the repo's full quality gate (listed in its own section) before every push.

## MCP OAuth connect

Every product that serves `POST /mcp` runs `tests/BrowserMcp/McpOAuthConnectBrowserTest.php` in a required CI status check on every pull request. Run both variants in one Chromium job. C84 checks that the test file exists for products that expose the route.

- Start with an empty database. Run the product's production install and upgrade commands, then create the first owner in the browser using the product's one-time setup link.
- Use a public Client ID Metadata Document (CIMD) client with PKCE S256, a loopback redirect, an explicit `resource` and scope `mcp:use`. Serve fixture metadata for the external client in CI.
- Submit consent in Pest Browser and complete the product's identity-confirmation prompt when it is required. Cover a password-only owner and an owner who enrolls a passkey through Chromium's virtual authenticator.
- Exchange the returned authorization code for a token. Use that token over HTTP to initialize `/mcp` and call `tools/list` successfully.

The [decision record](https://github.com/LucaGiardi20/knowledge/blob/main/decisions/2026-12-21-mcp-e2e-required.md) records the Excubia first-owner regression and the release requirement for `laravel-mcp-oauth`.
