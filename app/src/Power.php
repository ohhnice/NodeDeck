<?php
declare(strict_types=1);

/**
 * Schaltet den Gameserver-Rechner aus und wieder ein.
 *
 * Aus: NodeDeck meldet sich per SSH an und fährt den Rechner herunter. Dafür legt es ein
 * eigenes Schlüsselpaar an und merkt sich den Host-Schlüssel des Rechners beim ersten Kontakt.
 * Ein: NodeDeck ruft einen Webhook auf, zum Beispiel eine Home-Assistant-Automation, die
 * die Steckdose des Rechners einschaltet.
 */
final class Power
{
    /** Sekunden zwischen zwei Prüfungen, ob der Rechner erreichbar ist */
    private const PROBE_EVERY = 5;
    private const PROBE_TIMEOUT = 0.6;
    /** So lange zeigt das Panel höchstens „Startet“ bzw. „Fährt herunter“ */
    private const PENDING = 300;
    private const REMOTE_COMMAND = 'sudo -n /usr/bin/systemctl poweroff';

    public static function state(): array
    {
        $p = self::row();
        if (!self::configured($p)) {
            return ['status' => 'unset'] + self::details($p);
        }
        $online = self::online($p);
        $age = time() - (int) $p['action_at'];
        $status = $online ? 'online' : 'offline';
        if ($p['action'] === 'stop' && $online) {
            if ($age < self::PENDING) {
                $status = 'stopping';
            } else {
                self::finish('Der Rechner ist nach 5 Minuten immer noch erreichbar. Ist er wirklich heruntergefahren?');
            }
        } elseif ($p['action'] === 'start' && !$online) {
            if ($age < self::PENDING) {
                $status = 'starting';
            } else {
                self::finish('Der Rechner ist nach 5 Minuten nicht erreichbar. Hat Home Assistant die Steckdose eingeschaltet, und steht im BIOS „Nach Stromausfall einschalten“?');
            }
        } elseif ($p['action'] !== null) {
            // Ziel erreicht
            self::finish(null);
        }
        return ['status' => $status] + self::details(self::row());
    }

    public static function save(array $input): void
    {
        $host = trim(is_string($input['host'] ?? null) ? $input['host'] : '');
        $user = trim(is_string($input['user'] ?? null) ? $input['user'] : '');
        $webhook = trim(is_string($input['webhook'] ?? null) ? $input['webhook'] : '');
        $port = $input['port'] ?? 22;
        if ($host !== '' && (strlen($host) > 253 || !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host))) {
            throw new ApiError(422, 'Der Rechner braucht einen Namen oder eine IPv4-Adresse, z. B. 192.168.178.92.');
        }
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new ApiError(422, 'Der SSH-Port muss zwischen 1 und 65535 liegen.');
        }
        if ($user !== '' && !preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $user)) {
            throw new ApiError(422, 'Der Benutzername darf nur Kleinbuchstaben, Ziffern, _ und - enthalten.');
        }
        if ($webhook !== '' && (strlen($webhook) > 500 || !filter_var($webhook, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $webhook))) {
            throw new ApiError(422, 'Die Webhook-Adresse muss mit http:// oder https:// beginnen.');
        }
        $old = self::row();
        $moved = $old['host'] !== $host || (int) $old['port'] !== $port;
        Db::run(
            'UPDATE power SET host = ?, port = ?, ssh_user = ?, webhook = ?, error = NULL' .
            ($moved ? ', host_key = NULL, action = NULL, online = NULL, checked_at = NULL' : '') . ' WHERE id = 1',
            [$host, $port, $user, $webhook]
        );
    }

    public static function shutdown(): void
    {
        $p = self::row();
        if (!self::configured($p)) {
            throw new ApiError(409, 'Richte den Rechner zuerst in den Einstellungen ein.');
        }
        if (!self::online($p, true)) {
            throw new ApiError(409, 'Der Rechner ist nicht erreichbar, vermutlich ist er schon aus.');
        }
        $key = self::key();
        $hostKey = $p['host_key'] ?? self::trustHost($p);
        $dir = self::tempDir();
        try {
            file_put_contents("$dir/key", $key['private']);
            chmod("$dir/key", 0600);
            file_put_contents("$dir/known_hosts", $hostKey . "\n");
            [$code, , $err] = self::run([
                'ssh', '-F', '/dev/null', '-i', "$dir/key",
                '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=5',
                '-o', 'StrictHostKeyChecking=yes', '-o', "UserKnownHostsFile=$dir/known_hosts",
                '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'LogLevel=ERROR',
                '-p', (string) $p['port'], '-l', $p['ssh_user'], $p['host'], self::REMOTE_COMMAND,
            ], 20, $dir);
        } finally {
            self::removeDir($dir);
        }
        // Beendet der Rechner die Verbindung beim Herunterfahren selbst, ist das auch ein Erfolg
        if ($code !== 0 && !($code === 255 && preg_match('/closed by remote host|connection reset|broken pipe/i', $err))) {
            throw new ApiError(502, self::explain($code, $err));
        }
        Db::run('UPDATE power SET action = ?, action_at = ?, error = NULL WHERE id = 1', ['stop', time()]);
    }

    public static function start(): void
    {
        $p = self::row();
        if ($p['webhook'] === '') {
            throw new ApiError(409, 'Trag zuerst in den Einstellungen die Webhook-Adresse ein.');
        }
        if (self::configured($p) && self::online($p, true)) {
            throw new ApiError(409, 'Der Rechner läuft schon.');
        }
        $curl = curl_init($p['webhook']);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '{"source":"nodedeck","action":"start"}',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $ok = curl_exec($curl) !== false;
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        if (!$ok) {
            throw new ApiError(502, 'Der Webhook ist nicht erreichbar: ' . mb_substr($error, 0, 200));
        }
        if ($status < 200 || $status >= 300) {
            throw new ApiError(502, "Der Webhook antwortet mit Fehler $status. Stimmt die Adresse?");
        }
        Db::run('UPDATE power SET action = ?, action_at = ?, error = NULL WHERE id = 1', ['start', time()]);
    }

    /** Nach einer Neuinstallation des Rechners: Schlüssel beim nächsten Herunterfahren neu übernehmen. */
    public static function forgetHostKey(): void
    {
        Db::run('UPDATE power SET host_key = NULL, error = NULL WHERE id = 1');
    }

    private static function row(): array
    {
        return Db::row('SELECT * FROM power WHERE id = 1') ?? throw new RuntimeException('Die Tabelle power ist leer.');
    }

    private static function configured(array $p): bool
    {
        return $p['host'] !== '' && $p['ssh_user'] !== '';
    }

    private static function details(array $p): array
    {
        try {
            $key = self::key();
        } catch (Throwable $e) {
            // Ohne ssh-keygen im Image soll wenigstens der Rest des Panels laufen
            error_log((string) $e);
            $key = null;
        }
        return [
            'host' => $p['host'],
            'port' => (int) $p['port'],
            'user' => $p['ssh_user'],
            'webhook' => $p['webhook'],
            'authorized' => $key ? 'command="' . self::REMOTE_COMMAND . '",restrict ' . $key['public'] : null,
            'fingerprint' => $p['host_key'] ? self::fingerprint($p['host_key']) : null,
            'error' => $p['error'],
        ];
    }

    private static function finish(?string $error): void
    {
        Db::run('UPDATE power SET action = NULL, action_at = NULL, error = ? WHERE id = 1 AND action IS NOT NULL', [$error]);
    }

    /** Prüft höchstens alle paar Sekunden, ob der SSH-Port antwortet. */
    private static function online(array $p, bool $fresh = false): bool
    {
        if (!$fresh && $p['checked_at'] !== null && microtime(true) - (float) $p['checked_at'] < self::PROBE_EVERY) {
            return (bool) $p['online'];
        }
        $socket = @stream_socket_client("tcp://{$p['host']}:{$p['port']}", $code, $message, self::PROBE_TIMEOUT);
        $online = $socket !== false;
        if ($socket) {
            fclose($socket);
        }
        Db::run('UPDATE power SET online = ?, checked_at = ? WHERE id = 1', [(int) $online, microtime(true)]);
        return $online;
    }

    /** @return array{private: string, public: string}|null Das eigene Schlüsselpaar, beim ersten Aufruf neu erzeugt */
    private static function key(): ?array
    {
        $row = Db::row('SELECT private_key, public_key FROM power WHERE id = 1');
        if ($row['private_key'] !== null) {
            return ['private' => $row['private_key'], 'public' => $row['public_key']];
        }
        $dir = self::tempDir();
        try {
            [$code, , $err] = self::run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'nodedeck', '-f', "$dir/key"], 15, $dir);
            if ($code !== 0) {
                error_log('ssh-keygen: ' . $err);
                return null;
            }
            $private = (string) file_get_contents("$dir/key");
            $public = trim((string) file_get_contents("$dir/key.pub"));
        } finally {
            self::removeDir($dir);
        }
        // Laufen zwei Anfragen gleichzeitig, gewinnt die erste
        Db::run('UPDATE power SET private_key = ?, public_key = ? WHERE id = 1 AND private_key IS NULL', [$private, $public]);
        $row = Db::row('SELECT private_key, public_key FROM power WHERE id = 1');
        return ['private' => $row['private_key'], 'public' => $row['public_key']];
    }

    /** Holt den Host-Schlüssel beim ersten Kontakt und merkt ihn sich. */
    private static function trustHost(array $p): string
    {
        [$code, $out] = self::run(['ssh-keyscan', '-T', '5', '-t', 'ed25519', '-p', (string) $p['port'], $p['host']], 15);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), static fn(string $l): bool => $l !== '' && $l[0] !== '#'));
        if ($code !== 0 || !$lines) {
            throw new ApiError(502, 'Der Rechner antwortet nicht per SSH, oder er hat keinen ed25519-Schlüssel.');
        }
        $hostKey = $lines[0];
        Db::run('UPDATE power SET host_key = ? WHERE id = 1', [$hostKey]);
        return $hostKey;
    }

    private static function fingerprint(string $hostKey): string
    {
        $parts = preg_split('/\s+/', $hostKey);
        $blob = base64_decode($parts[2] ?? '', true);
        return $blob === false ? '–' : 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /** Exit-Code 255 kommt von ssh selbst, alles andere vom Befehl auf dem Rechner. */
    private static function explain(int $code, string $err): string
    {
        $detail = mb_substr(trim($err) ?: "Exit-Code $code", 0, 300);
        if ($code !== 255) {
            return str_contains($err, 'password is required') || str_contains($err, 'a terminal is required')
                ? 'Die Anmeldung klappt, aber sudo verlangt ein Passwort. Siehe README, Abschnitt Gameserver-Rechner.'
                : 'Die Anmeldung klappt, aber das Herunterfahren ist fehlgeschlagen: ' . $detail;
        }
        return match (true) {
            str_contains($err, 'REMOTE HOST IDENTIFICATION HAS CHANGED') =>
                'Der Host-Schlüssel des Rechners hat sich geändert. Wurde er neu installiert, setze ihn in den Einstellungen zurück.',
            str_contains($err, 'Permission denied (') =>
                'Anmeldung abgelehnt. Steht der Schlüssel aus den Einstellungen in ~/.ssh/authorized_keys des Benutzers?',
            preg_match('/timed out|No route to host|Connection refused/i', $err) === 1 =>
                'Der Rechner antwortet nicht per SSH.',
            default => 'SSH: ' . $detail,
        };
    }

    /** @return array{0: int, 1: string, 2: string} Exit-Code, Ausgabe, Fehlerausgabe */
    private static function run(array $command, int $timeout, ?string $home = null): array
    {
        $env = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin', 'HOME' => $home ?? sys_get_temp_dir()];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if ($process === false) {
            throw new RuntimeException('Konnte ' . $command[0] . ' nicht starten.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = null;
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                proc_terminate($process, 9);
                $err .= "\nZeitüberschreitung nach {$timeout} s (timed out)";
                break;
            }
            if (stream_select($read, $write, $except, 0, (int) min(200_000, $left * 1e6)) > 0) {
                foreach ($read as $pipe) {
                    $chunk = (string) fread($pipe, 8192);
                    $pipe === $pipes[1] ? $out .= $chunk : $err .= $chunk;
                }
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return [$code, $out, $err];
    }

    private static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/nodedeck-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException("Konnte $dir nicht anlegen.");
        }
        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $file = "$dir/$name";
            is_dir($file) && !is_link($file) ? self::removeDir($file) : unlink($file);
        }
        rmdir($dir);
    }
}
