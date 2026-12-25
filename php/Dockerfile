FROM php:8.4-fpm-alpine
RUN docker-php-ext-install pdo_mysql
COPY spot.ini /usr/local/etc/php/conf.d/spot.ini
COPY zz-spot.conf /usr/local/etc/php-fpm.d/zz-spot.conf
# dossier du volume « medias » : à sa création, Docker reprend ces droits (PHP y écrit)
RUN mkdir -p /medias/animations /medias/accueil && chown -R www-data:www-data /medias
