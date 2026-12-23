### Fixed

- **Files with identical content.** Such uploads share their stored bytes. Moving one of them to another disk, or making it private or public, no longer breaks the others: the old bytes stay until no file or file version uses them.
- **Moving files between disks.** A file whose copy to the new disk fails stays where it was. Before, it could end up empty.
