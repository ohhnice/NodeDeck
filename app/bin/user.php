<?php
declare(strict_types=1);

// Legt einen Benutzer an oder setzt sein Passwort neu:
// docker compose exec web php bin/user.php NAME

require __DIR__ . '/../src/bootstrap.php';

$name = trim($argv[1] ?? '');
if ($name === '' || mb_strlen($name) > 64) {
    fwrite(STDERR, "Aufruf: php bin/user.php NAME\n");
    exit(1);
}
$password = bin2hex(random_bytes(8));
Db::run(
    'INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)',
    [$name, Auth::hash($password), time()]
);
Db::run('DELETE FROM login_attempts WHERE username = ?', [$name]);
echo "Benutzername: $name\nNeues Passwort: $password\n";
