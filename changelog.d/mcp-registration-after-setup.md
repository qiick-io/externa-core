### Security

- **MCP OAuth.** On a new install, AI clients can register themselves only after the first owner account exists. Until then `POST /oauth/register` answers 404. OAuth stays on by default.
