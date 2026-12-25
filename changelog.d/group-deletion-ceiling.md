### Security

- **Deleting user groups.** Deleting a group, alone, in bulk or through the assistant, now needs all the access its roles grant, as restoring it does. The same applies to taking roles or members out of a group. Before, a person who may delete groups could take the `admin` role from its members by deleting their group. Only groups that grant super-admin were protected.
