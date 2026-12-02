#!/usr/bin/env bash
# Prepares a fresh Laravel app for the experiments. Usage: setup.sh /path/to/app
set -euo pipefail
APP="${1:-/app}"
cd "$APP"

[ -f .env ] || cp .env.example .env
set_env() { if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else echo "$1=$2" >> .env; fi; }
set_env APP_ENV local
set_env APP_DEBUG false
set_env DB_CONNECTION sqlite
set_env SESSION_DRIVER array
set_env CACHE_STORE array
set_env QUEUE_CONNECTION sync
set_env OCTANE_SERVER swoole
grep -q '^APP_KEY=base64' .env || php artisan key:generate --no-interaction
mkdir -p database && touch database/database.sqlite

# Octane config: coroutines are switched by the OCTANE_COROUTINES env var at runtime.
[ -f config/octane.php ] || php artisan vendor:publish --tag=octane-config --no-interaction
if ! grep -q "OCTANE_COROUTINES" config/octane.php; then
    php -r '
        $f = "config/octane.php";
        $s = file_get_contents($f);
        $block = <<<PHP

    /*
    | EXPERIMENT SWITCH. Octane default is enable_coroutine => false.
    | OCTANE_COROUTINES=on turns on Swoole coroutines + runtime hooks.
    */
    "swoole" => [
        "options" => env("OCTANE_COROUTINES") === "on"
            ? ["enable_coroutine" => true, "hook_flags" => SWOOLE_HOOK_ALL]
            : [],
    ],

PHP;
        $needle = "return [";
        $pos = strpos($s, $needle);
        if ($pos === false) { fwrite(STDERR, "config/octane.php: return [ not found\n"); exit(1); }
        file_put_contents($f, substr_replace($s, $needle . "\n" . $block, $pos, strlen($needle)));
    '
fi

# Routes.
grep -q "experiments.php" routes/web.php || echo "require __DIR__.'/experiments.php';" >> routes/web.php

php artisan config:clear >/dev/null 2>&1 || true
php artisan route:list --path=request >/dev/null
echo "setup: OK"
