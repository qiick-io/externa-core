> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/templates/changelog-fragments.md` in app-ui and run the sync from your pinned app-ui ref.

# Changelog fragments

Each pull request with a change worth telling users or maintainers adds one file here. It never adds entries to `CHANGELOG.md`: the release PR does that with a script. Two pull requests then never edit the same lines.

- **Name:** the branch slug or the pull request number, in kebab-case: `42-project-registration.md` or `57.md`.
- **Content:** one or more section headings, each with its entries, written as they should read in `CHANGELOG.md`. Links are relative to the repository root.
- **Sections:** `Added`, `Changed`, `Deprecated`, `Removed`, `Fixed`, `Security`, `Upgrade notes`.
- **No fragment** for a change nobody outside the pull request needs to know about.

```markdown
### Fixed

- **Project list.** Archived projects no longer count towards the limit (#42).

### Upgrade notes

- Run `php artisan projects:recount` once after the upgrade.
```

Check your fragment with `node scripts/changelog.mjs --check`. Without a base ref this skips one comparison that CI runs with `HEAD^1`: no new lines under `[Unreleased]`. To run it locally, add the base branch: `node scripts/changelog.mjs --check origin/develop`.

You can still correct an entry that already stands under `[Unreleased]`, as long as the section does not gain lines.

## At release time

```bash
node scripts/changelog.mjs 1.2.0 --dry-run # print the new section, change nothing
node scripts/changelog.mjs 1.2.0           # write it to CHANGELOG.md and delete the fragments
```

The script also moves whatever still stands under `[Unreleased]`, older headings of its own included, and adds the compare link.
