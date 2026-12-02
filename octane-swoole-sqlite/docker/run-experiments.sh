#!/usr/bin/env bash
# Runs the Octane experiments. OCTANE_COROUTINES = off | on | both (default: both)
set -uo pipefail
APP="${APP_DIR:-/app}"
PORT="${PORT:-8000}"
MODE="${OCTANE_COROUTINES:-both}"
BASE="http://127.0.0.1:${PORT}"
LOG=/tmp/octane.log
FAILED=0

cd "$APP" || exit 1

ok()   { echo "  ✅ $*"; }
bad()  { echo "  ❌ $*"; FAILED=1; }
check() { if [ "$1" = "$2" ]; then ok "$3 ($1)"; else bad "$3 — expected $2, got $1"; fi; }

start_octane() {
    : > "$LOG"
    OCTANE_COROUTINES="$1" php artisan octane:start --server=swoole --host=127.0.0.1 --port="$PORT" \
        --workers=1 --task-workers=0 > "$LOG" 2>&1 &
    for _ in $(seq 1 60); do
        curl -fs "$BASE/up" >/dev/null 2>&1 && return 0
        sleep 0.5
    done
    echo "Octane did not start:"; tail -40 "$LOG"; exit 1
}

stop_octane() {
    php artisan octane:stop --server=swoole >/dev/null 2>&1 || true
    sleep 1
    pkill -f "octane:start" >/dev/null 2>&1 || true
    pkill -f "swoole-server" >/dev/null 2>&1 || true
    sleep 1
}

# A starts first, B is sent 0.5s later while A is "waiting on the external API".
scenario() {
    local a_route="$1"
    curl -s "$BASE/reset" >/dev/null
    curl -s -D /tmp/a.headers -o /tmp/a.body -w '%{http_code}' "$BASE/$a_route" > /tmp/a.code &
    local a_pid=$!
    sleep 0.5
    B_CODE=$(curl -s -o /tmp/b.body -w '%{http_code}' "$BASE/request-b")
    wait "$a_pid"
    A_CODE=$(cat /tmp/a.code)
    A_STATUS_HEADER=$(grep -i '^Status:' /tmp/a.headers | tr -d '\r' | cut -d' ' -f2- || true)
    A_FAILED=$(grep -q 'Internal server error' /tmp/a.body && echo yes || echo no)
    sleep 1
    FINAL=$(curl -s "$BASE/state")
    B_LEVEL=$(jq -r '.transaction_level_on_entry // "n/a"' /tmp/b.body 2>/dev/null || echo "n/a")
    FINAL_B=$(echo "$FINAL" | jq -r '.B // "n/a"' 2>/dev/null || echo "n/a")
    echo "  Request B -> HTTP $B_CODE, transactionLevel on entry = $B_LEVEL"
    echo "  Request A -> HTTP $A_CODE${A_STATUS_HEADER:+ (header \"Status: $A_STATUS_HEADER\")} | body: $(head -c 160 /tmp/a.body | head -1)"
    echo "  Final DB  -> $FINAL"
}

probe() {
    echo "  6 sequential requests to /probe (same number = same object in memory):"
    local rows=()
    for _ in 1 2 3 4 5 6; do
        local r; r=$(curl -s "$BASE/probe"); rows+=("$r"); echo "    $r"
    done
    local all; all=$(printf '%s\n' "${rows[@]}" | jq -s '.')
    check "$(echo "$all" | jq '[.[].worker_pid] | unique | length')" 1 "same worker for all requests"
    check "$(echo "$all" | jq '[.[].app_sandbox] | unique | length')" 6 "new app sandbox per request"
    check "$(echo "$all" | jq '[.[].db_manager] | unique | length')" 1 "DB manager shared"
    check "$(echo "$all" | jq '[.[].db_connection] | unique | length')" 1 "DB connection shared"
    check "$(echo "$all" | jq '[.[].pdo] | unique | length')" 1 "PDO instance shared"
}

run_mode() {
    local mode="$1"
    echo
    echo "################################################################"
    if [ "$mode" = on ]; then
        echo "# COROUTINES ON  (enable_coroutine => true, hook_flags => SWOOLE_HOOK_ALL)"
    else
        echo "# COROUTINES OFF (Octane defaults: enable_coroutine => false)"
    fi
    echo "################################################################"
    start_octane "$mode"
    echo "  Effective Swoole options: $(OCTANE_COROUTINES=$mode php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo json_encode(config("octane.swoole.options"));' 2>&1)"

    echo; echo "[1] Shared objects between requests"
    probe

    echo; echo "[2] Transaction scenario — Request A uses facades after the wait (/request-a)"
    scenario request-a
    if [ "$mode" = on ]; then
        check "$B_CODE" 200 "B got HTTP 200"
        check "$B_LEVEL" 1 "B started inside A's open transaction"
        check "$A_FAILED" yes "A failed after resuming (container flushed by B)"
        check "$FINAL_B" 100 "B's write LOST"
    else
        check "$B_CODE" 200 "B got HTTP 200"
        check "$B_LEVEL" 0 "B waited for A (no shared transaction)"
        check "$A_FAILED" no "A finished normally"
        check "$FINAL_B" 999 "B's write kept"
    fi

    echo; echo "[3] Transaction scenario — no facades after the wait (/request-a2)"
    scenario request-a2
    if [ "$mode" = on ]; then
        check "$B_CODE" 200 "B got HTTP 200"
        check "$B_LEVEL" 1 "B started inside A's open transaction"
        check "$FINAL_B" 100 "B's write LOST"
        check "$A_FAILED" yes "A failed after resuming"
    else
        check "$B_LEVEL" 0 "B waited for A (no shared transaction)"
        check "$FINAL_B" 999 "B's write kept"
    fi

    if [ "$mode" = on ]; then
        echo; echo "  Note: Octane's Swoole client reports worker errors with a 'Status: 500' header"
        echo "  but Swoole sends the real status line as HTTP $A_CODE (see SwooleClient::error())."
        echo; echo "  Container errors seen in the Octane log:"
        grep -oE '(Target class \[[a-z]+\] does not exist|Class "[a-z]+" does not exist)' "$LOG" | sort | uniq -c | sed 's/^/    /' || true
    fi
    stop_octane
}

echo "PHP $(php -r 'echo PHP_VERSION;') | Swoole $(php -r 'echo phpversion("swoole");') | $(php artisan --version) | Octane $(composer show laravel/octane 2>/dev/null | awk '/^versions/{print $NF}') | SQLite | 1 worker"

case "$MODE" in
    off) run_mode off ;;
    on) run_mode on ;;
    both) run_mode off; run_mode on ;;
    *) echo "OCTANE_COROUTINES must be off, on or both"; exit 2 ;;
esac

echo
if [ "$FAILED" = 0 ]; then
    echo "ALL CHECKS MATCHED THE EXPECTED RESULTS."
    echo "(For \"on\": that means the problems were reproduced — not that it is safe.)"
else
    echo "SOME CHECKS DID NOT MATCH. Last Octane log lines:"; tail -30 "$LOG"
fi
exit "$FAILED"
