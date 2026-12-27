### Fixed

- **Installer on MySQL, MariaDB and PostgreSQL.** `php artisan externa:install` now creates the tables in the database you name. Before, on a first installation it used the framework default, a database called `laravel`, while `.env` got your answer. It also stops when the configuration is cached, because the cache names a database of its own: run `php artisan config:clear` first.
