# syntax=docker/dockerfile:1
#
# Firefly III FinTS Importer — production image.
#
# PHP 8.4 + Apache. (8.5 crashed in practice; bump the tag back once the
# remaining 8.5 issues are sorted — nothing here is 8.4-specific.)
#
# Build:  docker compose up -d --build
# Run:    http://localhost:8080  (health: /health)
#
FROM php:8.4-apache

# System dependencies + PHP extensions the importer needs.
#
# The base php:8.4-apache image ships curl + dom + xml prebuilt, but
# mbstring / bcmath / intl are NOT prebuilt — docker-php-ext-install falls
# back to pecl, which compiles from source and therefore needs a C toolchain
# (gcc, make) plus the lib* dev packages that provide the headers.
# libicu-dev is required for intl. libonig-dev + pkg-config are required too:
# the intl pecl build auto-detects the Oniguruma regex library via pkg-config,
# and without them it dies at configure with "ONIG_CFLAGS / ONIG_LIBS" errors.
# Without these the pecl build step fails and exits 1.
#
# apt-get runs twice + --fix-missing: a transient mirror hiccup ("Hash Sum
# mismatch") on a single .deb is a real thing with Debian mirrors, and the
# retry + fix-missing lets a stale/corrupt mirror package recover without
# failing the whole build.
#
# NOTE: each apt-get sub-command gets its own RUN line so a parse failure
# (e.g. a backslash eaten by an editor) is isolated to a single line instead
# of cascading through the whole RUN.
RUN (apt-get update && apt-get install -y --no-install-recommends --fix-missing \
        curl gcc g++ make autoconf pkg-config \
        libicu-dev libonig-dev libcurl4-openssl-dev libzip-dev libxml2-dev zlib1g-dev \
        unzip \
    ) || (apt-get update && apt-get install -y --no-install-recommends --fix-missing \
        curl gcc g++ make autoconf pkg-config \
        libicu-dev libonig-dev libcurl4-openssl-dev libzip-dev libxml2-dev zlib1g-dev \
        unzip \
    )
RUN docker-php-ext-install -j"$(nproc)" \
        curl mbstring xml dom zip bcmath intl \
    && rm -rf /var/lib/apt/lists/*

# Composer (stable v2).
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /opt/fints/firefly-iii-fints-importer

# Dependencies first (better layer caching).
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# Application code + writable dirs (Twig cache, configurations).
COPY app/  ./app/
COPY data/ ./data/
RUN mkdir -p var app/configurations data/configurations \
    && chown -R www-data:www-data /opt/fints/firefly-iii-fints-importer

# Runtime entrypoint: the compose bind-mount on data/configurations overrides
# the build-time chown (the host dir may be root/1000-owned), so fix ownership
# of the config volumes each container start before Apache begins.
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh
ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]

# Point Apache at the app. The stock image serves /var/www/html, which is
# empty — that's where the 403 Forbidden came from. index.php is the single
# entry point and routes /api/*, /save-config and /health itself, so rewrite
# every non-file URL through it.
RUN a2enmod rewrite headers \
    && { \
        echo '<VirtualHost *:80>'; \
        echo '    DocumentRoot /opt/fints/firefly-iii-fints-importer/app'; \
        echo '    <Directory /opt/fints/firefly-iii-fints-importer/app>'; \
        echo '        Options -Indexes +FollowSymLinks'; \
        echo '        AllowOverride All'; \
        echo '        Require all granted'; \
        echo '        RewriteEngine On'; \
        echo '        RewriteCond %{REQUEST_FILENAME} !-f'; \
        echo '        RewriteRule ^ index.php [QSA,L]'; \
        echo '    </Directory>'; \
        echo '    ErrorLog ${APACHE_LOG_DIR}/error.log'; \
        echo '    CustomLog ${APACHE_LOG_DIR}/access.log combined'; \
        echo '</VirtualHost>'; \
    } > /etc/apache2/sites-available/000-default.conf

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD curl -fs http://localhost/health || exit 1

CMD ["apache2-foreground"]
