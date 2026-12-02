<?php

use App\Support\Probe;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// EXPERIMENT 1 — which objects survive between requests inside one Octane worker?
Route::get('/probe', function () {
    return [
        'worker_pid' => getmypid(),
        'app_sandbox' => Probe::id(app()),
        'db_manager' => Probe::id(app('db')),
        'db_connection' => Probe::id(DB::connection()),
        'pdo' => Probe::id(DB::connection()->getPdo()),
        'request' => Probe::id(request()),
    ];
});

// EXPERIMENT 2 — Request A holds a transaction open while "waiting on an external API".
Route::get('/reset', function () {
    DB::statement('DROP TABLE IF EXISTS accounts');
    DB::statement('CREATE TABLE accounts (owner TEXT PRIMARY KEY, balance INTEGER)');
    DB::table('accounts')->insert([['owner' => 'A', 'balance' => 100], ['owner' => 'B', 'balance' => 100]]);

    return DB::table('accounts')->pluck('balance', 'owner');
});

// Variant 1: uses facades / request() after the wait.
Route::get('/request-a', function () {
    $before = request()->fullUrl();
    DB::beginTransaction();
    DB::table('accounts')->where('owner', 'A')->update(['balance' => 50]);
    sleep(2); // "external API" — with SWOOLE_HOOK_ALL the coroutine yields here
    $after = request()->fullUrl();
    DB::rollBack(); // the external API failed

    return ['A' => 'rolled back', 'request_before_wait' => $before, 'request_after_wait' => $after];
});

// Variant 2: no facades after the wait, to isolate the DB-sharing problem.
Route::get('/request-a2', function () {
    $db = DB::connection();
    $containerBefore = Probe::id(Container::getInstance());
    $db->beginTransaction();
    $db->table('accounts')->where('owner', 'A')->update(['balance' => 50]);
    sleep(2);
    $containerAfter = Probe::id(Container::getInstance());
    $db->rollBack();

    return ['A' => 'rolled back', 'global_container_before_wait' => $containerBefore, 'global_container_after_wait' => $containerAfter];
});

// Request B: its own DB::transaction(), returns 200.
Route::get('/request-b', function () {
    $level = DB::transactionLevel();
    DB::transaction(fn () => DB::table('accounts')->where('owner', 'B')->update(['balance' => 999]));

    return response(['B' => 'HTTP 200, balance set to 999', 'transaction_level_on_entry' => $level], 200);
});

Route::get('/state', fn () => DB::table('accounts')->pluck('balance', 'owner'));
