<?php
declare(strict_types=1);

final class Auth
{
    private const WINDOW = 600;
    private const MAX_PER_USER = 5;
    private const MAX_PER_IP = 30;
    public const MIN_LENGTH = 10;

    public static function startSession(): void
    {
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        session_name('nodedeck');
        session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
        session_start();
    }

    public static function user(): ?array
    {
        if (empty($_SESSION['user'])) {
            return null;
        }
        $user = Db::row('SELECT id, username, password_hash FROM users WHERE id = ?', [$_SESSION['user']]);
        // Nach einem Passwortwechsel sind alle anderen Sitzungen ungültig
        return $user && hash_equals(self::mark($user['password_hash']), $_SESSION['mark'] ?? '') ? $user : null;
    }

    /** @return string|null Fehlermeldung oder null bei Erfolg */
    public static function login(string $username, string $password): ?string
    {
        $username = mb_substr(trim($username), 0, 64);
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $since = time() - self::WINDOW;
        Db::run('DELETE FROM login_attempts WHERE attempted_at < ?', [$since]);
        $failed = Db::row('SELECT COUNT(*) AS byIp, COALESCE(SUM(username = ?), 0) AS byUser FROM login_attempts WHERE ip = ?', [$username, $ip]);
        if ((int) $failed['byUser'] >= self::MAX_PER_USER || (int) $failed['byIp'] >= self::MAX_PER_IP) {
            return 'Zu viele Fehlversuche. Bitte warte 10 Minuten.';
        }

        $user = Db::row('SELECT id, password_hash FROM users WHERE username = ?', [$username]);
        // Auch bei unbekanntem Namen rechnen, damit die Antwortzeit nichts verrät
        $hash = $user['password_hash'] ?? self::hash('unbekannt');
        if (!password_verify($password, $hash) || !$user) {
            Db::run('INSERT INTO login_attempts (username, ip, attempted_at) VALUES (?, ?, ?)', [$username, $ip, time()]);
            return 'Benutzername oder Passwort ist falsch.';
        }
        Db::run('DELETE FROM login_attempts WHERE username = ? AND ip = ?', [$username, $ip]);
        session_regenerate_id(true);
        $_SESSION['user'] = $user['id'];
        $_SESSION['mark'] = self::mark($hash);
        return null;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_destroy();
    }

    /** @return string|null Fehlermeldung oder null bei Erfolg */
    public static function changePassword(array $user, string $current, string $new): ?string
    {
        if (!password_verify($current, $user['password_hash'])) {
            return 'Das aktuelle Passwort ist falsch.';
        }
        if (mb_strlen($new) < self::MIN_LENGTH) {
            return 'Das neue Passwort braucht mindestens ' . self::MIN_LENGTH . ' Zeichen.';
        }
        if (strlen($new) > 72) {
            return 'Das neue Passwort ist zu lang (höchstens 72 Zeichen).';
        }
        $hash = self::hash($new);
        Db::run('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $user['id']]);
        session_regenerate_id(true);
        $_SESSION['mark'] = self::mark($hash);
        return null;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 11]);
    }

    private static function mark(string $hash): string
    {
        return hash('sha256', $hash);
    }
}
