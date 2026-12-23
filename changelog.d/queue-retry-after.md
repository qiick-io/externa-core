### Fixed

- **Long background jobs.** Collection imports, field conversions, file copies, zip downloads and Git exports are no longer started a second time while the first run continues: the queue now waits 660 seconds, above the longest job.
- **Empty trash.** A large trash is emptied by several jobs of up to 10 minutes instead of one of up to an hour. You still get one notification, with the total. Files moved to the trash after you emptied it stay there.

### Upgrade notes

- If you set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER`, `BEANSTALKD_QUEUE_RETRY_AFTER` or an SQS visibility timeout, raise it above 600 seconds.
- A job whose worker is killed starts again after 11 minutes instead of 2.
