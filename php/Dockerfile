FROM php:8.4-fpm-alpine
RUN docker-php-ext-install pdo_mysql
COPY spot.ini /usr/local/etc/php/conf.d/spot.ini
COPY zz-spot.conf /usr/local/etc/php-fpm.d/zz-spot.conf
