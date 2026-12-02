# Laravel Concurrency Experiments

A series of reproducible experiments exploring shared state, PHP Fibers, and Swoole coroutines in Laravel. Each folder is self-contained and runs with Docker Compose — no local PHP or Composer needed.

## Experiments

### 1. [`concurrency-fibers`](./concurrency-fibers)

**Shared transaction state across PHP Fibers.**

Two PHP Fibers share one `Illuminate\Database\Connection` object on SQLite. Fiber suspension simulates an I/O wait. Shows that one Fiber's rollback silently discards another Fiber's committed work because they share the same PDO transaction.

```sh
cd concurrency-fibers
docker compose up --build --abort-on-container-exit --exit-code-from experiment
```

---

### 2. [`octane-swoole-sqlite`](./octane-swoole-sqlite)

**Octane + Swoole coroutines on SQLite.**

A real Laravel 12 app served by Octane (1 worker). Demonstrates two problems when `enable_coroutine => true` is set:

- **Data loss**: Request B enters A's open transaction (`transactionLevel=1`), so A's rollback silently kills B's write.
- **Container crash**: B's sandbox is flushed while A is mid-flight; A fails with `Target class [events] does not exist` on resume.

Runs both `COROUTINES=off` (Octane default — safe) and `COROUTINES=on` (problems reproduced).

```sh
cd octane-swoole-sqlite
docker compose up --build --abort-on-container-exit --exit-code-from octane
```

---

### 3. [`octane-swoole-mysql`](./octane-swoole-mysql)

**Same setup on MySQL, plus isolated connections as a partial fix.**

Adds a third scenario where Request B uses a second `Connection` / `PDO` handle (`mysql_isolated`) pointing to the same database. Key findings:

| | Shared connection | Isolated connection |
|---|---|---|
| B's `transactionLevel` on entry (coroutines ON) | **1** — inside A's TX | **0** — own handle |
| B's write (coroutines ON) | **lost** | **kept** ✅ |
| A's outcome (coroutines ON) | fails | fails |

Connection isolation fixes the **data** problem. A still fails because `Connection::rollBack()` fires a `TransactionRolledBack` event whose dispatcher is resolved from B's flushed container — a separate issue that isolation cannot address.

```sh
cd octane-swoole-mysql
docker compose up --build --abort-on-container-exit --exit-code-from octane
```

---

## Conclusion

| Problem | Root cause | Fixed by |
|---|---|---|
| Silent data loss | Shared `Connection`/`PDO` across coroutines | Per-request isolated connections |
| Container crash | Octane sandbox swap via `Container::setInstance` | Keeping `enable_coroutine => false` (Octane's default) |

The correct production answer is Octane's shipped default: `enable_coroutine => false`. These experiments show *why*.
