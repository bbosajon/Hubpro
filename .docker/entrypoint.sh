#!/bin/sh
set -e

cd /var/www/html

[ -f .env ] || cp .env.example .env

mkdir -p \
    storage/framework/views \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/logs \
    bootstrap/cache

# AppServiceProvider resolves settings, themes and add-on states from the database on
# every boot, so artisan cannot run until MySQL has finished importing the seed dumps.
# The compose healthcheck only pings the socket, which answers while the import is
# still running, hence the explicit table probe here.
database_ready() {
    php <<'PHP'
<?php
$credentials = [];

foreach (file('/var/www/html/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (preg_match('/^\s*(DB_[A-Z_]+)\s*=\s*(.*)$/', $line, $matches) === 1) {
        $credentials[$matches[1]] = trim($matches[2], " \t\"'");
    }
}

try {
    $connection = new PDO(
        dsn: sprintf('mysql:host=%s;port=%s;dbname=%s', $credentials['DB_HOST'], $credentials['DB_PORT'] ?? '3306', $credentials['DB_DATABASE']),
        username: $credentials['DB_USERNAME'],
        password: $credentials['DB_PASSWORD'],
    );
} catch (Throwable $exception) {
    exit(1);
}

// Last table in the seed dump, so its presence means the import finished rather than merely started.
exit($connection->query("SHOW TABLES LIKE 'withdraw_requests'")->rowCount() === 1 ? 0 : 1);
PHP
}

attempt=1
max_attempts="${DB_WAIT_ATTEMPTS:-60}"

while ! database_ready; do
    if [ "$attempt" -ge "$max_attempts" ]; then
        echo "entrypoint: database unreachable after ${attempt} attempts, starting without warming caches" >&2
        exec "$@"
    fi

    echo "entrypoint: waiting for database (attempt ${attempt}/${max_attempts})"
    attempt=$((attempt + 1))
    sleep 5
done

# config:cache is excluded: ~346 env() calls live outside config/, and a cached config
# skips loading .env, so every one of them would silently fall back to its default.
# A failed warm-up must not keep the container from serving, hence the fallbacks.
php artisan optimize:clear || echo "entrypoint: optimize:clear failed" >&2
php artisan optimize --except=config || echo "entrypoint: optimize failed" >&2

# The committed public/storage symlink points at a host path, so it needs recreating here.
php artisan storage:link --force || echo "entrypoint: storage:link failed" >&2

# Artisan ran as root; php-fpm runs as www-data and has to write these back.
chown -R www-data:www-data storage/framework storage/logs bootstrap/cache
chmod -R 775 storage/framework storage/logs bootstrap/cache

exec "$@"
