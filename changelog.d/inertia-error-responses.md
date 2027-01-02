### Fixed

- **Error pages.** A failed Inertia request no longer opens a modal with a raw error page. Every error status now shows the error page (a 429 keeps its `Retry-After` header and shows the "back soon" copy). When the page cannot load its usual data, for example while the database is down, it shows a simpler page. A response that is not an Inertia page, such as a proxy error, shows an error toast with a reload action.
