<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use Amp\Cancellation;
use Amp\Sync\Channel;
use Exception;
use PDO;
use Phenix\Sqlite\Internal\Tasks\BeginTransaction;
use Phenix\Sqlite\Internal\Tasks\CommitTransaction;
use Phenix\Sqlite\SqliteConfig;
use Tests\TestCase;

class CommitTransactionTest extends TestCase
{
    /**
     * @test
     */
    public function it_commits_transaction(): void
    {
        $config = SqliteConfig::fromPath($this->getDatabasePath());

        $beginTask = new BeginTransaction($config, 'test');
        $beginTask->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $task = new CommitTransaction($config, 'test');
        $result = $task->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->output()['committed'] ?? false);
    }

    /**
     * @test
     */
    public function it_returns_failure_when_when_exception_is_thrown(): void
    {
        $config = SqliteConfig::fromPath($this->getDatabasePath());

        $beginTask = new BeginTransaction($config, 'test');
        $beginTask->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $task = new class ($config, 'test') extends CommitTransaction {
            protected function connect(): PDO
            {
                throw new Exception('Error committing transaction');
            }
        };

        $result = $task->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $this->assertTrue($result->failed());
        $this->assertStringContainsString('Error committing transaction', $result->message() ?? '');
    }

    /**
     * @test
     */
    public function it_returns_failure_when_no_transaction_is_active(): void
    {
        $config = SqliteConfig::fromPath($this->getDatabasePath());

        $task = new CommitTransaction($config, 'test');
        $result = $task->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $this->assertTrue($result->failed());
        $this->assertStringContainsString('No active transaction to commit', $result->message() ?? '');
    }

    /** @test */
    public function it_reports_inactive_when_sqlite_rolled_back_before_commit(): void
    {
        $config = SqliteConfig::fromPath($this->getDatabasePath());
        $channel = $this->createMock(Channel::class);
        $cancellation = $this->createMock(Cancellation::class);

        (new BeginTransaction($config, 'already-rolled-back'))->run($channel, $cancellation);

        $pdo = $GLOBALS['sqlite_transactions']['already-rolled-back'];
        $pdo->exec('ROLLBACK');

        $result = (new CommitTransaction($config, 'already-rolled-back'))->run($channel, $cancellation);

        $this->assertTrue($result->failed());
        $this->assertFalse($result->transactionActive());
        $this->assertArrayNotHasKey('already-rolled-back', $GLOBALS['sqlite_transactions']);
    }
}
