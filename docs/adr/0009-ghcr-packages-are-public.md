# 0009 GHCR Packages Are Public

## Status
Accepted

## Context
Self-hosted apps ship a Docker image on GHCR (`ghcr.io/qiick-io/<repo>`), published by the release workflow on a `v*` tag. After the externa-core v1.4.0 release, an anonymous pull returned 403: the package had always been private.

## Decision
- The GHCR package of every public, self-hosted app is **public**, so `docker pull ghcr.io/qiick-io/<repo>:X.Y.Z` works without a login.
- The organization must allow public packages first: `qiick-io` Settings → Packages → package creation / visibility → Public.
- Then: package → Package settings → Danger Zone → Change visibility → Public, confirm with package name.
- GitHub does not allow a public package to become private again.
- "Internal" visibility needs GitHub Enterprise; not available on current plan.
- The first release of any other self-hosted app (Excubia, Signaculum, Foruli) checks its package visibility right after the image is published, before the release is announced.

## Alternatives Considered
- Keep packages private: rejected as it breaks the documented Docker install; the code is public anyway

## Consequences
- Anonymous `docker pull` works for all public self-hosted apps
- Verified for externa-core: manifests of `1.4.0`, `latest`, `1.3.0` answer 200 anonymously
- Organization setting for public packages enabled on `qiick-io`

## Links
- Applies to: GitHub Repo Settings
- Related: Release Process