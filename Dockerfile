# CORA — PHP 8.2 + Apache
#
# The document root is public/ on purpose. Nothing above it (config, includes,
# models, the SQL dump) is reachable over HTTP, which is the same protection the
# project-root .htaccess gives on Apache shared hosting.
FROM php:8.2-apache

# pdo_mysql for the database, mbstring for name/CSV handling (libonig is its
# only build dependency). Everything else the app needs is in the base image.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libonig-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-cora.ini
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html
COPY --chown=www-data:www-data . /var/www/html

# Apache runs as www-data; make sure the tree is readable and not group-writable
# by anything else. The app writes nothing inside the project (CSV imports use
# sys_get_temp_dir()), so no directory needs to be writable at runtime.
RUN chown -R root:www-data /var/www/html && chmod -R g+rX /var/www/html

EXPOSE 80
