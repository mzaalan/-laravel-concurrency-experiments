<?php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';

use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;

function setup(): Connection
{
    $db = new Manager();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $conn = $db->getConnection();
    $conn->getSchemaBuilder()->create('accounts', function ($table) {
        $table->id();
        $table->string('owner');
        $table->integer('balance');
    });
    $conn->table('accounts')->insert([
        ['owner' => 'A', 'balance' => 100], ['owner' => 'B', 'balance' => 100],
    ]);
    return $conn;
}

function expect(mixed $actual, mixed $expected, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function updateB(Connection $conn): void
{
    $conn->table('accounts')->where('owner', 'B')->update(['balance' => 999]);
}

function run(string $label, bool $nested, bool $concurrent): void
{
    echo "\n=== $label ===\n";
    $conn = setup();
    $a = new Fiber(function () use ($conn, $concurrent) {
        $conn->beginTransaction();
        $conn->table('accounts')->where('owner', 'A')->update(['balance' => 50]);
        echo "A: BEGIN + UPDATE\n";
        if ($concurrent) Fiber::suspend(); // Simulated I/O wait, not real async I/O.
        $conn->rollBack();
        echo "A: ROLLBACK\n";
    });
    $b = new Fiber(function () use ($conn, $nested, $concurrent) {
        $level = $conn->transactionLevel();
        echo "B: initial transactionLevel=$level\n";
        expect($level, $concurrent ? 1 : 0, 'B initial level');
        if ($nested) {
            $conn->transaction(function () use ($conn, $level) {
                echo 'B: inside transaction, level=' . $conn->transactionLevel() . "\n";
                expect($conn->transactionLevel(), $level + 1, 'B nested level');
                updateB($conn);
            });
        } else {
            updateB($conn);
        }
        echo 'B: completed, level=' . $conn->transactionLevel() . " (simulated success)\n";
        expect($conn->transactionLevel(), $level, 'B final level');
        expect((int) $conn->table('accounts')->where('owner', 'B')->value('balance'), 999, 'B sees its write');
    });
    $a->start();
    $b->start();
    if ($a->isSuspended()) $a->resume();
    $rows = $conn->table('accounts')->pluck('balance', 'owner')->all();
    expect((int) $rows['A'], 100, 'A rolled back');
    expect((int) $rows['B'], $concurrent ? 100 : 999, 'B final balance');
    expect($conn->transactionLevel(), 0, 'No open Laravel transaction');
    expect($conn->getPdo()->inTransaction(), false, 'No open PDO transaction');
    echo "PASS: A={$rows['A']}, B={$rows['B']}\n";
    $conn->disconnect();
}

run('Concurrent: plain UPDATE', false, true);
run('Concurrent: nested transaction', true, true);
run('Sequential control: transaction', true, false);
echo "\nAll assertions passed. PHP " . PHP_VERSION . ', illuminate/database ' . Composer\InstalledVersions::getPrettyVersion('illuminate/database') . "\n";
