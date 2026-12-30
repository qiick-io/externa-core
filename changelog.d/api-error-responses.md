### Fixed

- **API errors.** Every error under `/api` is JSON, also for a client that sends no `Accept` header. Before, such a client got an HTML page or a redirect.
- **API key limit.** Responses to an API key carry `X-RateLimit-Limit` and `X-RateLimit-Remaining`, and a refused request (429) also `Retry-After`. When a request cost budget is set as well, the headers describe the limit that runs out first.
