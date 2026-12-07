<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amp\DeferredFuture;
use Amp\Future;
use Amp\Sql\SqlTransactionIsolationLevel;
use Error;
use Phenix\Sqlite\Internal\Exceptions\SqliteTransactionException;
use Phenix\Sqlite\Internal\SqliteConnectionTransaction;
use Phenix\Sqlite\Internal\Tasks\ExecuteTransactionQuery;
use Phenix\Sqlite\Internal\TransactionConnectionProcessor;
use Phenix\Sqlite\SqliteConnection;
use ReflectionClass;
use Tests\TestCase;

use function Amp\async;
use function Amp\delay;

class TransactionTest extends TestCase
{
    private SqliteConnection $connection;

    /** @test */
    public function it_rejects_queries_while_savepoint_rollback_is_between_sql_steps(): void
    {
        $processor = new class ($this->connection->getConfig()) extends TransactionConnectionProcessor {
            public DeferredFuture $rolledBack;
            public DeferredFuture $resume;

            public function __construct($config)
            {
                parent::__construct($config);
                $this->rolledBack = new DeferredFuture();
                $this->resume = new DeferredFuture();
            }

            public function queryTransactionControl(string $query): Future
            {
                $result = parent::queryTransactionControl($query);

                if (str_starts_with($query, 'ROLLBACK TO SAVEPOINT')) {
                    $this->rolledBack->complete();
                    $this->resume->getFuture()->await();
                }

                return $result;
            }
        };

        $processor->beginTransaction()->await();
        $outer = new SqliteConnectionTransaction($processor, SqlTransactionIsolationLevel::Committed);
        $outer->query("INSERT INTO users (name, email) VALUES ('Before', 'before@example.com')");
        $first = $outer->beginTransaction();
        $child = $first->beginTransaction();
        $sibling = $outer->beginTransaction();
        $statement = $child->prepare("INSERT INTO users (name, email) VALUES ('Late', 'late@example.com')");
        $rollback = async(fn () => $first->rollback());
        $processor->rolledBack->getFuture()->await();

        try {
            $worker = (new ReflectionClass($processor))->getProperty('worker')->getValue($processor);
            $other = new TransactionConnectionProcessor($this->connection->getConfig(), $worker);
            $other->beginTransaction()->await();

            $this->assertSame(1, $other->query('SELECT 1 AS value')->await()->fetchRow()['value']);

            $other->rollbackTransaction()->await();

            $queries = [
                fn () => $outer->query("INSERT INTO users (name, email) VALUES ('Late', 'late@example.com')"),
                fn () => $sibling->execute("INSERT INTO users (name, email) VALUES (?, ?)", ['Late', 'late@example.com']),
                fn () => $statement->execute(),
            ];

            foreach ($queries as $query) {
                try {
                    $query();

                    $this->fail('Expected query to be rejected during rollback');
                } catch (SqliteTransactionException $exception) {
                    $this->assertStringContainsString('progress', $exception->getMessage());
                }
            }
        } finally {
            $processor->resume->complete();
            $rollback->await();
        }

        $this->assertFalse($child->isActive());
        $this->assertFalse($sibling->isActive());

        $outer->commit();

        $this->assertSame(1, $this->connection->query('SELECT COUNT(*) AS count FROM users')->fetchRow()['count']);

        unset($statement, $sibling, $child, $first, $outer, $processor, $other, $worker, $rollback, $this->connection);
    }

    /**
     * @test
     * @dataProvider rollbackFailureSteps
     */
    public function it_reconciles_savepoints_when_a_rollback_step_fails(string $step): void
    {
        $processor = new class ($this->connection->getConfig()) extends TransactionConnectionProcessor {
            public string|null $failOn = null;

            public function queryTransactionControl(string $query): Future
            {
                if ($this->failOn !== null && str_starts_with($query, $this->failOn)) {
                    throw new Error('Injected rollback failure');
                }

                return parent::queryTransactionControl($query);
            }
        };

        $processor->beginTransaction()->await();
        $outer = new SqliteConnectionTransaction($processor, SqlTransactionIsolationLevel::Committed);
        $parent = $outer->beginTransaction();
        $child = $parent->beginTransaction();
        $callbacks = 0;

        $parent->onRollback(function () use (&$callbacks): void {
            $callbacks++;
        });

        $processor->failOn = $step;

        try {
            $parent->rollback();
            $this->fail('Expected rollback to fail');
        } catch (Error $exception) {
            $this->assertSame('Injected rollback failure', $exception->getMessage());
        }

        $this->assertTrue($parent->isActive());
        $this->assertSame($step === 'ROLLBACK TO', $child->isActive());
        $this->assertSame(0, $callbacks);
        $this->assertSame(1, $outer->query('SELECT 1 AS value')->fetchRow()['value']);

        $processor->failOn = null;
        $parent->rollback();

        $this->assertFalse($child->isActive());
        $this->assertSame(1, $callbacks);

        $outer->rollback();

        unset($child, $parent, $outer, $processor, $this->connection);
    }

    public static function rollbackFailureSteps(): array
    {
        return [['ROLLBACK TO'], ['RELEASE']];
    }

    /** @test */
    public function it_drains_admitted_queries_before_starting_savepoint_rollback(): void
    {
        $processor = new class ($this->connection->getConfig()) extends TransactionConnectionProcessor {
            public DeferredFuture $queryCompleted;
            public DeferredFuture $resumeQuery;
            public DeferredFuture $rollbackStarted;

            public function __construct($config)
            {
                parent::__construct($config);
                $this->queryCompleted = new DeferredFuture();
                $this->resumeQuery = new DeferredFuture();
                $this->rollbackStarted = new DeferredFuture();
            }

            public function queryTransactionControl(string $query): Future
            {
                $result = parent::queryTransactionControl($query);

                if (str_starts_with($query, 'INSERT')) {
                    $this->queryCompleted->complete();
                    $this->resumeQuery->getFuture()->await();
                }

                return $result;
            }

            public function beginSavepointRollback(): void
            {
                $this->rollbackStarted->complete();
                parent::beginSavepointRollback();
            }
        };

        $processor->beginTransaction()->await();
        $outer = new SqliteConnectionTransaction($processor, SqlTransactionIsolationLevel::Committed);
        $nested = $outer->beginTransaction();
        $query = async(fn () => $nested->query("INSERT INTO users (name, email) VALUES ('Pending', 'pending@example.com')"));
        $processor->queryCompleted->getFuture()->await();
        $rollback = async(fn () => $nested->rollback());
        $processor->rollbackStarted->getFuture()->await();

        $this->assertFalse($rollback->isComplete());

        $processor->resumeQuery->complete();
        $query->await();
        $rollback->await();
        $outer->commit();

        $this->assertSame(0, $this->connection->query('SELECT COUNT(*) AS count FROM users')->fetchRow()['count']);

        unset($query, $rollback, $nested, $outer, $processor, $this->connection);
    }

    /** @test */
    public function it_forbids_cloning_an_active_transaction(): void
    {
        $transaction = $this->connection->beginTransaction();
        $transaction->query("INSERT INTO users (name, email) VALUES ('Original', 'original@example.com')");

        try {
            clone $transaction;

            $this->fail('Expected cloning to fail');
        } catch (Error $exception) {
            $this->assertStringContainsString('clone', strtolower($exception->getMessage()));
        }

        $this->assertTrue($transaction->isActive());

        $transaction->commit();

        $this->assertSame(1, $this->connection->query('SELECT COUNT(*) AS count FROM users')->fetchRow()['count']);

        unset($transaction, $this->connection);
    }

    /** @test */
    public function ending_a_transaction_does_not_release_another_operations_barrier(): void
    {
        $transaction = $this->connection->beginTransaction();
        $busy = new DeferredFuture();
        $property = (new ReflectionClass($this->connection))->getProperty('busy');
        $property->setValue($this->connection, $busy);
        $transaction->commit();

        $this->assertSame($busy, $property->getValue($this->connection));

        $busy->complete();
        $property->setValue($this->connection, null);

        unset($transaction, $this->connection);
    }

    /** @test */
    public function rollback_of_a_savepoint_invalidates_later_savepoints(): void
    {
        $outer = $this->connection->beginTransaction();
        $outer->query("INSERT INTO users (name, email) VALUES ('Before', 'before@example.com')");
        $first = $outer->beginTransaction();
        $first->query("INSERT INTO users (name, email) VALUES ('After', 'after@example.com')");
        $second = $outer->beginTransaction();
        $statement = $second->prepare('SELECT 1');
        $first->rollback();

        $this->assertFalse($first->isActive());
        $this->assertFalse($second->isActive());
        $this->assertTrue($statement->isClosed());

        $outer->commit();

        $this->assertSame(1, $this->connection->query('SELECT COUNT(*) AS count FROM users')->fetchRow()['count']);

        unset($statement, $second, $first, $outer, $this->connection);
    }

    /** @test */
    public function rollback_of_parent_recovers_from_an_abandoned_savepoint(): void
    {
        $outer = $this->connection->beginTransaction();
        $outer->query("INSERT INTO users (name, email) VALUES ('Before', 'before@example.com')");
        $parent = $outer->beginTransaction();
        $parent->query("INSERT INTO users (name, email) VALUES ('Discarded', 'discarded@example.com')");
        $child = $parent->beginTransaction();

        unset($child);

        $parent->rollback();
        $outer->commit();

        $this->assertSame('Before', $this->connection->query('SELECT name FROM users')->fetchRow()['name']);

        unset($parent, $outer, $this->connection);
    }

    /** @test */
    public function statement_is_closed_when_its_transaction_is_abandoned(): void
    {
        $transaction = $this->connection->beginTransaction();
        $statement = $transaction->prepare('SELECT 1');

        unset($transaction);
        delay(0.1);

        $this->assertTrue($statement->isClosed());

        try {
            $statement->execute();

            $this->fail('Expected a closed statement');
        } catch (Error $exception) {
            $this->assertStringContainsString('closed', $exception->getMessage());
        }

        unset($statement, $this->connection);
    }

    /** @test */
    public function it_rejects_direct_transaction_control_without_rejecting_sql_literals(): void
    {
        $outer = $this->connection->beginTransaction();
        $nested = $outer->beginTransaction();
        $id = $nested->getSavepointIdentifier();

        foreach ([" /* comment */ RELEASE SAVEPOINT {$id}", "-- comment\nROLLBACK TO {$id}", " ; SAVEPOINT manual"] as $sql) {
            try {
                $outer->query($sql);

                $this->fail('Expected transaction control SQL to be rejected');
            } catch (SqliteTransactionException $exception) {
                $this->assertStringContainsString('transaction', strtolower($exception->getMessage()));
            }
        }

        try {
            $outer->execute("RELEASE {$id}");

            $this->fail('Expected prepared transaction control SQL to be rejected');
        } catch (SqliteTransactionException $exception) {
            $this->assertStringContainsString('transaction', strtolower($exception->getMessage()));
        }

        $this->assertSame('RELEASE SAVEPOINT', $outer->query("SELECT 'RELEASE SAVEPOINT' AS value")->fetchRow()['value']);

        $nested->commit();
        $outer->rollback();

        unset($nested, $outer, $this->connection);
    }

    /** @test */
    public function it_respects_sqlite_line_comments_when_checking_transaction_control(): void
    {
        $outer = $this->connection->beginTransaction();
        $nested = $outer->beginTransaction();
        $this->assertSame(1, $outer->query("-- comment\rCOMMIT\nSELECT 1 AS value")->fetchRow()['value']);
        $this->assertSame(1, $outer->execute("-- comment\rRELEASE\nSELECT 1 AS value")->fetchRow()['value']);

        foreach (['BEGIN', 'CoMmIt', 'END', 'rollback', 'SAVEPOINT test', 'RELEASE test'] as $sql) {
            foreach (["\xEF\xBB\xBF ; /* comment */ {$sql}", "-- comment\r\n{$sql}"] as $input) {
                foreach (['query', 'execute'] as $method) {
                    try {
                        $outer->$method($input);
                        $this->fail("Expected transaction control to be rejected: {$sql}");
                    } catch (SqliteTransactionException $exception) {
                        $this->assertStringContainsString('transaction', strtolower($exception->getMessage()));
                    }
                }
            }
        }

        $nested->commit();
        $outer->rollback();
        unset($nested, $outer, $this->connection);
    }

    /** @test */
    public function it_deactivates_a_transaction_when_sqlite_has_already_rolled_it_back(): void
    {
        $this->connection->query('CREATE TABLE unique_values (value TEXT UNIQUE ON CONFLICT ROLLBACK)');
        $this->connection->query("INSERT INTO unique_values VALUES ('one')");

        $transaction = $this->connection->beginTransaction();

        try {
            $transaction->query("INSERT INTO unique_values VALUES ('one')");

            $this->fail('Expected a constraint violation');
        } catch (Error $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }

        $this->assertFalse($transaction->isActive());

    }

    /** @test */
    public function it_deactivates_a_transaction_after_a_prepared_statement_rolls_it_back(): void
    {
        $this->connection->query('CREATE TABLE unique_values (value TEXT UNIQUE ON CONFLICT ROLLBACK)');
        $this->connection->query("INSERT INTO unique_values VALUES ('one')");
        $transaction = $this->connection->beginTransaction();
        $nested = $transaction->beginTransaction();

        try {
            $nested->execute('INSERT INTO unique_values VALUES (?)', ['one']);

            $this->fail('Expected a constraint violation');
        } catch (Error $exception) {
            $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
        }

        $this->assertFalse($transaction->isActive());
        $this->assertFalse($nested->isActive());
    }

    /** @test */
    public function it_deactivates_a_transaction_when_commit_discovers_an_automatic_rollback(): void
    {
        $this->connection->query('CREATE TABLE unique_values (value TEXT UNIQUE ON CONFLICT ROLLBACK)');
        $this->connection->query("INSERT INTO unique_values VALUES ('one')");

        $transaction = $this->connection->beginTransaction();
        $processor = (new ReflectionClass($transaction))->getProperty('processor')->getValue($transaction);
        $reflection = new ReflectionClass($processor);
        $worker = $reflection->getProperty('worker')->getValue($processor);
        $id = $reflection->getProperty('transactionId')->getValue($processor);
        $result = $worker->submit(new ExecuteTransactionQuery(
            $this->connection->getConfig(),
            "INSERT INTO unique_values VALUES ('one')",
            $id,
        ))->await();

        $this->assertTrue($result->failed());
        $this->assertTrue($transaction->isActive());

        try {
            $transaction->commit();

            $this->fail('Expected commit to fail');
        } catch (Error $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }

        $this->assertFalse($transaction->isActive());
    }

    /** @test */
    public function it_rejects_committing_savepoints_out_of_order(): void
    {
        $operation = 'commit';
        $outer = $this->connection->beginTransaction();
        $first = $outer->beginTransaction();
        $second = $outer->beginTransaction();

        $callbacks = 0;

        $first->onCommit(function () use (&$callbacks) {
            $callbacks++;
        });
        $first->onRollback(function () use (&$callbacks) {
            $callbacks++;
        });
        $second->query("INSERT INTO users (name, email) VALUES ('Second', 'second@example.com')");

        try {
            $first->$operation();

            $this->fail('Expected out-of-order savepoint close to fail');
        } catch (SqliteTransactionException $exception) {
            $this->assertStringContainsString('order', $exception->getMessage());
        }

        $this->assertTrue($first->isActive());
        $this->assertTrue($second->isActive());
        $this->assertSame(0, $callbacks);

        $second->commit();
        $first->$operation();
        $outer->commit();

        $count = $this->connection->query('SELECT COUNT(*) AS count FROM users')->fetchRow()['count'];

        $this->assertSame($operation === 'commit' ? 1 : 0, $count);
        $this->assertSame(1, $callbacks);
    }

    public static function savepointCloseOperations(): array
    {
        return [['commit'], ['rollback']];
    }

    /**
     * @test
     * @dataProvider savepointCloseOperations
     */
    public function it_keeps_the_savepoint_stack_consistent_when_creation_and_closure_overlap(string $operation): void
    {
        $outer = $this->connection->beginTransaction();
        $first = $outer->beginTransaction();

        $creation = async(fn () => $outer->beginTransaction());
        $closure = async(function () use ($first, $operation): bool {
            try {
                $first->$operation();

                return true;
            } catch (SqliteTransactionException) {
                return false;
            }
        });

        $second = $creation->await();
        $closed = $closure->await();

        $this->assertFalse($closed);
        $this->assertTrue($first->isActive());
        $this->assertTrue($second->isActive());

        $second->commit();
        $first->$operation();
        $outer->rollback();
        unset($second, $first, $outer, $creation, $closure, $this->connection);
    }

    /**
     * @test
     * @dataProvider savepointCloseOperations
     */
    public function it_rejects_creation_while_a_savepoint_is_closing(string $operation): void
    {
        $outer = $this->connection->beginTransaction();
        $first = $outer->beginTransaction();
        $closure = async(fn () => $first->$operation());
        $creation = async(function () use ($outer): bool {
            try {
                $outer->beginTransaction();

                return true;
            } catch (SqliteTransactionException) {
                return false;
            }
        });

        $closure->await();
        $this->assertFalse($creation->await());
        $this->assertFalse($first->isActive());
        $next = $outer->beginTransaction();
        $next->commit();
        $outer->rollback();
        unset($next, $first, $outer, $creation, $closure, $this->connection);
    }

    /** @test */
    public function it_rejects_closing_the_outer_transaction_while_a_savepoint_is_opening(): void
    {
        $outer = $this->connection->beginTransaction();
        $creation = async(fn () => $outer->beginTransaction());
        $closure = async(function () use ($outer): bool {
            try {
                $outer->close();

                return true;
            } catch (SqliteTransactionException) {
                return false;
            }
        });

        $nested = $creation->await();
        $this->assertFalse($closure->await());
        $nested->commit();
        $outer->rollback();
        unset($nested, $outer, $creation, $closure, $this->connection);
    }

    /** @test */
    public function it_rolls_back_an_abandoned_transaction(): void
    {
        $transaction = $this->connection->beginTransaction();
        $transaction->query("INSERT INTO users (name, email) VALUES ('Abandoned', 'a@example.com')");

        unset($transaction);
        delay(0.1);

        $next = $this->connection->beginTransaction();
        $next->query("INSERT INTO users (name, email) VALUES ('Saved', 'b@example.com')");
        $next->commit();

        $rows = $this->connection->query('SELECT name FROM users')->fetchRow();

        $this->assertSame('Saved', $rows['name']);
    }

    /** @test */
    public function it_keeps_the_outer_transaction_alive_while_a_savepoint_exists(): void
    {
        $outer = $this->connection->beginTransaction();
        $nested = $outer->beginTransaction();

        unset($outer);
        delay(0.1);

        $nested->query("INSERT INTO users (name, email) VALUES ('Nested', 'n@example.com')");
        $nested->commit();

        unset($nested);
        delay(0.1);

        $this->assertSame(0, $this->connection->query('SELECT COUNT(*) AS count FROM users')->fetchRow()['count']);
    }

    /** @test */
    public function it_marks_a_savepoint_inactive_when_the_outer_transaction_ends(): void
    {
        $outer = $this->connection->beginTransaction();
        $nested = $outer->beginTransaction();
        $outer->rollback();

        $this->assertFalse($nested->isActive());
    }

    /** @test */
    public function it_allows_rollback_after_a_failed_deferred_constraint_commit(): void
    {
        $this->connection->query('CREATE TABLE parent_records (id INTEGER PRIMARY KEY)');
        $this->connection->query('CREATE TABLE child_records (parent_id INTEGER REFERENCES parent_records(id) DEFERRABLE INITIALLY DEFERRED)');

        $transaction = $this->connection->beginTransaction();
        $transaction->query('INSERT INTO child_records VALUES (123)');

        try {
            $transaction->commit();

            $this->fail('Expected the deferred constraint to fail');
        } catch (Error $exception) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }

        $this->assertTrue($transaction->isActive());

        $transaction->rollback();

        $this->assertFalse($transaction->isActive());
        $this->assertSame(0, $this->connection->query('SELECT COUNT(*) AS count FROM child_records')->fetchRow()['count']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->getConnection();

        $this->connection->query("DROP TABLE IF EXISTS users");
        $this->connection->query("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL
            )
        ");
    }

    /** @test */
    public function it_begins_and_commits_transaction(): void
    {
        /** @var SqliteConnectionTransaction $transaction */
        $transaction = $this->connection->beginTransaction();

        $this->assertTrue($transaction->isActive());
        $this->assertNull($transaction->getSavepointIdentifier());

        $counter = 0;

        $transaction->onCommit(function () use (&$counter) {
            $counter++;
        });

        $transaction->query("INSERT INTO users (name, email) VALUES ('Alice', 'alice@example.com')");
        $transaction->query("INSERT INTO users (name, email) VALUES ('Bob', 'bob@example.com')");

        $transaction->commit();

        $this->assertFalse($transaction->isActive());
        $this->assertEquals(1, $counter);
        $result = $this->connection->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();

        $this->assertEquals(2, $row['count']);
    }

    /** @test */
    public function it_can_rollback_transaction(): void
    {
        $this->connection->query("INSERT INTO users (name, email) VALUES ('Charlie', 'charlie@example.com')");

        $transaction = $this->connection->beginTransaction();

        $transaction->query("INSERT INTO users (name, email) VALUES ('Dave', 'dave@example.com')");
        $transaction->query("INSERT INTO users (name, email) VALUES ('Eve', 'eve@example.com')");

        $transaction->rollback();

        $this->assertFalse($transaction->isActive());

        $result = $this->connection->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();

        $this->assertEquals(1, $row['count']);
    }

    /** @test */
    public function it_maintains_isolation_between_queries(): void
    {
        $this->connection->query("INSERT INTO users (name, email) VALUES ('Frank', 'frank@example.com')");

        $transaction = $this->connection->beginTransaction();

        $transaction->query("INSERT INTO users (name, email) VALUES ('Grace', 'grace@example.com')");

        $result = $transaction->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();

        $this->assertEquals(2, $row['count']);

        $transaction->commit();

        $result = $this->connection->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();

        $this->assertEquals(2, $row['count']);
    }

    /** @test */
    public function it_releases_busy_lock_after_commit(): void
    {
        $transaction1 = $this->connection->beginTransaction();

        $transaction1->query("INSERT INTO users (name, email) VALUES ('User1', 'user1@example.com')");
        $transaction1->commit();

        $transaction2 = $this->connection->beginTransaction();

        $this->assertTrue($transaction2->isActive());

        $transaction2->rollback();
    }

    /** @test */
    public function it_releases_busy_lock_after_rollback(): void
    {
        $transaction1 = $this->connection->beginTransaction();
        $transaction1->query("INSERT INTO users (name, email) VALUES ('User2', 'user2@example.com')");
        $transaction1->rollback();

        $transaction2 = $this->connection->beginTransaction();

        $this->assertTrue($transaction2->isActive());

        $transaction2->commit();
    }

    /** @test */
    public function it_respects_transaction_isolation_level(): void
    {
        // DEFERRED (default)
        $this->connection->setTransactionIsolation(SqlTransactionIsolationLevel::Committed);
        $transaction = $this->connection->beginTransaction();

        $this->assertEquals(SqlTransactionIsolationLevel::Committed, $transaction->getTransactionIsolation());

        $transaction->rollback();

        // IMMEDIATE
        $this->connection->setTransactionIsolation(SqlTransactionIsolationLevel::Repeatable);
        $transaction = $this->connection->beginTransaction();

        $this->assertEquals(SqlTransactionIsolationLevel::Repeatable, $transaction->getTransactionIsolation());

        $transaction->rollback();

        // EXCLUSIVE
        $this->connection->setTransactionIsolation(SqlTransactionIsolationLevel::Serializable);
        $transaction = $this->connection->beginTransaction();

        $this->assertEquals(SqlTransactionIsolationLevel::Serializable, $transaction->getTransactionIsolation());

        $transaction->rollback();
    }

    /** @test */
    public function it_executes_queries_outside_transaction_after_transaction(): void
    {
        $transaction = $this->connection->beginTransaction();
        $transaction->query("INSERT INTO users (name, email) VALUES ('Test', 'test@example.com')");
        $transaction->commit();

        $result = $this->connection->query("SELECT * FROM users WHERE name = 'Test'");
        $row = $result->fetchRow();

        $this->assertEquals('Test', $row['name']);
        $this->assertEquals('test@example.com', $row['email']);
    }

    /** @test */
    public function it_handles_multiple_operations_in_single_transaction(): void
    {
        $transaction = $this->connection->beginTransaction();

        for ($i = 1; $i <= 5; $i++) {
            $transaction->query("INSERT INTO users (name, email) VALUES ('User$i', 'user$i@example.com')");
        }

        $transaction->query("UPDATE users SET email = 'updated@example.com' WHERE name = 'User1'");

        $transaction->query("DELETE FROM users WHERE name = 'User5'");

        $transaction->commit();

        $result = $this->connection->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();
        $this->assertEquals(4, $row['count']); // 5 inserts - 1 delete

        $result = $this->connection->query("SELECT email FROM users WHERE name = 'User1'");
        $row = $result->fetchRow();
        $this->assertEquals('updated@example.com', $row['email']);
    }

    /** @test */
    public function it_allows_prepared_statements_in_transaction(): void
    {
        $transaction = $this->connection->beginTransaction();

        $stmt = $transaction->prepare("INSERT INTO users (name, email) VALUES (?, ?)");
        $stmt->execute(['Alice', 'alice@example.com']);
        $stmt->execute(['Bob', 'bob@example.com']);

        $transaction->commit();

        $result = $this->connection->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();

        $this->assertEquals(2, $row['count']);
    }

    /** @test */
    public function it_allows_select_prepared_statements_in_transaction(): void
    {
        $this->connection->query("INSERT INTO users (name, email) VALUES ('Charlie', 'charlie@example.com')");
        $transaction = $this->connection->beginTransaction();

        $stmt = $transaction->prepare("SELECT * FROM users WHERE name = ?");
        $result = $stmt->execute(['Charlie']);
        $row = $result->fetchRow();

        $this->assertEquals('Charlie', $row['name']);
        $this->assertEquals('charlie@example.com', $row['email']);

        $transaction->rollback();
    }

    /** @test */
    public function it_supports_nested_transactions_with_savepoints(): void
    {
        $transaction = $this->connection->beginTransaction();

        $transaction->query("INSERT INTO users (name, email) VALUES ('Outer', 'outer@example.com')");

        $nested = $transaction->beginTransaction();
        $nested->query("INSERT INTO users (name, email) VALUES ('Inner', 'inner@example.com')");

        $nested->rollback();

        $this->assertTrue($transaction->isActive());

        $result = $transaction->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();

        $this->assertEquals(1, $row['count']);

        $transaction->commit();

        $result = $this->connection->query("SELECT name FROM users");

        $names = [];

        while ($row = $result->fetchRow()) {
            $names[] = $row['name'];
        }

        $this->assertContains('Outer', $names);
        $this->assertNotContains('Inner', $names);
    }

    /** @test */
    public function it_commits_nested_transactions_independently(): void
    {
        $transaction = $this->connection->beginTransaction();
        $transaction->query("INSERT INTO users (name, email) VALUES ('Outer', 'outer@example.com')");

        $nested = $transaction->beginTransaction();
        $nested->query("INSERT INTO users (name, email) VALUES ('Inner', 'inner@example.com')");
        $nested->commit();

        $result = $transaction->query("SELECT COUNT(*) as count FROM users");
        $row = $result->fetchRow();
        $this->assertEquals(2, $row['count']);

        $transaction->commit();

        $result = $this->connection->query("SELECT name FROM users");

        $names = [];

        while ($row = $result->fetchRow()) {
            $names[] = $row['name'];
        }

        $this->assertContains('Outer', $names);
        $this->assertContains('Inner', $names);
    }

    /** @test */
    public function it_allows_multiple_levels_of_nested_transactions(): void
    {
        $outer = $this->connection->beginTransaction();
        $outer->query("INSERT INTO users (name, email) VALUES ('Level1', 'l1@example.com')");

        $mid = $outer->beginTransaction();
        $mid->query("INSERT INTO users (name, email) VALUES ('Level2', 'l2@example.com')");

        $inner = $mid->beginTransaction();
        $inner->query("INSERT INTO users (name, email) VALUES ('Level3', 'l3@example.com')");

        $inner->rollback();

        $result = $mid->query("SELECT name FROM users");

        $names = [];

        while ($row = $result->fetchRow()) {
            $names[] = $row['name'];
        }

        $this->assertContains('Level1', $names);
        $this->assertContains('Level2', $names);
        $this->assertNotContains('Level3', $names);

        $mid->commit();

        $outer->commit();

        $result = $this->connection->query("SELECT name FROM users");

        $names = [];

        while ($row = $result->fetchRow()) {
            $names[] = $row['name'];
        }

        $this->assertContains('Level1', $names);
        $this->assertContains('Level2', $names);
        $this->assertNotContains('Level3', $names);
    }

    /**
     * @test
     */
    public function it_waits_when_begin_transaction_and_connection_is_busy(): void
    {
        $reflection = new ReflectionClass($this->connection);
        $busyProperty = $reflection->getProperty('busy');
        $busyProperty->setAccessible(true);

        $deferred = new DeferredFuture();
        $busyProperty->setValue($this->connection, $deferred);

        $start = microtime(true);

        $future = async(function () {
            return $this->connection->beginTransaction();
        });

        delay(0.5);

        $deferred->complete();
        $busyProperty->setValue($this->connection, null);

        $transaction = $future->await();
        $elapsed = microtime(true) - $start;

        $this->assertGreaterThanOrEqual(0.5, $elapsed, 'beginTransaction did not wait for busy connection to be released');
        $this->assertTrue($transaction->isActive());

        $transaction->rollback();
    }

    /**
     * @test
     */
    public function it_throws_if_commit_on_inactive_transaction(): void
    {
        $this->expectException(SqliteTransactionException::class);

        $transaction = $this->connection->beginTransaction();
        $transaction->commit();

        // Second commit should throw
        $transaction->commit();
    }
}
