# NodeDeck

Panel zum Hosten von Gameservern. PHP 8.4, MariaDB und Docker.

## Starten

Voraussetzung: Linux-Host mit Docker und dem Compose-Plugin.

```sh
git clone https://github.com/ohhnice/NodeDeck.git
cd NodeDeck
./setup.sh
docker compose up -d --build
```

`setup.sh` erzeugt die Datei `.env` mit zufälligen Passwörtern und zeigt den Zugang für die erste Anmeldung. Das Panel läuft danach auf `http://SERVER-IP:8080`. Den Port änderst du mit `WEB_PORT` in der `.env`.

Ändere nach der ersten Anmeldung das Passwort unter **Einstellungen → Profil**.

## Ausprobieren

Die drei Beispielspiele sind simuliert. Einen echten Container startest du so:

1. **Einstellungen → Testserver** einschalten
2. **Spiele → Testserver → Start**
3. Die angezeigte Adresse öffnen (Port 28080)

## Aufbau

| Dienst | Aufgabe |
| --- | --- |
| `web` | Oberfläche und Anmeldung. Hat keinen Zugriff auf Docker. |
| `agent` | Startet und stoppt Gameserver, misst die Auslastung. Hat keinen offenen Port. |
| `db` | MariaDB, nur intern erreichbar. |

`web` trägt nur den Wunsch „starten“, „stoppen“ oder „neu starten“ in die Datenbank ein. Der Agent holt ihn dort ab. Welches Image gestartet wird, steht allein in den Vorlagen unter `games/`.

Die Gameserver laufen als eigene Container neben NodeDeck und laufen weiter, wenn du das Panel neu startest oder aktualisierst.

## Spiel hinzufügen

Lege einen Ordner `games/<id>/` mit `game.json` und einem Bild an und starte `web` neu: `docker compose restart web`.

```json
{
  "name": "Mein Spiel",
  "description": "Kurzer Text für das Titelbild.",
  "cover": "cover.webp",
  "focus": 40,
  "sort": 40,
  "docker": {
    "image": "anbieter/image:version",
    "ports": [{ "container": 27015, "protocol": "udp" }],
    "volumes": { "daten": "/data" },
    "env": { "MAX_PLAYERS": 16 },
    "memory_mb": 4096,
    "cpus": 2,
    "stop_timeout": 60
  },
  "servers": [{ "name": "Server 1", "slots": 16, "ports": [27015] }]
}
```

- `focus`: sichtbarer Bildausschnitt von 0 (oben) bis 100 (unten)
- `ports`: Die Ports eines Servers gehören in derselben Reihenfolge zu den Ports der Vorlage. Erlaubt sind 1024 bis 65535.
- `volumes`: Spielstände liegen in Docker-Volumes mit dem Namen `nodedeck-server-<nummer>-<name>`.
- `stop_timeout`: Sekunden, die das Spiel zum Speichern bekommt, bevor es beendet wird
- `servers` wird nur beim ersten Einlesen übernommen. Änderungen an `docker` gelten ab dem nächsten Start des Servers.

## Betrieb

```sh
# Aktualisieren
git pull && docker compose up -d --build

# Benutzer anlegen oder vergessenes Passwort zurücksetzen
docker compose exec web php bin/user.php NAME

# Protokolle ansehen
docker compose logs -f web agent

# Datenbank sichern
docker compose exec db sh -c 'mariadb-dump -unodedeck -p"$MARIADB_PASSWORD" nodedeck' > nodedeck.sql
```

## Fertiges Image

GitHub Actions baut bei jedem Push auf `main` das Image `ghcr.io/ohhnice/nodedeck` (Tags `main` und `sha-…`). Eine Version entsteht mit einem Git-Tag, zum Beispiel über **Releases → Draft a new release** mit dem Tag `v0.2.0`. Daraus wird das Image `ghcr.io/ohhnice/nodedeck:0.2.0`.

Die Vorlagen aus `games/` stecken im Image. Docker Compose legt den Ordner `./games` darüber, dort gelten Änderungen wie bisher nach `docker compose restart web`.

## Sicherheit

- Der Agent hat über den Docker-Socket praktisch Root-Rechte auf dem Host. Am besten läuft NodeDeck in einer eigenen VM.
- Jeder Benutzer darf alles. Verschiedene Rechte gibt es noch nicht.
- Das Panel selbst spricht nur HTTP. Mach es aus dem Internet nur über einen Reverse Proxy mit HTTPS erreichbar, der `X-Forwarded-Proto` setzt.
- Die `.env` enthält Passwörter und gehört nicht ins Repo. Sie ist in der `.gitignore` eingetragen.
