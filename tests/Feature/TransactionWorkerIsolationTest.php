<?php

declare(strict_types=1);

namespace Tests\Feature;

use Error;
use PDO;
use Phenix\Sqlite\Internal\TransactionConnectionProcessor;
use Phenix\Sqlite\SqliteConfig;
use Tests\TestCase;

use function Amp\Parallel\Worker\getWorker;

class TransactionWorkerIsolationTest extends TestCase
{
    /** @test */
    public function it_keeps_transactions_on_different_files_independent_when_one_closes(): void
    {
        $a = $this->getDatabasePath();
        $b = "{$a}.other";
        $pdoA = new PDO("sqlite:{$a}");
        $pdoB = new PDO("sqlite:{$b}");
        $pdoA->exec('CREATE TABLE entries (value TEXT)');
        $pdoB->exec('CREATE TABLE entries (value TEXT)');

        try {
            $worker = getWorker();

            $first = new TransactionConnectionProcessor(SqliteConfig::fromPath($a), $worker);
            $second = new TransactionConnectionProcessor(SqliteConfig::fromPath($b), $worker);

            $first->beginTransaction()->await();
            $second->beginTransaction()->await();

            $first->query("INSERT INTO entries VALUES ('first')")->await();
            $second->query("INSERT INTO entries VALUES ('second')")->await();

            $first->commitTransaction()->await();

            $this->assertSame('second', $second->query('SELECT value FROM entries')->await()->fetchRow()['value']);

            $second->query("INSERT INTO entries VALUES ('after-first')")->await();
            $second->commitTransaction()->await();

            $this->assertSame(['first'], $pdoA->query('SELECT value FROM entries')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame(['second', 'after-first'], $pdoB->query('SELECT value FROM entries ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdoA = null;
            $pdoB = null;

            if (file_exists($b)) {
                unlink($b);
            }
        }
    }

    /** @test */
    public function it_isolates_transactions_after_sqlite_rolls_one_back(): void
    {
        $a = $this->getDatabasePath();
        $b = "{$a}.other";

        $pdoA = new PDO("sqlite:{$a}");
        $pdoB = new PDO("sqlite:{$b}");

        $pdoA->exec("CREATE TABLE entries (value TEXT UNIQUE ON CONFLICT ROLLBACK)");
        $pdoA->exec("INSERT INTO entries VALUES ('A-only')");
        $pdoB->exec("CREATE TABLE entries (value TEXT)");
        $pdoB->exec("INSERT INTO entries VALUES ('B-only')");
        $pdoB->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $pdoB->exec('CREATE TABLE children (parent_id INTEGER REFERENCES parents(id))');

        try {
            $worker = getWorker();

            $first = new TransactionConnectionProcessor(SqliteConfig::fromPath($a)->withForeignKeys(false), $worker);
            $second = new TransactionConnectionProcessor(SqliteConfig::fromPath($b)->withForeignKeys(true), $worker);

            $first->beginTransaction()->await();

            try {
                $first->query("INSERT INTO entries VALUES ('A-only')")->await();

                $this->fail('Expected SQLite to roll back the transaction');
            } catch (Error $exception) {
                $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
            }

            try {
                $first->rollbackTransaction()->await();
            } catch (Error $exception) {
                $this->assertStringContainsString('transaction', strtolower($exception->getMessage()));
            }

            $second->beginTransaction()->await();

            $this->assertSame('B-only', $second->query('SELECT value FROM entries')->await()->fetchRow()['value']);
            $this->assertSame(1, $second->query('PRAGMA foreign_keys')->await()->fetchRow()['foreign_keys']);

            try {
                $second->execute('INSERT INTO children VALUES (?)', [123])->await();

                $this->fail('Expected a foreign key constraint violation');
            } catch (Error $exception) {
                $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
            }

            $second->query("INSERT INTO entries VALUES ('from-B')")->await();
            $second->commitTransaction()->await();

            $this->assertSame(['A-only'], $pdoA->query('SELECT value FROM entries')->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame(['B-only', 'from-B'], $pdoB->query('SELECT value FROM entries ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdoA = null;
            $pdoB = null;

            if (file_exists($b)) {
                unlink($b);
            }
        }
    }

    /** @test */
    public function it_isolates_overlapping_transactions_on_the_same_worker(): void
    {
        $worker = getWorker();
        $config = SqliteConfig::fromPath($this->getDatabasePath());
        $first = new TransactionConnectionProcessor($config->withForeignKeys(false), $worker);
        $second = new TransactionConnectionProcessor($config->withForeignKeys(true), $worker);

        $first->beginTransaction()->await();
        $second->beginTransaction()->await();

        $this->assertSame(0, $first->query('PRAGMA foreign_keys')->await()->fetchRow()['foreign_keys']);
        $this->assertSame(1, $second->query('PRAGMA foreign_keys')->await()->fetchRow()['foreign_keys']);

        $second->rollbackTransaction()->await();
        $first->rollbackTransaction()->await();
    }

    /** @test */
    public function it_does_not_reopen_a_finished_transaction_or_use_another_ones_connection(): void
    {
        $worker = getWorker();
        $config = SqliteConfig::fromPath($this->getDatabasePath());
        $first = new TransactionConnectionProcessor($config, $worker);
        $second = new TransactionConnectionProcessor($config, $worker);
        $first->beginTransaction()->await();

        $first->rollbackTransaction()->await();
        $second->beginTransaction()->await();

        try {
            $first->query('SELECT 1')->await();

            $this->fail('Expected the finished transaction to reject queries');
        } catch (Error $exception) {
            $this->assertStringContainsString('No active transaction', $exception->getMessage());
        } finally {
            $second->rollbackTransaction()->await();
        }
    }
}
