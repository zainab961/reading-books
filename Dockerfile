FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libcurl4-openssl-dev \
 && docker-php-ext-install pdo_pgsql \
 && (php -m | grep -qi '^curl$' || docker-php-ext-install curl) \
 && rm -rf /var/lib/apt/lists/*
COPY public/ /var/www/html/
COPY notify.php /var/www/notify.php
