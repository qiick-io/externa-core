# Externa multi-stage image
#   docker build --target development -t externa:dev .
#   docker build --target production -t externa:prod .

# Pin to patched PHP (>= 8.4.28, the 19 Nov 2026 security release; >= 8.4.27 already covered CVE-2026-109618 / CVE-2026-109619).
ARG PHP_VERSION=8.4.28
# Pin phpredis; install from GitHub tarball (bypass flaky pecl.php.net channel lookups).
ARG PHPREDIS_VERSION=6.3.0

FROM mirror.gcr.io/library/php:${PHP_VERSION}-fpm-bookworm AS php-base

ARG PHPREDIS_VERSION

RUN apt-get update && apt-get install -y --no-install-recommends \
        curl git unzip \
        libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev \
        $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) bcmath gd intl opcache pcntl pdo_mysql pdo_pgsql sockets zip \
    && curl -fsSL "https://github.com/phpredis/phpredis/archive/refs/tags/${PHPREDIS_VERSION}.tar.gz" \
        -o /tmp/phpredis.tar.gz \
    && mkdir -p /usr/src/php/ext/redis \
    && tar -xzf /tmp/phpredis.tar.gz -C /usr/src/php/ext/redis --strip-components=1 \
    && rm /tmp/phpredis.tar.gz \
    && docker-php-ext-install -j$(nproc) redis \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/*

COPY --from=mirror.gcr.io/library/composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html

# -----------------------------------------------------------------------------
# Build: composer --no-dev + npm build (Wayfinder needs vendor)
# -----------------------------------------------------------------------------
FROM php-base AS build

COPY --from=mirror.gcr.io/library/node:24-bookworm /usr/local/bin/node /usr/local/bin/node
COPY --from=mirror.gcr.io/library/node:24-bookworm /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -sf /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts

COPY package.json package-lock.json ./
RUN npm ci

COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');" \
    && php artisan package:discover --ansi \
    && npm run build \
    && rm -rf node_modules

# -----------------------------------------------------------------------------
# Vite (Compose): PHP for Wayfinder + Node for npm run dev
# -----------------------------------------------------------------------------
FROM php-base AS vite

COPY --from=mirror.gcr.io/library/node:24-bookworm /usr/local/bin/node /usr/local/bin/node
COPY --from=mirror.gcr.io/library/node:24-bookworm /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -sf /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

WORKDIR /var/www/html

# -----------------------------------------------------------------------------
# Development: extensions + nginx; source bind-mounted by Compose
# -----------------------------------------------------------------------------
FROM php-base AS development

RUN apt-get update && apt-get install -y --no-install-recommends nginx curl \
    && rm -rf /var/lib/apt/lists/*

COPY docker/nginx/default.conf /etc/nginx/sites-available/default
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-externa.ini
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN chmod +x /usr/local/bin/entrypoint.sh \
    && ln -sf /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default \
    && rm -f /etc/nginx/sites-enabled/default \
    && ln -sf /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default \
    && mkdir -p /run/nginx

EXPOSE 80
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["app"]

# -----------------------------------------------------------------------------
# Production: baked application
# -----------------------------------------------------------------------------
FROM php-base AS production

RUN apt-get update && apt-get install -y --no-install-recommends nginx curl \
    && rm -rf /var/lib/apt/lists/*

COPY docker/nginx/default.conf /etc/nginx/sites-available/default
COPY docker/php/opcache.prod.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-externa.ini
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN chmod +x /usr/local/bin/entrypoint.sh \
    && ln -sf /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default \
    && mkdir -p /run/nginx

COPY --from=build /var/www/html /var/www/html

RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R ug+rwx /var/www/html/storage /var/www/html/bootstrap/cache

ENV APP_ENV=production
EXPOSE 80
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["app"]
