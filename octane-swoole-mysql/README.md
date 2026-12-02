# Laravel Octane coroutine experiments — v2 (MySQL)

Extends [laravel-octane-experiments](../laravel-octane-experiments) by swapping SQLite for MySQL and adding a third scenario that uses per-request isolated connections to show which part of the coroutine problem connection isolation actually fixes.

## Run

You only need Docker and Docker Compose.

```sh
# Both modes: Octane defaults first, then coroutines on (default)
docker compose up --build --abort-on-container-exit --exit-code-from octane

# Only coroutines ON
OCTANE_COROUTINES=on docker compose up --build --abort-on-container-exit --exit-code-from octane

# Only Octane defaults (coroutines OFF)
OCTANE_COROUTINES=off docker compose up --build --abort-on-container-exit --exit-code-from octane
```

Exit code `0` means every check matched the expected result.

## Stack

PHP 8.3, Swoole 6.0.2 built from source, Laravel 12 and Octane 2, MySQL 8.0. Octane runs with one worker and no task workers.

## What is tested

**Scenario 1 — Probe.** Six sequential requests to `/probe`. Each response includes a stable serial number for each key object. Same number = same object still in memory across requests.

The probe now reports both `db_connection_shared` and `db_connection_isolated` so the script can verify they are genuinely different `Connection` and `PDO` objects.

**Scenario 2 — Shared connection (same as v1, now on MySQL).**

- Request A: `beginTransaction` → `UPDATE A=50` → `sleep(2)` → `rollBack`.
- Request B: sent 0.5 s after A, runs `DB::transaction(UPDATE B=999)` on the **same** connection and returns 200.

Confirms the shared-connection problem is not SQLite-specific.

**Scenario 3 — Isolated connections (new in v2).**

- Request A: same flow as scenario 2, but captures `DB::connection('mysql')` before yielding and avoids all facade calls after the yield.
- Request B: uses `DB::connection('mysql_isolated')` — a second `Connection`/`PDO` pair registered with the same MySQL database but its own handle, so its `transactionLevel()` is always independent of A.

## Expected results

| Check | Coroutines OFF | Coroutines ON |
|---|---|---|
| DB manager / both connections / both PDOs shared across requests | ✅ shared | ✅ shared |
| `shared` and `isolated` are different `Connection` objects | ✅ | ✅ |
| **Scenario 2** B's `transactionLevel()` on entry | 0 — B waits for A | **1** — B is inside A's open transaction |
| **Scenario 2** B's response | 200 | 200 |
| **Scenario 2** A's outcome | finishes normally | **fails** (`Internal server error.`) |
| **Scenario 2** Final balance of B | 999 (kept) | **100 (lost)** |
| **Scenario 3** B's `transactionLevel()` on entry | 0 | **0** — isolated connection is unaffected |
| **Scenario 3** B's response | 200 | 200 |
| **Scenario 3** Final balance of B | 999 (kept) | **999 (kept)** ← the new finding |
| **Scenario 3** A's outcome | finishes normally | **fails** (`Internal server error.`) |

### What scenario 3 shows

Connection isolation fixes the **data** problem: B's write is preserved even when coroutines interleave, because B's transaction runs on its own PDO handle and is never rolled back by A.

A still fails because `Connection::rollBack()` fires a `TransactionRolledBack` event. The event dispatcher stored in the connection resolves its listeners through the IoC container. By the time A resumes, B's sandbox has been flushed — the container swap corrupts the resolver, producing `Target class [events] does not exist`. This is an independent problem from the shared-connection data loss.

### What is not fixed by connection isolation

- The Octane sandbox container swap. The correct fix for production is to leave `enable_coroutine` at its default (`false`), which is Octane's shipped default.

## Scope and limitations

- One worker, `sleep()` as the yield point.
- MySQL 8.0, `REPEATABLE READ` isolation (default). Real non-blocking drivers and connection pools are not tested.
- This shows what happens when a disabled-by-default option is turned on.

## References

- [laravel-octane-experiments (v1 / SQLite)](../laravel-octane-experiments)
- https://github.com/laravel/octane/blob/2.x/src/Commands/StartSwooleCommand.php (`enable_coroutine => false`)
- https://github.com/laravel/octane/blob/2.x/src/Worker.php (`clone $this->app`, `$sandbox->flush()`)
- https://github.com/laravel/framework/blob/12.x/src/Illuminate/Database/Concerns/ManagesTransactions.php
