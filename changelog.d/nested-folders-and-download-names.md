### Fixed

- **Folders with several items.** Deleting several files at once, and deleting, renaming or zipping a folder with several items, no longer fails with a server error when `APP_ENV` is not `production`.
- **Download names.** A file's download name can no longer contain a slash, which made the file impossible to download. Files stored with such a name download again, with `_` instead of the slash.
