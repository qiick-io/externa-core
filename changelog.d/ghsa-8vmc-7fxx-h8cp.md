### Security

- **Collections outside a role's grants.** A role with grants on some collections and global collection permissions could read the fields of every other collection, rename it, change its fields and layout, delete or restore it, and overwrite singleton content. The assistant could do the same, copy sample items and import rows. These actions now need the matching grant on that collection, and relation pickers list only readable collections. Roles without any collection grant are unchanged (GHSA-8vmc-7fxx-h8cp).

### Upgrade notes

- Once a role has grants on some collections, its members need Read on a collection to open its fields, Update to change settings, fields, layout and singleton content or to restore it, and Delete to delete it. An API key whose role has such grants can add fields to a collection it just created only after you grant that collection in **Settings → Roles**.
