<?php
declare(strict_types=1);

/**
 * Führt die im Panel gewünschten Aktionen aus und schreibt Messwerte in die Datenbank.
 * Das Panel kann nur "start", "stop" und "restart" je Server wünschen. Was gestartet
 * wird, bestimmt allein die Vorlage unter games/.
 */
final class Agent
{
    private const INTERVAL = 2.5;
    private const LABEL = 'nodedeck.server';

    /** @var array<int, resource> laufende Aufträge je Server */
    private array $jobs = [];
    private array $lastStats = [];
    private ?array $lastCpu = null;

    public function run(): never
    {
        $next = 0.0;
        while (true) {
            try {
                $this->jobs();
                if (microtime(true) >= $next) {
                    $next = microtime(true) + self::INTERVAL;
                    $this->observe();
                }
            } catch (PDOException $e) {
                self::log('Datenbank: ' . $e->getMessage());
                Db::reset();
                sleep(3);
            } catch (Throwable $e) {
                self::log($e->getMessage());
                sleep(3);
            }
            usleep(400_000);
        }
    }

    /** Jeder Auftrag läuft in einem eigenen Prozess, damit ein langer Download nichts blockiert. */
    private function jobs(): void
    {
        foreach ($this->jobs as $id => $process) {
            if (!proc_get_status($process)['running']) {
                proc_close($process);
                unset($this->jobs[$id]);
            }
        }
        foreach (Db::all('SELECT s.id, s.action FROM servers s JOIN games g ON g.id = s.game_id WHERE s.action IS NOT NULL AND g.demo = 0') as $row) {
            if (!isset($this->jobs[$row['id']])) {
                $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/agent.php', (string) $row['id'], $row['action']], [1 => STDOUT, 2 => STDERR], $pipes);
                if ($process === false) {
                    throw new RuntimeException('Auftrag konnte nicht gestartet werden.');
                }
                $this->jobs[$row['id']] = $process;
            }
        }
    }

    public static function job(int $id, string $action): void
    {
        $error = null;
        self::log("Server $id: $action");
        try {
            $server = Db::row('SELECT * FROM servers WHERE id = ?', [$id]) ?? throw new RuntimeException('Server fehlt.');
            $template = Games::get($server['game_id'])['docker'] ?? null;
            if ($action !== 'start') {
                self::stop($id, (int) ($template['stop_timeout'] ?? 30));
            }
            if ($action !== 'stop') {
                if ($template === null) {
                    throw new RuntimeException('Für dieses Spiel gibt es keine Docker-Vorlage.');
                }
                self::start($server, $template);
            }
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            self::log("Server $id: $error");
        }
        try {
            $state = Docker::inspect(self::name($id))['State'] ?? null;
        } catch (DockerError) {
            $state = null;
        }
        $running = $state['Running'] ?? false;
        // Nur abschließen, wenn inzwischen nichts anderes gewünscht wurde
        Db::run(
            'UPDATE servers SET action = NULL, error = ?, running = ?, healthy = ?, started_at = ? WHERE id = ? AND action = ?',
            [$error, (int) $running, (int) self::healthy($state), $running ? strtotime($state['StartedAt']) : null, $id, $action]
        );
    }

    private static function start(array $server, array $template): void
    {
        $name = self::name((int) $server['id']);
        $config = self::config($server, $template);
        $hash = hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
        $config['Labels']['nodedeck.config'] = $hash;

        $container = self::own($name, (int) $server['id']);
        if ($container && ($container['Config']['Labels']['nodedeck.config'] ?? '') !== $hash) {
            // Vorlage hat sich geändert: Container neu anlegen, die Daten bleiben im Volume
            self::stop((int) $server['id'], (int) ($template['stop_timeout'] ?? 30));
            Docker::need('DELETE', "/containers/$name", null, 60);
            $container = null;
        }
        if (!$container) {
            Docker::ensureImage($template['image']);
            Docker::need('POST', "/containers/create?name=$name", $config, 60);
        }
        Docker::need('POST', "/containers/$name/start", null, 60, [304]);
    }

    private static function stop(int $id, int $timeout): void
    {
        $name = self::name($id);
        if (self::own($name, $id)) {
            Docker::need('POST', "/containers/$name/stop?t=$timeout", null, $timeout + 30, [304]);
        }
    }

    /** Fasst nur Container an, die NodeDeck selbst angelegt hat. */
    private static function own(string $name, int $id): ?array
    {
        $container = Docker::inspect($name);
        if ($container && ($container['Config']['Labels'][self::LABEL] ?? '') !== (string) $id) {
            throw new RuntimeException("Ein fremder Container heißt bereits $name.");
        }
        return $container;
    }

    private static function config(array $server, array $template): array
    {
        $exposed = $bindings = $mounts = [];
        $ports = json_decode($server['ports'], true);
        foreach ($template['ports'] ?? [] as $i => $port) {
            $public = $ports[$i] ?? null;
            if (!is_int($public) || $public < 1024 || $public > 65535) {
                throw new RuntimeException('Für diesen Server fehlt ein gültiger Port (1024 bis 65535).');
            }
            $key = $port['container'] . '/' . ($port['protocol'] ?? 'tcp');
            $exposed[$key] = new stdClass();
            $bindings[$key] = [['HostPort' => (string) $public]];
        }
        foreach ($template['volumes'] ?? [] as $volume => $target) {
            $mounts[] = ['Type' => 'volume', 'Source' => self::name((int) $server['id']) . "-$volume", 'Target' => $target];
        }
        $env = [];
        foreach ($template['env'] ?? [] as $key => $value) {
            $env[] = "$key=$value";
        }
        $config = [
            'Image' => $template['image'],
            'Env' => $env,
            'Labels' => [self::LABEL => (string) $server['id']],
            'ExposedPorts' => $exposed ?: new stdClass(),
            'HostConfig' => [
                'PortBindings' => $bindings ?: new stdClass(),
                'Mounts' => $mounts,
                'Memory' => (int) ($template['memory_mb'] ?? 2048) * 1024 * 1024,
                'NanoCpus' => (int) round((float) ($template['cpus'] ?? 2) * 1e9),
                'PidsLimit' => 2048,
                'SecurityOpt' => ['no-new-privileges'],
                'RestartPolicy' => ['Name' => 'unless-stopped'],
                'LogConfig' => ['Type' => 'json-file', 'Config' => ['max-size' => '10m', 'max-file' => '3']],
            ],
        ];
        if (isset($template['command'])) {
            $config['Cmd'] = $template['command'];
        }
        return $config;
    }

    private function observe(): void
    {
        $filter = rawurlencode(json_encode(['label' => [self::LABEL]]));
        $found = [];
        foreach (Docker::need('GET', "/containers/json?all=1&filters=$filter") as $container) {
            $found[(int) $container['Labels'][self::LABEL]] = $container['Id'];
        }
        $netTotal = 0.0;
        $stats = [];
        foreach (Db::all('SELECT s.id FROM servers s JOIN games g ON g.id = s.game_id WHERE g.demo = 0') as ['id' => $id]) {
            $container = isset($found[$id]) ? Docker::inspect($found[$id]) : null;
            $state = $container['State'] ?? null;
            if (!($state['Running'] ?? false)) {
                Db::run('UPDATE servers SET running = 0, started_at = NULL WHERE id = ? AND action IS NULL', [$id]);
                $code = $state['ExitCode'] ?? 0;
                // 137 und 143 sind normale Folgen eines Stopps
                if ($state && !in_array($code, [0, 137, 143], true) && $state['Status'] === 'exited') {
                    Db::run('UPDATE servers SET error = COALESCE(error, ?) WHERE id = ? AND action IS NULL', ["Der Server hat sich beendet (Code $code).", $id]);
                }
                continue;
            }
            if ($state['Restarting'] ?? false) {
                Db::run('UPDATE servers SET running = 1, healthy = 0, error = ? WHERE id = ? AND action IS NULL', ['Der Server stürzt beim Start immer wieder ab.', $id]);
                continue;
            }
            $stats[$id] = self::sample($found[$id]);
            [$cpu, $net] = self::rates($this->lastStats[$id] ?? null, $stats[$id]);
            $netTotal += $net;
            Db::run('UPDATE servers SET cpu = ?, ram = ?, net = ? WHERE id = ?', [$cpu, $stats[$id]['ram'], $net, $id]);
            Db::run(
                'UPDATE servers SET running = 1, healthy = ?, started_at = ?, error = NULL WHERE id = ? AND action IS NULL',
                [(int) self::healthy($state), strtotime($state['StartedAt']), $id]
            );
        }
        $this->lastStats = $stats;
        $this->host($netTotal);
    }

    private static function sample(string $container): array
    {
        $data = Docker::need('GET', "/containers/$container/stats?stream=false&one-shot=true");
        $memory = $data['memory_stats'] ?? [];
        // Der Dateicache zählt nicht als belegter Speicher
        $cache = $memory['stats']['inactive_file'] ?? $memory['stats']['total_inactive_file'] ?? 0;
        $bytes = 0;
        foreach ($data['networks'] ?? [] as $network) {
            $bytes += $network['rx_bytes'] + $network['tx_bytes'];
        }
        return [
            'time' => microtime(true),
            'cpu' => $data['cpu_stats']['cpu_usage']['total_usage'] ?? 0,
            'system' => $data['cpu_stats']['system_cpu_usage'] ?? 0,
            'ram' => max(0, ($memory['usage'] ?? 0) - $cache) / 1024 ** 3,
            'bytes' => $bytes,
        ];
    }

    /** @return array{0: float, 1: float} CPU in Prozent des ganzen Hosts, Netzwerk in Mbit/s */
    private static function rates(?array $old, array $new): array
    {
        if (!$old || $new['system'] <= $old['system'] || $new['cpu'] < $old['cpu'] || $new['bytes'] < $old['bytes']) {
            return [0.0, 0.0];
        }
        return [
            100 * ($new['cpu'] - $old['cpu']) / ($new['system'] - $old['system']),
            8 * ($new['bytes'] - $old['bytes']) / 1e6 / ($new['time'] - $old['time']),
        ];
    }

    /** Diese Dateien zeigen auch im Container die Werte des Hosts. */
    private function host(float $net): void
    {
        $fields = array_map('floatval', array_slice(preg_split('/\s+/', (string) fgets(fopen('/proc/stat', 'r'))), 1, 8));
        $now = ['idle' => $fields[3] + $fields[4], 'total' => array_sum($fields)];
        $total = $this->lastCpu ? $now['total'] - $this->lastCpu['total'] : 0;
        $cpu = $total > 0 ? 100 * (1 - ($now['idle'] - $this->lastCpu['idle']) / $total) : 0.0;
        $this->lastCpu = $now;

        preg_match_all('/^(MemTotal|MemAvailable):\s+(\d+)/m', (string) file_get_contents('/proc/meminfo'), $m);
        $memory = array_combine($m[1], array_map(static fn(string $kb): float => (int) $kb / 1024 ** 2, $m[2]));
        $disk = disk_total_space('/') / 1e9;
        Db::run(
            'REPLACE INTO host (id, cpu, ram, ram_total, disk, disk_total, net, updated_at) VALUES (1, ?, ?, ?, ?, ?, ?, ?)',
            [max(0, min(100, $cpu)), $memory['MemTotal'] - $memory['MemAvailable'], $memory['MemTotal'], $disk - disk_free_space('/') / 1e9, $disk, $net, time()]
        );
    }

    private static function healthy(?array $state): bool
    {
        return ($state['Health']['Status'] ?? 'healthy') !== 'starting';
    }

    private static function name(int $id): string
    {
        return "nodedeck-server-$id";
    }

    private static function log(string $message): void
    {
        fwrite(STDERR, date('Y-m-d H:i:s') . " $message\n");
    }
}
