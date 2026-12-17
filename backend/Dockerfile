FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip git && docker-php-ext-install pdo_pgsql && a2enmod rewrite headers && printf 'expose_php=Off\n' > /usr/local/etc/php/conf.d/hardening.ini && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader && chown -R www-data:www-data storage bootstrap/cache
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
EXPOSE 80
CMD ["sh","-c","php artisan migrate --seed --force && apache2-foreground"]
