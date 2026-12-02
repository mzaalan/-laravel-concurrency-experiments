# Laravel concurrency experiments

A minimal reproduction of shared transaction state in Laravel's database component. Two PHP Fibers deliberately share one Connection object. Fiber suspension simulates an I/O wait; no HTTP server or asynchronous database driver is involved.

## Run

Run with Docker and Docker Compose; no local PHP or Composer installation is needed.

```sh
docker compose up --build --abort-on-container-exit --exit-code-from experiment
```

The image targets PHP 8.6 CLI and resolves the latest stable compatible Illuminate Database 13.x release at build time. The exact resolved versions are printed by the experiment. To refresh dependencies, use `docker compose build --pull --no-cache` before running again.

For reproducible builds, generate and commit a lock file:

```sh
docker compose run --rm -v "$PWD:/workspace" experiment sh -c 'cd /workspace && composer update --no-install'
```

A subsequent build will use that lock file. No lock file is supplied because dependency resolution was not run in the packaging environment. Docker image availability and PHP 8.6 compatibility must be confirmed by the first build.

## Expected results

| Scenario | Final A | Final B | B write |
|---|---:|---:|---|
| Interleaved plain UPDATE | 100 | 100 | Lost |
| Interleaved transaction() | 100 | 100 | Lost |
| Sequential control | 100 | 999 | Preserved |

A starts a transaction, updates its row, then yields. B updates its own row and completes successfully. A resumes and rolls back. B's nested transaction does not commit the outer database transaction. Explicit checks throw on unexpected results, regardless of PHP assertion settings. PASS means the expected reproduction occurred, not that shared transactions are safe.

## Scope and limitations

- Uses the actual Illuminate database component, not a simulated transaction manager.
- Uses SQLite in memory and one shared Connection object per scenario.
- The original experiment reported these results; this refactored version has not been runtime-tested in the packaging environment.
- Does not establish that Octane shares connections across concurrent requests, or establish the official reason for its coroutine defaults.
- Does not test actual non-blocking I/O, Swoole, HTTP responses, or queue acknowledgements.
- Does not test connection pooling or separate concurrent writers. SQLite's write locking makes it unsuitable for that comparison.

## Proposed follow-up experiments (not implemented)

1. Octane sequential requests: inspect worker PID, connection object identity and database session ID.
2. Octane with coroutines: test overlapping requests and transaction state in an isolated environment.
3. MySQL/PostgreSQL: compare shared connections, separate connections, and pool checkout with transaction pinning and cleanup.
4. Compare blocking PDO with a genuinely non-blocking client under controlled I/O waits.

## References

- https://github.com/laravel/framework/blob/13.x/src/Illuminate/Database/Concerns/ManagesTransactions.php
- https://github.com/laravel/octane/blob/2.x/src/Commands/StartSwooleCommand.php
- https://github.com/laravel/octane/blob/2.x/src/Worker.php
- https://github.com/laravel/framework/discussions/42108
- https://github.com/webpatser/torque
- https://github.com/ModelsLab/octane-coroutine
