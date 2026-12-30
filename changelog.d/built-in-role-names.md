### Security

- **Built-in role names.** The roles `super-admin`, `admin`, `reader` and `public` can no longer be renamed, and no other role can take one of these names. Before, a role manager could rename `admin` and create a new role with that name, which received every permission at the next `db:seed`.

### Changed

- **`db:seed` and the admin role.** Seeding gives the `admin` role every permission only when it creates the role. Permissions an operator took from it stay removed, and permissions new in a release are still granted.
