<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/Docker.php';

if (isset($argv[1], $argv[2])) {
    Agent::job((int) $argv[1], $argv[2]);
} else {
    (new Agent())->run();
}
