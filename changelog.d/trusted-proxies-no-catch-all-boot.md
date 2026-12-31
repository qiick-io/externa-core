### Changed

- **Trusted proxies.** Externa refuses to boot when `TRUSTED_PROXIES` holds a catch-all entry (`*`, `**`, `0.0.0.0/0`, `::/0` or equivalent ranges), with a message naming the entry when possible. List the addresses of your reverse proxies instead, or leave the setting empty without a proxy. See `UPGRADING.md`.