<?php
declare(strict_types=1);

final class Api
{
    public static function handle(string $method, string $path): never
    {
        try {
            self::send(200, self::route($method, $path));
        } catch (ApiError $e) {
            self::send($e->status, ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log((string) $e);
            self::send(500, ['error' => 'Da ist etwas schiefgelaufen. Details stehen im Protokoll des Panels.']);
        }
    }

    private static function route(string $method, string $path): array
    {
        // Fremde Seiten können diesen Kopf nicht mitsenden, das verhindert untergeschobene Aufrufe
        if ($method !== 'GET' && ($_SERVER['HTTP_X_NODEDECK'] ?? '') !== '1') {
            throw new ApiError(403, 'Aufruf abgelehnt.');
        }
        Auth::startSession();

        if ("$method $path" === 'POST login') {
            $input = self::input();
            $error = Auth::login(self::text($input, 'username'), self::text($input, 'password'));
            if ($error !== null) {
                throw new ApiError(401, $error);
            }
        }
        $user = Auth::user() ?? throw new ApiError(401, 'Bitte melde dich an.');

        if ("$method $path" === 'POST logout') {
            Auth::logout();
            return [];
        }
        if ("$method $path" === 'POST password') {
            $input = self::input();
            $error = Auth::changePassword($user, self::text($input, 'current'), self::text($input, 'new'));
            if ($error !== null) {
                throw new ApiError(422, $error);
            }
        }
        // Sperre lösen, damit parallele Abfragen nicht aufeinander warten
        session_write_close();

        if ($method === 'POST') {
            if (preg_match('#^servers/(\d{1,9})/(start|stop|restart)$#', $path, $m)) {
                Panel::action((int) $m[1], $m[2]);
            } elseif (preg_match('#^games/([a-z0-9-]{1,40})$#', $path, $m)) {
                Panel::enable($m[1], (self::input()['enabled'] ?? null) === true);
            } elseif ($path === 'demo') {
                Panel::enableDemo((self::input()['enabled'] ?? null) === true);
            } elseif ($path === 'power') {
                Power::save(self::input());
            } elseif ($path === 'power/shutdown') {
                Power::shutdown();
            } elseif ($path === 'power/start') {
                Power::start();
            } elseif ($path === 'power/hostkey') {
                Power::forgetHostKey();
            } elseif (!in_array($path, ['login', 'password'], true)) {
                throw new ApiError(404, 'Diese Adresse gibt es nicht.');
            }
        } elseif ("$method $path" !== 'GET state') {
            throw new ApiError(404, 'Diese Adresse gibt es nicht.');
        }
        return Panel::state($user);
    }

    private static function input(): array
    {
        $data = json_decode((string) file_get_contents('php://input', length: 10000), true);
        return is_array($data) ? $data : [];
    }

    private static function text(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? $input[$key] : '';
    }

    private static function send(int $status, array $data): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
}
