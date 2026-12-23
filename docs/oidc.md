# SSO providers on private networks

Externa connects to public HTTPS identity providers by default. To use a provider on a trusted private network, set `EXTERNA_OIDC_ALLOW_PRIVATE_HOSTS=true` on every Externa process, rebuild cached configuration, and restart the web and queue workers. Configure the provider in **Settings → Authentication & security**. The browser still needs to reach the provider to sign in.

The opt-in permits private, loopback and link-local addresses other than blocked cloud metadata destinations. It also permits plain HTTP for every provider, including public hosts. Plain HTTP can expose credentials and provider responses in transit. Prefer HTTPS, limit outbound access to the intended provider, and use only a provider you control or trust.

Instance super-admins see the warning on the dashboard’s Instance health card and Health tab while the option is on. To restore the public HTTPS default, unset the variable or set it to `false`, then rebuild the configuration cache and restart the workers.
