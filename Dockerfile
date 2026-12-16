# syntax=docker/dockerfile:1
#
# Firefly III FinTS Importer — production image.
# PHP 8.5 + Apache, modernized UI, clean composer install.
#
# Build:  docker build -t firefly-fints-importer .
# Run:    docker run -p 8080:80 -v ./data:/opt/fints/firefly-iii-fints-importer/data \
#            -e LOG_LEVEL=info firefly-fints-importer
#
FROM php:8.5-apache

# System dependencies + PHP extensions the importer needs.
RUN apt-get update && apt-get install -y --no-install-recommends \
        libcurl4-openssl-dev \
        libzip-dev \
        libxml2-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        curl mbstring xml dom zip bcmath intl \
    && rm -rf /var/lib/apt/lists/*

# Composer (stable v2).
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /opt/fints/firefly-iii-fints-importer

# Dependencies first (better layer caching).
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# Application code + a writable dir for the Twig cache.
COPY app/  ./app/
COPY data/ ./data/
RUN mkdir -p var app/configurations && chown -R www-data:www-data /opt/fints/firefly-iii-fints-importer

# Apache: enable mod_rewrite and security headers.
RUN a2enmod rewrite headers

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s \
    CMD curl -fs http://localhost/health || exit 1

CMD ["apache2-foreground"]
