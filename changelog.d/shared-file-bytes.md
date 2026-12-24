### Fixed

- **Files with identical content.** Such uploads share their stored bytes. Moving one of them to another disk, or making it private or public, no longer breaks the others: the old bytes stay until no file or file version uses them.
- **Moving files between disks.** A file whose copy to the new disk fails stays where it was. Before, it could end up empty.

### Security

- Private files no longer end up on the public `assets` disk. Uploads share stored bytes only on the same disk, copies of private files stay private, and earlier versions and files in the trash follow the visibility of their file or folder.
- Parts of unfinished uploads and cached images of files on the local disks are now always stored on the private disk.
- A change of visibility or place is undone when the bytes cannot be copied. The old public bytes are removed after the change. If that fails, they stay readable by direct link until `php artisan files:migrate-private-disk` removes them.

### Upgrade notes

- If you come from a release before 1.5.15, follow [the 1.5.15 section of the upgrade guide](UPGRADING.md#1515). If you keep private files on the local disk, block `/storage/assets` at the web server **before** you deploy, and open it again only after the last step: restore missing bytes, run `php artisan files:migrate-private-disk` until it succeeds, and review the unknown objects it reports.
