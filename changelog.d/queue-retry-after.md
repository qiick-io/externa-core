### Fixed

- **Long background jobs.** Collection imports, field conversions, file copies, zip downloads and Git exports are no longer started a second time while the first run continues: the queue now waits 660 seconds, above the longest job.
- **Empty trash.** A large trash, or one large folder in it, is emptied file by file in several jobs of up to 10 minutes instead of one of up to an hour. You still get one notification. Files trashed or restored after you emptied the trash are kept, also when the job is retried; a folder that still holds one of them stays in the trash.
- **Permanent delete.** The stored bytes of a file are removed only once its database row is really gone. Bytes shared by files with identical content stay until the last of those files is deleted. Before, deleting one of them broke the others.

### Upgrade notes

- If you set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER`, `BEANSTALKD_QUEUE_RETRY_AFTER` or an SQS visibility timeout, raise it above 600 seconds.
- A job whose worker is killed starts again after 11 minutes instead of 2.
- Restart the queue workers with the upgrade, and let a running "Empty trash" finish first. If the old and the new release work on the same request, it can be reported as failed; no kept file is lost, and emptying the trash again finishes it.
