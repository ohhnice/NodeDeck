<?php
declare(strict_types=1);

/** Liest die Spiele aus dem Ordner games/. Ein Unterordner mit game.json ist ein Spiel. */
final class Games
{
    private const COVERS = ['webp' => 'image/webp', 'svg' => 'image/svg+xml', 'jpg' => 'image/jpeg', 'png' => 'image/png'];

    private static function dir(): string
    {
        return getenv('GAMES_DIR') ?: '/games';
    }

    public static function get(string $id): ?array
    {
        if (!preg_match('/^[a-z0-9-]{1,40}$/', $id)) {
            return null;
        }
        $file = self::dir() . "/$id/game.json";
        if (!is_file($file)) {
            return null;
        }
        try {
            $game = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("games/$id/game.json ist kein gültiges JSON: " . $e->getMessage());
        }
        if (!is_array($game) || !isset($game['name'])) {
            throw new RuntimeException("games/$id/game.json braucht mindestens einen \"name\".");
        }
        return $game;
    }

    /** @return array<string, array> */
    public static function all(): array
    {
        $games = [];
        foreach (glob(self::dir() . '/*/game.json') ?: [] as $file) {
            $id = basename(dirname($file));
            $game = self::get($id);
            if ($game === null) {
                throw new RuntimeException("Ordnername games/$id: erlaubt sind nur a-z, 0-9 und Bindestrich.");
            }
            $games[$id] = $game;
        }
        return $games;
    }

    /** @return array{path: string, type: string}|null */
    public static function cover(string $id): ?array
    {
        $name = self::get($id)['cover'] ?? '';
        $type = self::COVERS[pathinfo($name, PATHINFO_EXTENSION)] ?? null;
        $path = self::dir() . "/$id/" . basename($name);
        return $type !== null && is_file($path) ? ['path' => $path, 'type' => $type] : null;
    }

    public static function coverUrl(string $id): ?string
    {
        $cover = self::cover($id);
        return $cover ? "/cover/$id?v=" . filemtime($cover['path']) : null;
    }

    /** Übernimmt neue und geänderte Spiele in die Datenbank. */
    public static function sync(): void
    {
        Db::run('UPDATE games SET present = 0');
        foreach (self::all() as $id => $game) {
            $demo = (int) ($game['demo'] ?? false);
            $known = Db::row('SELECT id FROM games WHERE id = ?', [$id]);
            $values = [$game['name'], $game['description'] ?? '', (int) ($game['focus'] ?? 50), $demo, (int) ($game['sort'] ?? 100)];
            if ($known) {
                Db::run('UPDATE games SET name = ?, description = ?, focus = ?, demo = ?, sort = ?, present = 1 WHERE id = ?', [...$values, $id]);
                continue;
            }
            Db::run(
                'INSERT INTO games (name, description, focus, demo, sort, id, enabled, present) VALUES (?, ?, ?, ?, ?, ?, ?, 1)',
                [...$values, $id, (int) ($game['enabled'] ?? true)]
            );
            foreach ($game['servers'] ?? [] as $server) {
                $running = $demo && ($server['running'] ?? false);
                Db::run(
                    'INSERT INTO servers (game_id, name, slots, players, ports, running, started_at, cpu, ram, disk, net) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id, $server['name'], $server['slots'] ?? null, $demo ? $server['players'] ?? 0 : null,
                        json_encode($server['ports'] ?? []), (int) $running,
                        $running ? time() - 60 * ($server['minutes'] ?? 0) : null,
                        $server['cpu'] ?? null, $server['ram'] ?? null, $server['disk'] ?? null, $server['net'] ?? null,
                    ]
                );
            }
        }
    }
}
