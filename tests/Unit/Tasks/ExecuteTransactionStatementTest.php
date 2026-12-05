<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use Amp\Cancellation;
use Amp\Sync\Channel;
use Phenix\Sqlite\Internal\Tasks\BeginTransaction;
use Phenix\Sqlite\Internal\Tasks\ExecuteQuery;
use Phenix\Sqlite\Internal\Tasks\ExecuteTransactionStatement;
use Phenix\Sqlite\SqliteConfig;
use Tests\TestCase;

class ExecuteTransactionStatementTest extends TestCase
{
    /**
     * @test
     */
    public function it_executes_transaction_statement(): void
    {
        $config = SqliteConfig::fromPath($this->getDatabasePath());

        $create = new ExecuteQuery($config, 'CREATE TABLE test (id INTEGER PRIMARY KEY)', []);
        $create->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $begin = new BeginTransaction($config, 'test');
        $begin->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $task = new ExecuteTransactionStatement($config, 'INSERT INTO test (id) VALUES (1)', [], 'test');
        $result = $task->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $this->assertTrue($result->isSuccess());
    }

    /**
     * @test
     */
    public function it_returns_failure_on_invalid_statement(): void
    {
        $config = SqliteConfig::fromPath($this->getDatabasePath());

        $begin = new BeginTransaction($config, 'test');
        $begin->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $task = new ExecuteTransactionStatement($config, 'INVALID STATEMENT', [], 'test');
        $result = $task->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $this->assertFalse($result->isSuccess());
    }

    /**
     * @test
     */
    public function it_fails_when_no_transaction_active(): void
    {
        $config = SqliteConfig::fromPath($this->getDatabasePath());
        $task = new ExecuteTransactionStatement($config, 'INSERT INTO test (id) VALUES (1)', [], 'test');

        $result = $task->run($this->createMock(Channel::class), $this->createMock(Cancellation::class));

        $this->assertFalse($result->isSuccess());
    }
}
