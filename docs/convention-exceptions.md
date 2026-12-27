# Exceptions to the fleet conventions

`qiick-standards.json` lists the fleet conventions that Externa does not meet yet, under `conventions.divergences`. The standards check fails when an exception expires, or when it is no longer needed. This page is the plan for the exceptions of #853 that are still open. They expire on 2027-03-01. The other exceptions have their own reason and issue in the file.

All of them except F8 and F26 close before Externa 1.6.0. Each one is a pull request of its own that also removes the exception and its row here. F8 and F26 stay, for the reasons in the table.

| Id  | What fails today                                                                                                                                                                                                      | How it closes before 1.6.0                                                                                                                                                                                                     |
| --- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| F22 | `docs/runbooks/backup.md` has no restore drill.                                                                                                                                                                       | Restore a real backup into an empty environment and record the result.                                                                                                                                                         |
| F28 | No workflow calls the shared `ui-quality.yml`.                                                                                                                                                                        | Call it in the lint workflow and fix what it finds.                                                                                                                                                                            |
| F34 | `docs/asvs.md` is the empty template.                                                                                                                                                                                 | Assess the 253 requirements with evidence and link an issue for each gap.                                                                                                                                                      |
| F8  | Ten findings in released migrations: `timestamp()` for future dates and JSON columns named `metadata`. The check also reports 28 query calls, such as `->whereNull('organisation_id')`, that it mistakes for columns. | It does not close here: released migrations never change. Step 5 of #827 moves the dates to `dateTime` with new migrations. app-ui must stop reporting query calls. Then the exception is renewed for the released files only. |
| F26 | Externa does not require `qiick/excubia-core`.                                                                                                                                                                        | It does not close. The package is optional for Externa, by the maintainer's decision of 2026-11-16: monitoring an installation is the choice of its owner. Renew it at each review.                                            |

The order is from the smallest to the largest. If an item is not closed on 2027-03-01, the maintainer decides again; the date does not move by itself.

## MCP connection test (C84)

`tests/BrowserMcp/McpOAuthConnectBrowserTest.php` runs in the required `browser` check on every pull request with code. It follows the fleet decision of 2026-12-21 with one difference:

- **Client.** The decision asks for a client that is identified by a metadata document (CIMD). Externa does not support that yet, so the test client registers itself (DCR). When Externa adopts `qiick/laravel-mcp-oauth`, change the test to a CIMD client and delete this section.

C84 passes, so `qiick-standards.json` has no exception for it.
