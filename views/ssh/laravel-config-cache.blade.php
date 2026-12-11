{{-- Rebuilds Laravel's config cache after .env changed, but only when the app caches its config. --}}
{{-- Runs as the site user. Expects: $path (app path), $php (PHP binary) --}}
set -e

APP_PATH={!! escapeshellarg($path) !!}
PHP_BIN={!! escapeshellarg($php) !!}

cd "$APP_PATH"

if [ -f bootstrap/cache/config.php ]; then
    "$PHP_BIN" artisan config:cache
else
    echo "The config is not cached; Laravel reads .env directly."
fi
