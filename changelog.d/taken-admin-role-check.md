### Security

- **Check for a taken admin role.** `permissions:sync`, which `externa:upgrade` runs, warns when a person created the role named `admin`, and no longer grants it the permissions of a new release. The warning says how to create the built-in role again. This can only concern installs that ran a development version.
