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

## Gameserver-Rechner ein- und ausschalten

Unter **Übersicht → Gameserver-Rechner** fährst du den Rechner mit den Gameservern herunter und startest ihn wieder.

- **Herunterfahren:** NodeDeck meldet sich per SSH an und führt `sudo -n /usr/bin/systemctl poweroff` aus. Das Schlüsselpaar dafür legt NodeDeck selbst an. Den Host-Schlüssel des Rechners übernimmt es beim ersten Herunterfahren und prüft ihn danach jedes Mal.
- **Starten:** NodeDeck ruft per POST einen Webhook auf, zum Beispiel eine Home-Assistant-Automation, die die Steckdose des Rechners einschaltet. Im BIOS muss dafür „Nach Stromausfall einschalten“ aktiv sein (je nach Board „Restore on AC Power Loss“, „AC Back“ oder „Power On after Power Fail“ → **Power On**).
- **Status:** NodeDeck prüft alle 5 Sekunden, ob der SSH-Port antwortet.

### 1. Rechner vorbereiten (Linux)

Ein eigener Benutzer, der nur herunterfahren darf:

```sh
sudo useradd -m -s /bin/sh nodedeck
# Kein Passwort, aber auch nicht gesperrt, sonst lehnt sshd je nach Einstellung ab
sudo usermod -p '*' nodedeck
echo 'nodedeck ALL=(root) NOPASSWD: /usr/bin/systemctl poweroff' | sudo tee /etc/sudoers.d/nodedeck
sudo chmod 440 /etc/sudoers.d/nodedeck
sudo visudo -cf /etc/sudoers.d/nodedeck
sudo -u nodedeck mkdir -m 700 /home/nodedeck/.ssh
```

Dann in NodeDeck unter **Einstellungen → Gameserver-Rechner** Rechner, Port und Benutzer eintragen, speichern und die Zeile unter „Schlüssel für den Rechner“ kopieren. Sie kommt in `/home/nodedeck/.ssh/authorized_keys`:

```sh
sudo -u nodedeck nano /home/nodedeck/.ssh/authorized_keys
sudo chmod 600 /home/nodedeck/.ssh/authorized_keys
```

Die Zeile beginnt mit `command="…",restrict`. Damit führt der Schlüssel nur das Herunterfahren aus, auch wenn jemand anderes ihn benutzt.

### 2. Home Assistant

Die Steckdose (zum Beispiel FRITZ!DECT über die Integration „AVM FRITZ!SmartHome“) braucht zwei Automationen. `switch.gameserver` und `sensor.gameserver_leistung` durch die eigenen Entitäten ersetzen. Die Leistungsgrenze von 10 W passt, wenn der Rechner ausgeschaltet nur wenige Watt zieht. In Home Assistant beim Verlauf der Leistung nachsehen.

**Starten per Webhook.** Ist die Steckdose noch an, der Rechner aber aus, schaltet sie kurz aus und wieder ein. Läuft der Rechner (hoher Verbrauch), passiert nichts.

```yaml
alias: NodeDeck – Gameserver-Rechner starten
triggers:
  - trigger: webhook
    webhook_id: nodedeck-start-HIER-EINE-ZUFAELLIGE-ID
    allowed_methods: [POST]
    local_only: true
actions:
  - if:
      - condition: state
        entity_id: switch.gameserver
        state: "on"
      - condition: numeric_state
        entity_id: sensor.gameserver_leistung
        below: 10
    then:
      - action: switch.turn_off
        target:
          entity_id: switch.gameserver
      - delay: "00:00:10"
  - action: switch.turn_on
    target:
      entity_id: switch.gameserver
mode: single
```

**Steckdose nach dem Herunterfahren aus.** Erst dann führt das nächste Einschalten zum Booten.

```yaml
alias: Gameserver-Rechner – Steckdose nach dem Herunterfahren aus
triggers:
  - trigger: numeric_state
    entity_id: sensor.gameserver_leistung
    below: 10
    for: "00:02:00"
conditions:
  - condition: state
    entity_id: switch.gameserver
    state: "on"
actions:
  - action: switch.turn_off
    target:
      entity_id: switch.gameserver
mode: single
```

Als Webhook in NodeDeck eintragen: `http://HOME-ASSISTANT:8123/api/webhook/nodedeck-start-HIER-EINE-ZUFAELLIGE-ID`. Die ID wirkt wie ein Passwort, deshalb eine zufällige nehmen (Home Assistant schlägt beim Anlegen des Auslösers eine vor). Mit `local_only: true` nimmt Home Assistant den Aufruf nur aus dem lokalen Netz an.

### Hinweise

- Der private Schlüssel liegt in der Datenbank und damit auch in jedem Datenbank-Backup.
- Wurde der Rechner neu installiert, meldet NodeDeck einen geänderten Host-Schlüssel. Dann unter **Einstellungen → Gameserver-Rechner → Host-Schlüssel → Zurücksetzen**.
- Jeder angemeldete Benutzer kann den Rechner herunterfahren und die Einstellungen ändern.

## Fertiges Image

GitHub Actions baut bei jedem Push auf `main` das Image `ghcr.io/ohhnice/nodedeck` (Tags `main` und `sha-…`). Eine Version entsteht mit einem Git-Tag, zum Beispiel über **Releases → Draft a new release** mit dem Tag `v0.2.0`. Daraus wird das Image `ghcr.io/ohhnice/nodedeck:0.2.0`.

Die Vorlagen aus `games/` stecken im Image. Docker Compose legt den Ordner `./games` darüber, dort gelten Änderungen wie bisher nach `docker compose restart web`.

## Sicherheit

- Der Agent hat über den Docker-Socket praktisch Root-Rechte auf dem Host. Am besten läuft NodeDeck in einer eigenen VM.
- Jeder Benutzer darf alles. Verschiedene Rechte gibt es noch nicht.
- Das Panel selbst spricht nur HTTP. Mach es aus dem Internet nur über einen Reverse Proxy mit HTTPS erreichbar, der `X-Forwarded-Proto` setzt.
- Die `.env` enthält Passwörter und gehört nicht ins Repo. Sie ist in der `.gitignore` eingetragen.
