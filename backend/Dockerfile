FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip git && docker-php-ext-install pdo_pgsql && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/* \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && sed -ri 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf
COPY docker/php-security.ini /usr/local/etc/php/conf.d/zz-security.ini
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache && chmod -R u=rwX,g=rX,o= storage bootstrap/cache
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
EXPOSE 80
CMD ["sh","-c","php artisan migrate --seed --force && apache2-foreground"]
