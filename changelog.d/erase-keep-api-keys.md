### Changed

- **Account erasure.** The API keys and OAuth connections of an erased person are revoked and stay in the database, as the record of what had access. They have no owner, name or IP address, and a new public ID. The keys also stay in the API keys list; the OAuth connections are not shown. Development builds of 1.6.0 deleted both. As with any revoked key, a role cannot be deleted while one of them uses it.
- Activity log entries about these keys show the new public ID. Their name, prefix and IP addresses become `erased`. Entries of actions done with such a key no longer say which key it was.
- Notices in the app that tell other people that such a key expires soon are deleted. Emails that were already sent stay in the recipient's mailbox.
- An expiry notice still in the queue is not sent when the key is revoked in the meantime.
- **Upgrade:** run the migrations before 1.6.0 serves requests. Put the app in maintenance mode (`php artisan down`) or stop the web server before you replace the code. With Docker, migrate before you send traffic to the new containers. See [UPGRADING.md](UPGRADING.md#migrate-before-160-serves-requests).
