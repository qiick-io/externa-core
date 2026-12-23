### Fixed

- **Files with identical content.** Such uploads share their stored bytes. Moving one of them to another disk, or making it private or public, no longer breaks the others: the old bytes stay until no file or file version uses them.
- **Moving files between disks.** A file whose copy to the new disk fails stays where it was. Before, it could end up empty.

### Security

- **Private files on the public disk.** Files in private folders no longer end up on the public `assets` disk when a public file has the same content, when they are copied from a public folder, or when the folder becomes private during a chunked upload. Uploads now share stored bytes only on the same disk.

### Upgrade notes

- Run `php artisan files:migrate-private-disk` once after the upgrade to move private files that earlier releases left on the public disk. Run it again if making a file private ends with an error.
