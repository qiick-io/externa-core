# Browser storage and third parties

What this product stores in the browser (cookies, `localStorage`, `sessionStorage`, IndexedDB) and every third-party origin the browser contacts, for the ePrivacy Directive and GDPR. "Strictly necessary" means the item is needed to serve the page or run a feature the person asked for; "user-requested preference" means it remembers a choice the person made and is not strictly necessary, so it needs consent where the ePrivacy Directive applies.

A PR that adds a cookie, a browser-storage key or an outbound browser request updates this page.

## Cookies

| Name             | Purpose                                                        | Lifetime                          | Category                  |
| ---------------- | -------------------------------------------------------------- | --------------------------------- | ------------------------- |
| `externa-session` | Session identification (name from `SESSION_COOKIE`, default `<app-slug>-session`) | `SESSION_LIFETIME` (120 minutes) | Strictly necessary      |
| `XSRF-TOKEN`     | CSRF token, read by JavaScript and sent as `X-XSRF-TOKEN`      | Session                           | Strictly necessary      |
| `__Host-oidc_logout_state` | Matches the return from the identity provider after an SSO logout (`oidc_logout_state` over plain HTTP) | 10 minutes, or until the return | Strictly necessary |
| `appearance`     | Theme choice (light/dark/system), applied before paint for SSR hydration | 365 days                          | User-requested preference |
| `sidebar_state`  | Sidebar expanded or collapsed (set by the shadcn `Sidebar`)    | 7 days                            | User-requested preference |

`externa-session`, `__Host-oidc_logout_state` and `XSRF-TOKEN` are `HttpOnly` (except `XSRF-TOKEN`, which JavaScript must read), `Secure` when served over HTTPS, and `SameSite=Lax`. `appearance` and `sidebar_state` are not `HttpOnly` and are not `__Host-` prefixed.

## Browser storage

### localStorage

| Key                                              | Purpose                                             | Category                  |
| ------------------------------------------------ | --------------------------------------------------- | ------------------------- |
| `appearance`                                     | Theme choice (light/dark/system)                    | User-requested preference |
| `externa:item-draft:{collectionId}:{itemId}`     | Autosaved draft of a collection item form           | User-requested preference |

### sessionStorage and IndexedDB

None.

## Third-party origins the browser contacts

| Origin                                             | Type          | Purpose and what is sent                                                                 | Self-hostable? |
| -------------------------------------------------- | ------------- | ---------------------------------------------------------------------------------------- | -------------- |
| `https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png` | Map tiles (loaded as images) | Base map for the map coordinate field. The request carries the visitor's IP address and the requested tile coordinates (zoom level and `x`/`y` tile indices), which reveal the map area being viewed. | Yes — the tiles can be proxied through the operator's own domain or served from a self-hosted tile server; OpenStreetMap data is open. |

The map tile origin is the only third-party origin the browser contacts by default. Fonts, realtime and user files are all served from the operator's own infrastructure (see below).

## Self-hosted, no external dependency

- **Fonts:** `@fontsource-variable/geist` and `@fontsource-variable/geist-mono` are bundled in the build and served from the same origin.
- **Realtime:** Laravel Reverb is self-hosted (`laravel/reverb`); the `pusher-js` client is bundled, so the WebSocket connects to the operator's own server.
- **User files:** previews and downloads come from the operator-configured filesystem disk (local, S3, GCS, Azure or a CDN the operator controls).
- **Vite dev server:** present only in local development, never in a production build.
- **npm dependencies:** bundled by Vite; the browser loads no runtime CDN script, style or font.