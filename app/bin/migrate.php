<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

for ($try = 1; ; $try++) {
    try {
        Db::pdo();
        break;
    } catch (PDOException $e) {
        if ($try === 30) {
            throw $e;
        }
        Db::reset();
        sleep(1);
    }
}

Db::run('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(100) PRIMARY KEY)');
$done = array_column(Db::all('SELECT name FROM migrations'), 'name');
foreach (glob(__DIR__ . '/../migrations/*.sql') as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) {
        continue;
    }
    foreach (array_filter(array_map('trim', explode(";\n", (string) file_get_contents($file)))) as $sql) {
        Db::pdo()->exec($sql);
    }
    Db::run('INSERT INTO migrations (name) VALUES (?)', [$name]);
    echo "Datenbank: $name eingespielt\n";
}

if (!Db::row('SELECT id FROM users LIMIT 1')) {
    $username = getenv('ADMIN_USER') ?: 'admin';
    $password = (string) getenv('ADMIN_PASSWORD');
    if (strlen($password) < Auth::MIN_LENGTH) {
        fwrite(STDERR, 'ADMIN_PASSWORD braucht mindestens ' . Auth::MIN_LENGTH . " Zeichen.\n");
        exit(1);
    }
    Db::run('INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)', [$username, Auth::hash($password), time()]);
    echo "Benutzer \"$username\" angelegt\n";
}

Games::sync();
echo "Spiele abgeglichen\n";
