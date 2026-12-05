#!/usr/bin/env bash
set -euo pipefail

role="${1:-app}"

cd /var/www/html

# Refuse well-known placeholder DB passwords in production (#272).
if [[ "${APP_ENV:-local}" == "production" ]]; then
  case "${DB_PASSWORD:-}" in
    ''|'change-me'|'changeme'|'password'|'secret')
      echo "Refusing to start: set a strong DB_PASSWORD (got placeholder/empty) when APP_ENV=production." >&2
      exit 1
      ;;
  esac
fi

mkdir -p storage/framework/{cache/data,sessions,views} storage/logs storage/app/{public,private,zips,tmp} bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
chmod -R ug+rwx storage bootstrap/cache 2>/dev/null || true

# Bind :80 immediately so host-published ports accept TCP while composer/migrate run.
# Docker marks the container "running" as soon as entrypoint starts; without this,
# browsers see ERR_CONNECTION_REFUSED until nginx finally starts (minutes on cold vendor).
# Mid-boot may be 502 (no php-fpm yet) — not connection refused.
stop_nginx_daemon() {
  if [[ -f /run/nginx.pid ]] || [[ -f /var/run/nginx.pid ]]; then
    nginx -s quit 2>/dev/null || true
    for _ in $(seq 1 25); do
      [[ -f /run/nginx.pid || -f /var/run/nginx.pid ]] || break
      sleep 0.2
    done
  fi
}

if [[ "$role" == "app" ]]; then
  # Dev bind-mount: keep site config in sync without rebuilding the image.
  if [[ -f /var/www/html/docker/nginx/default.conf ]]; then
    cp /var/www/html/docker/nginx/default.conf /etc/nginx/sites-available/default
  fi
  nginx 2>/dev/null || true
fi

if [[ -f artisan ]]; then
  # Dev bind-mount: only the app role installs into the named vendor volume;
  # sibling workers wait so parallel composer installs cannot corrupt the archive cache.
  if [[ "${APP_ENV:-local}" != "production" && -f composer.json ]]; then
    if [[ "$role" == "app" ]]; then
      if [[ ! -f vendor/autoload.php ]]; then
        echo "Installing Composer dependencies..."
        composer install --no-interaction --prefer-dist --optimize-autoloader
      fi
    else
      echo "Waiting for vendor/autoload.php..."
      for i in $(seq 1 180); do
        [[ -f vendor/autoload.php ]] && break
        sleep 1
      done
    fi
    if [[ ! -f vendor/autoload.php ]]; then
      echo "vendor/autoload.php missing" >&2
      exit 1
    fi
  fi

  if [[ -f artisan && -z "${APP_KEY:-}" ]]; then
    echo "Generating APP_KEY..."
    php artisan key:generate --force || true
  fi

  # OAuth for remote MCP clients (#802 / #815) signs access tokens with Passport's key pair:
  # generated once into the persistent storage volume (unless PASSPORT_PRIVATE_KEY /
  # PASSPORT_PUBLIC_KEY are set), so enabling OAuth later does not 503. Then narrowed again:
  # league/oauth2-server refuses a key file whose mode is not 400, 440, 600, 640 or 660, and
  # the chmod above widens it.
  if [[ "$role" == "app" && -z "${PASSPORT_PRIVATE_KEY:-}" && ! -f storage/oauth-private.key ]]; then
    echo "Generating the OAuth signing keys..."
    php artisan passport:keys --no-interaction
  fi

  if [[ -f storage/oauth-private.key ]]; then
    chown www-data:www-data storage/oauth-private.key storage/oauth-public.key 2>/dev/null || true
    chmod 600 storage/oauth-private.key
    chmod 660 storage/oauth-public.key
  fi

  if [[ -n "${DB_HOST:-}" && "${DB_CONNECTION:-}" != "sqlite" ]]; then
    echo "Waiting for database ${DB_HOST}:${DB_PORT:-5432}..."
    for i in $(seq 1 60); do
      if php -r "
        try {
          new PDO(
            sprintf('%s:host=%s;port=%s;dbname=%s',
              getenv('DB_CONNECTION') === 'pgsql' ? 'pgsql' : 'mysql',
              getenv('DB_HOST'),
              getenv('DB_PORT') ?: (getenv('DB_CONNECTION') === 'pgsql' ? '5432' : '3306'),
              getenv('DB_DATABASE')
            ),
            getenv('DB_USERNAME'),
            getenv('DB_PASSWORD') ?: ''
          );
          exit(0);
        } catch (Throwable \$e) { exit(1); }
      "; then
        break
      fi
      sleep 1
    done
  fi

  # Deploy-pipeline caches only (F35): externa:upgrade clears config and never rebuilds
  # these. Keep APP_ENV in the real process environment so config:cache selects the same
  # dotenv files as production boots (see docs/runbooks/deploy.md).
  if [[ "${APP_ENV:-local}" == "production" || "${CACHE_CONFIG:-false}" == "true" ]]; then
    php artisan config:cache || true
    php artisan route:cache || true
    php artisan view:cache || true
    php artisan event:cache || true
  fi

  if [[ "$role" == "app" && "${APP_ENV:-local}" == "production" ]]; then
    php artisan externa:check-trusted-proxies --no-interaction || true
  fi

  # Gated first-boot: migrate / seed never run unless explicitly enabled.
  # Defaults false so image restarts cannot surprise-mutate a live DB.
  # Compose samples set RUN_MIGRATIONS=true for first bring-up; RUN_SEED stays opt-in.
  if [[ "${RUN_MIGRATIONS:-false}" == "true" ]]; then
    echo "RUN_MIGRATIONS=true — running migrate --force"
    php artisan migrate --force
  fi

  if [[ "${RUN_SEED:-false}" == "true" ]]; then
    echo "RUN_SEED=true — running db:seed --force (permissions and roles)"
    php artisan db:seed --force
  fi

  if [[ "${STORAGE_LINK:-true}" == "true" ]]; then
    php artisan storage:link --force 2>/dev/null || true
  fi
fi

# Long-lived workers must not stay root (blast radius). App (nginx/php-fpm) stays root
# so it can bind :80; workers drop to www-data after root-only setup above.
run_worker() {
  if [[ "$(id -u)" -eq 0 ]]; then
    exec setpriv --reuid=www-data --regid=www-data --init-groups -- "$@"
  fi
  exec "$@"
}

case "$role" in
  app)
    stop_nginx_daemon
    php-fpm -D
    exec nginx -g 'daemon off;'
    ;;
  horizon)
    run_worker php artisan horizon
    ;;
  reverb)
    run_worker php artisan reverb:start --host=0.0.0.0 --port="${REVERB_SERVER_PORT:-8080}"
    ;;
  scheduler)
    run_worker php artisan schedule:work
    ;;
  pulse)
    run_worker php artisan pulse:work
    ;;
  queue)
    run_worker php artisan queue:work --sleep=1 --tries=3 --timeout=90
    ;;
  *)
    exec "$@"
    ;;
esac
