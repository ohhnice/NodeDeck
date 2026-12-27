#!/bin/sh
set -e
php /app/bin/migrate.php
exec apache2-foreground
