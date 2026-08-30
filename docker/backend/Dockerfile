# syntax=docker/dockerfile:1
FROM php:8.3-fpm-alpine

# --- Estensioni PHP -----------------------------------------------------------
# pdo_sqlite/sqlite3: store credenziali operatore, separato dal DB legacy
# MariaDB (pdo_mysql), vedi App\Database\AuthConnection.
RUN apk add --no-cache icu-libs oniguruma fcgi tzdata sqlite-libs \
    && apk add --no-cache --virtual .build-deps icu-dev oniguruma-dev sqlite-dev ${PHPIZE_DEPS} \
    && docker-php-ext-install -j"$(nproc)" pdo pdo_mysql pdo_sqlite intl opcache mbstring \
    && apk del .build-deps

# --- Composer (solo per generare l'autoload PSR-4, nessuna dipendenza esterna) -
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# --- Configurazione PHP / PHP-FPM ---------------------------------------------
COPY docker/backend/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/backend/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/backend/healthcheck.sh /usr/local/bin/healthcheck.sh
RUN chmod +x /usr/local/bin/healthcheck.sh

# --- Codice applicativo --------------------------------------------------------
WORKDIR /var/www/html
COPY backend/ ./
RUN composer dump-autoload --classmap-authoritative --no-dev --no-interaction \
    && rm -f /usr/local/bin/composer \
    && chmod +x bin/create-user.php

# --- Utente non-root dedicato --------------------------------------------------
RUN addgroup -g 10001 -S appgroup \
    && adduser -S -D -H -u 10001 -G appgroup appuser \
    && mkdir -p /var/log/app /var/lib/app/auth \
    && chown -R appuser:appgroup /var/www/html /var/log/app /var/lib/app/auth

USER appuser

EXPOSE 9000

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD /usr/local/bin/healthcheck.sh

CMD ["php-fpm", "-F"]
