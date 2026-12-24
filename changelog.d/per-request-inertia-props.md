### Fixed

- **Shared page data.** Data shared with a page, such as the signed-in user, is now cleared after every request. In a long-lived PHP worker, an error page without a session could include the data of the previous visitor.
