FROM php:8.4-apache

RUN docker-php-ext-install pdo_mysql

COPY docker/php.ini /usr/local/etc/php/conf.d/nodedeck.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY app /app

WORKDIR /app
ENV GAMES_DIR=/games
EXPOSE 80
CMD ["sh", "/app/bin/start-web.sh"]
