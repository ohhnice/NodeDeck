#!/bin/sh
# Legt die Datei .env mit zufälligen Passwörtern an. Eine vorhandene .env bleibt unverändert.
set -eu
cd "$(dirname "$0")"
if [ -e .env ]; then
  echo ".env ist schon vorhanden, es wurde nichts geändert."
  exit 0
fi
zufall() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }
admin=$(zufall 8)
umask 077
cat > .env <<EOF
WEB_PORT=8080
DB_PASSWORD=$(zufall 24)
# Gilt nur für den allerersten Start. Danach das Passwort im Panel ändern.
ADMIN_USER=admin
ADMIN_PASSWORD=$admin
EOF
echo "Fertig. Zugang für die erste Anmeldung:"
echo "  Benutzername: admin"
echo "  Passwort:     $admin"
echo "Jetzt starten mit: docker compose up -d --build"
