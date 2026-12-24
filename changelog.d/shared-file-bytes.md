### Fixed

- **Files with identical content.** Such uploads share their stored bytes. Moving one of them to another disk, or making it private or public, no longer breaks the others: the old bytes stay until no file or file version uses them.
- **Moving files between disks.** A file whose copy to the new disk fails stays where it was. Before, it could end up empty.

### Security

- **Private files on the public disk.** Private files no longer end up or stay on the public `assets` disk. Uploads share stored bytes only on the same disk, copies of private files stay private, unfinished chunked uploads never wait on the public disk, and earlier versions and files in the trash follow the visibility of their file or folder.
- **Visibility and bytes together.** A change of visibility or place and the move of the bytes now succeed or fail together. Public bytes that cannot be removed are reported and removed by the next run of `php artisan files:migrate-private-disk`.

### Upgrade notes

- If you come from a release before 1.5.15, follow the 1.5.15 section of `UPGRADING.md`: check for files with missing bytes, restore them, then run `php artisan files:migrate-private-disk` until it succeeds. It covers earlier versions and the trash, and removes stored bytes that no file or version uses any more. Only installs that serve the local `assets` disk are affected.
