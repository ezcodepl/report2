FROM php:8.4-fpm

# Instalacja wymaganych rozszerzen (libzip do obslugi ZIP, pdo_mysql do bazy, cron do cyklicznego pobierania poczty)
RUN apt-get update && apt-get install -y --no-install-recommends \
    libzip-dev \
    zip \
    cron \
    && docker-php-ext-install -j$(nproc) zip pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

# Bezpieczne zapisanie limitow bezposrednio w konfiguracji PHP kontenera
RUN echo "upload_max_filesize = 120M" > /usr/local/etc/php/conf.d/uploads.ini \
    && echo "post_max_size = 120M" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "memory_limit = 512M" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "max_execution_time = 300" >> /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /var/www/html

# Harmonogram cron uruchamiajacy co minute sprawdzanie harmonogramu pobierania wiadomosci z poczty + start php-fpm
CMD ["sh", "-c", "mkdir -p /var/www/html/dane /var/www/html/temp && chown -R www-data:www-data /var/www/html/dane /var/www/html/temp && echo '* * * * * www-data /usr/local/bin/php /var/www/html/cron_fetch.php >> /var/log/cron_fetch.log 2>&1' > /etc/cron.d/raporty2-fetch && chmod 0644 /etc/cron.d/raporty2-fetch && cron && exec php-fpm"]
