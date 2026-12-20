# Local development / CI image: Apache + PHP 8.3 (pdo_sqlite, mbstring, curl, fileinfo are built in).
FROM php:8.3-apache

RUN a2enmod rewrite headers \
 && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
 && mkdir /data && chown www-data:www-data /data

ENV LITEBASE_DATA_DIR=/data
COPY src/ /var/www/html/
RUN chown -R www-data:www-data /var/www/html
