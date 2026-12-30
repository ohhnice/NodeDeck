<?php
declare(strict_types=1);

/** Stellt den Zustand für die Oberfläche zusammen und nimmt Aktionen entgegen. */
final class Panel
{
    private const DEMO_START_SECONDS = 4;
    private const AGENT_TIMEOUT = 20;

    public static function state(array $user): array
    {
        $servers = [];
        foreach (Db::all('SELECT s.*, g.demo FROM servers s JOIN games g ON g.id = s.game_id WHERE g.present = 1 ORDER BY s.id') as $row) {
            $servers[$row['game_id']][] = self::server($row);
        }
        $games = [];
        foreach (Db::all('SELECT * FROM games WHERE present = 1 ORDER BY sort, name') as $game) {
            $games[] = [
                'id' => $game['id'],
                'name' => $game['name'],
                'description' => $game['description'],
                'focus' => (int) $game['focus'],
                'cover' => Games::coverUrl($game['id']),
                'demo' => (bool) $game['demo'],
                'enabled' => (bool) $game['enabled'],
                'servers' => $servers[$game['id']] ?? [],
            ];
        }
        $host = Db::row('SELECT cpu, ram, ram_total, disk, disk_total, net FROM host WHERE updated_at > ?', [time() - self::AGENT_TIMEOUT]);
        return ['user' => $user['username'], 'games' => $games, 'host' => $host, 'power' => Power::state()];
    }

    private static function server(array $row): array
    {
        $demo = (bool) $row['demo'];
        $running = (bool) $row['running'];
        $uptime = $running && $row['started_at'] !== null ? max(0, time() - (int) $row['started_at']) : null;
        $status = match (true) {
            $row['action'] === 'stop' => 'stopping',
            $row['action'] !== null => 'starting',
            !$running => 'offline',
            $demo && $uptime < self::DEMO_START_SECONDS, !$row['healthy'] => 'starting',
            default => 'online',
        };
        $usage = [];
        foreach (['cpu', 'ram', 'disk', 'net'] as $key) {
            $value = $row[$key] === null ? null : (float) $row[$key];
            if ($key !== 'disk' && !$running) {
                $value = 0.0;
            } elseif ($demo && $key !== 'disk' && $value !== null) {
                $value *= random_int(950, 1050) / 1000;
            }
            $usage[$key] = $value;
        }
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'status' => $status,
            'players' => $row['players'] === null ? null : (int) $row['players'],
            'slots' => $row['slots'] === null ? null : (int) $row['slots'],
            'uptime' => $status === 'online' ? $uptime : null,
            'port' => json_decode($row['ports'], true)[0] ?? null,
            'error' => $row['error'],
            'usage' => $usage,
        ];
    }

    public static function action(int $id, string $action): void
    {
        $server = Db::row('SELECT s.id, g.demo, g.enabled FROM servers s JOIN games g ON g.id = s.game_id WHERE s.id = ? AND g.present = 1', [$id]);
        if (!$server) {
            throw new ApiError(404, 'Diesen Server gibt es nicht.');
        }
        if (!$server['enabled'] && $action !== 'stop') {
            throw new ApiError(409, 'Das Spiel ist in den Einstellungen ausgeschaltet.');
        }
        if ($server['demo']) {
            $start = $action !== 'stop';
            Db::run('UPDATE servers SET running = ?, started_at = ?, players = 0 WHERE id = ?', [(int) $start, $start ? time() : null, $id]);
            return;
        }
        if (!self::agentAlive()) {
            throw new ApiError(503, 'Der Agent ist nicht erreichbar. Läuft der Container „agent“?');
        }
        Db::run('UPDATE servers SET action = ?, error = NULL WHERE id = ?', [$action, $id]);
    }

    public static function enable(string $id, bool $enabled): void
    {
        $game = Db::row('SELECT id, demo FROM games WHERE id = ? AND present = 1', [$id]);
        if (!$game) {
            throw new ApiError(404, 'Dieses Spiel gibt es nicht.');
        }
        if (!$enabled && !$game['demo'] && Db::row('SELECT id FROM servers WHERE game_id = ? AND (running = 1 OR action IS NOT NULL)', [$id])) {
            throw new ApiError(409, 'Bitte stoppe zuerst die laufenden Server dieses Spiels.');
        }
        Db::run('UPDATE games SET enabled = ? WHERE id = ?', [(int) $enabled, $id]);
    }

    public static function enableDemo(bool $enabled): void
    {
        Db::run('UPDATE games SET enabled = ? WHERE demo = 1', [(int) $enabled]);
    }

    private static function agentAlive(): bool
    {
        return Db::row('SELECT id FROM host WHERE updated_at > ?', [time() - self::AGENT_TIMEOUT]) !== null;
    }
}
