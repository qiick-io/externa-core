### Security

- **SSO-only mode.** Two changes at the same moment, for example two super-admins who deactivate each other, can no longer take away the last super-admin who can sign in without the identity provider. The check now also runs inside the transaction of every account, role and group change.
