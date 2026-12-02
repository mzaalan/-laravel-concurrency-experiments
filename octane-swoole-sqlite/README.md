# Laravel Octane coroutine experiments

What happens to a Laravel app on Octane + Swoole when Swoole coroutines are turned on, so that one worker handles several requests at the same time?

Octane's default is `'enable_coroutine' => false`. This project runs the same requests with that default and with coroutines turned on, then checks the results automatically.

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

Exit code `0` means every check matched the expected result. With coroutines on, that means the problems were reproduced, not that the setup is safe.

`OCTANE_COROUTINES=on` makes the app use these Swoole server options. They are set in `config/octane.php` by `docker/setup.sh`.

```php
'swoole' => ['options' => ['enable_coroutine' => true, 'hook_flags' => SWOOLE_HOOK_ALL]],
```

With `off`, the options are empty, so Octane's own defaults apply.

## Stack

PHP 8.3, Swoole 6.0.2 built from source, Laravel 12 and Octane 2. The database is SQLite, and Octane runs with **one worker** and no task workers.

The versions can be changed with build args (`PHP_VERSION`, `SWOOLE_VERSION`, `LARAVEL_VERSION`, `OCTANE_VERSION`). The first line of the output prints the exact versions that were resolved.

## What is tested

**1. Shared objects between requests (`/probe`).** The test sends six sequential requests. Every object gets a serial number that stays stable for as long as it lives in the worker. The test does not use `spl_object_id()`, because PHP can reuse an ID after an object is freed.

**2. Transaction scenario.**

- **Request A:** `beginTransaction` → `UPDATE A=50` → `sleep(2)` → `rollBack`. The `sleep(2)` stands for a call to an external API, and with hooks enabled it yields the coroutine.
- **Request B:** sent 0.5 s after A, while A is still waiting. It runs `DB::transaction(UPDATE B=999)` and returns 200.

There are two variants of Request A. `/request-a` uses `request()` and facades after the wait. `/request-a2` avoids facades after the wait, so the database problem can be seen without the container problem.

## Expected results

| Check | Coroutines OFF (default) | Coroutines ON |
|---|---|---|
| Same worker, new sandbox per request | ✅ | ✅ |
| DB Manager / Connection / PDO shared across requests | ✅ shared | ✅ shared |
| B's `transactionLevel()` on entry | 0, because B waits for A | **1**, because B is inside A's transaction |
| B's response | 200 | 200 |
| A's outcome | finishes normally | **fails** (`Internal server error.`) |
| Final balance of B | 999 (kept) | **100 (lost)** |

With coroutines on, the Octane log shows `Target class [config] does not exist` and `Target class [events] does not exist`. Request B changed the global container and facade root to its own sandbox, and Octane flushed that sandbox when B finished. When A resumes, it is working with that flushed container.

### Note on A's status code

When A fails, the client receives **`HTTP/1.1 200 OK`** with a `Status: 500 Internal Server Error` header and the body `Internal server error.`. The reason is that Octane's `SwooleClient::error()` sets a header named `Status` rather than the response status code. The check therefore looks at the response body, and the output prints both values.

## Scope and limitations

- SQLite, one worker, `sleep()` as the yield point. MySQL and PostgreSQL connection behaviour, connection pools and real non-blocking database drivers are not tested.
- This shows what happens when a disabled-by-default option is turned on. It does not show a bug in Octane's default configuration.
- It does not establish the official reason why coroutines are disabled by default.

## References

- https://github.com/laravel/octane/blob/2.x/src/Commands/StartSwooleCommand.php (`enable_coroutine => false`)
- https://github.com/laravel/octane/blob/2.x/src/Worker.php (`clone $this->app`, `$sandbox->flush()`)
- https://github.com/laravel/octane/blob/2.x/src/CurrentApplication.php (`Container::setInstance`, `Facade::setFacadeApplication`)
- https://github.com/laravel/octane/blob/2.x/src/Swoole/SwooleClient.php (`error()`)
- https://github.com/laravel/framework/blob/12.x/src/Illuminate/Database/Concerns/ManagesTransactions.php
