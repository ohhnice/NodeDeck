FROM php:8.4-apache

# openssh-client: NodeDeck fährt den Gameserver-Rechner per SSH herunter (siehe README)
RUN apt-get update \
 && apt-get install -y --no-install-recommends openssh-client \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-install pdo_mysql

COPY docker/php.ini /usr/local/etc/php/conf.d/nodedeck.ini
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY app /app
# Die Vorlagen gehören ins Image, damit es auch ohne Repo-Ordner läuft (z. B. in Kubernetes).
# Docker Compose legt ./games darüber, Änderungen dort gelten dann ohne neuen Build.
COPY games /games

WORKDIR /app
ENV GAMES_DIR=/games
EXPOSE 80
CMD ["sh", "/app/bin/start-web.sh"]
