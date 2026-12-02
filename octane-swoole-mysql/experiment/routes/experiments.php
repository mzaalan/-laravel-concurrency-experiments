<?php

use App\Support\Probe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Register a second connection that shares the same MySQL server/database but
// gets its own PDO handle. Registered once at app-boot time (outside any request
// closure) so it is present in every Octane sandbox for the worker's lifetime.
config(['database.connections.mysql_isolated' => config('database.connections.mysql')]);

// ─── EXPERIMENT 1 ─────────────────────────────────────────────────────────────
// Which objects are shared between requests inside one Octane worker?
// New in v2: probe reports both the shared and the isolated connection so the
// script can verify they are genuinely different objects.
Route::get('/probe', function () {
    return [
        'worker_pid'              => getmypid(),
        'app_sandbox'             => Probe::id(app()),
        'db_manager'              => Probe::id(app('db')),
        'db_connection_shared'    => Probe::id(DB::connection('mysql')),
        'pdo_shared'              => Probe::id(DB::connection('mysql')->getPdo()),
        'db_connection_isolated'  => Probe::id(DB::connection('mysql_isolated')),
        'pdo_isolated'            => Probe::id(DB::connection('mysql_isolated')->getPdo()),
        'request'                 => Probe::id(request()),
    ];
});

// ─── EXPERIMENT 2 — shared connection (same as v1, now on MySQL) ──────────────
Route::get('/reset', function () {
    Schema::connection('mysql')->dropIfExists('accounts');
    Schema::connection('mysql')->create('accounts', function ($t) {
        $t->string('owner', 1)->primary();
        $t->unsignedInteger('balance');
    });
    DB::connection('mysql')->table('accounts')->insert([
        ['owner' => 'A', 'balance' => 100],
        ['owner' => 'B', 'balance' => 100],
    ]);
    return DB::connection('mysql')->table('accounts')->pluck('balance', 'owner');
});

// Request A — uses facades after the wait to expose the container-swap problem.
Route::get('/request-a', function () {
    $before = request()->fullUrl();
    DB::beginTransaction();
    DB::table('accounts')->where('owner', 'A')->update(['balance' => 50]);
    sleep(2); // "external API" — with SWOOLE_HOOK_ALL the coroutine yields here
    $after = request()->fullUrl();
    DB::rollBack();
    return ['A' => 'rolled back', 'request_before_wait' => $before, 'request_after_wait' => $after];
});

// Request B — runs while A is sleeping; uses the same shared connection.
Route::get('/request-b', function () {
    $level = DB::transactionLevel();
    DB::transaction(fn () => DB::table('accounts')->where('owner', 'B')->update(['balance' => 999]));
    return response(['B' => 'done', 'transaction_level_on_entry' => $level], 200);
});

Route::get('/state', fn () => DB::connection('mysql')->table('accounts')->pluck('balance', 'owner'));

// ─── EXPERIMENT 3 — isolated connections (new in v2) ─────────────────────────
// Request A holds an open transaction on 'mysql'. Request B uses a completely
// separate PDO handle ('mysql_isolated'). The two transaction states never mix,
// so B's committed write survives A's rollback regardless of coroutine scheduling.
//
// /request-a-isolated deliberately avoids all facade/container calls after the
// yield, so a container-swap by B cannot mask the DB isolation result.

Route::get('/request-a-isolated', function () {
    $db = DB::connection('mysql'); // capture the connection object before yielding
    $db->beginTransaction();
    $db->table('accounts')->where('owner', 'A')->update(['balance' => 50]);
    sleep(2); // coroutine yields here with SWOOLE_HOOK_ALL
    $db->rollBack(); // uses the captured object — no facade, no container lookup
    return new \Illuminate\Http\JsonResponse(['A' => 'rolled back']); // no container needed
});

Route::get('/request-b-isolated', function () {
    $db = DB::connection('mysql_isolated'); // own PDO handle, never touches A's transaction
    $level = $db->transactionLevel();
    $db->transaction(fn () => $db->table('accounts')->where('owner', 'B')->update(['balance' => 999]));
    return response(['B' => 'done', 'transaction_level_on_entry' => $level], 200);
});
