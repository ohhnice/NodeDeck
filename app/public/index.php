<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

$path = trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');

if (str_starts_with($path, 'api/')) {
    Api::handle($_SERVER['REQUEST_METHOD'], substr($path, 4));
}
if ($path === 'health') {
    try {
        Db::run('SELECT 1 FROM users LIMIT 1');
        exit('ok');
    } catch (PDOException) {
        http_response_code(503);
        exit('db');
    }
}
if (preg_match('#^cover/([a-z0-9-]{1,40})$#', $path, $m) && ($cover = Games::cover($m[1]))) {
    header('Content-Type: ' . $cover['type']);
    header('Content-Length: ' . filesize($cover['path']));
    header('Cache-Control: public, max-age=31536000, immutable');
    readfile($cover['path']);
    exit;
}
if ($path !== '') {
    http_response_code(404);
    exit('Nicht gefunden');
}

try {
    $art = array_map(
        static fn(array $game): array => ['cover' => Games::coverUrl($game['id']), 'focus' => (int) $game['focus']],
        Db::all('SELECT id, focus FROM games WHERE present = 1 ORDER BY enabled DESC, sort LIMIT 3')
    );
} catch (PDOException) {
    $art = [];
}
$e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES);
$asset = static fn(string $name): string => "/assets/$name?v=" . filemtime(__DIR__ . "/assets/$name");
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0b0e14">
<title>NodeDeck</title>
<link rel="icon" href="<?= $asset('icon.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= $asset('app.css') ?>">
<script src="<?= $asset('app.js') ?>" defer></script>
</head>
<body data-art="<?= $e(json_encode($art, JSON_THROW_ON_ERROR)) ?>">
<div id="app"></div>
<dialog aria-labelledby="ask-title" aria-describedby="ask-text">
  <h2 id="ask-title"></h2>
  <p id="ask-text"></p>
  <div class="actions">
    <button data-answer="no" autofocus>Abbrechen</button>
    <button data-answer="yes" class="primary"></button>
  </div>
</dialog>
<div id="notice" role="alert" hidden></div>
<div id="live" class="sr" role="status"></div>
<noscript>NodeDeck braucht JavaScript.</noscript>
</body>
</html>
