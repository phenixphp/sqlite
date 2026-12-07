<?php

declare(strict_types=1);

namespace Phenix\Sqlite\Internal;

use Amp\Future;
use Phenix\Sqlite\Internal\Exceptions\SqliteTransactionException;
use Phenix\Sqlite\Internal\Tasks\ExecuteTransactionQuery;
use Phenix\Sqlite\Internal\Tasks\Result;

use function array_search;
use function array_slice;
use function in_array;

class TransactionConnectionProcessor extends ConnectionProcessor
{
    private bool $transactionActive = true;

    private bool $transactionOperationPending = false;

    /** @var list<string> */
    private array $savePoints = [];

    public function pushSavepoint(string $id): void
    {
        $this->savePoints[] = $id;
    }

    public function assertCurrentSavepoint(string $id): void
    {
        if (end($this->savePoints) !== $id) {
            throw new SqliteTransactionException('Savepoints must be closed in reverse order');
        }
    }

    public function popSavepoint(string $id): void
    {
        $this->assertCurrentSavepoint($id);
        array_pop($this->savePoints);
    }

    public function hasSavepoint(string $id): bool
    {
        return in_array($id, $this->savePoints, true);
    }

    public function discardSavepointsFrom(string $id): void
    {
        $index = array_search($id, $this->savePoints, true);

        if ($index === false) {
            throw new SqliteTransactionException('Savepoint is not active');
        }

        $this->savePoints = array_slice($this->savePoints, 0, $index);
    }

    public function beginTransactionOperation(): void
    {
        if ($this->transactionOperationPending) {
            throw new SqliteTransactionException('Another transaction operation is already in progress');
        }

        $this->transactionOperationPending = true;
    }

    public function endTransactionOperation(): void
    {
        $this->transactionOperationPending = false;
    }

    public function isTransactionActive(): bool
    {
        return $this->transactionActive;
    }

    protected function observeTransactionResult(Result $result): void
    {
        if ($result->transactionActive() === false) {
            $this->transactionActive = false;
        }
    }

    /**
     * @return Future<SqliteConnectionResult>
     */
    public function query(string $query): Future
    {
        $this->assertUserSql($query);

        return $this->queryTransactionControl($query);
    }

    public function queryTransactionControl(string $query): Future
    {
        return $this->executeQuery(new ExecuteTransactionQuery($this->config, $query, $this->transactionId));
    }

    public function execute(string $sql, array $params = []): Future
    {
        $this->assertUserSql($sql);

        return $this->executeQuery(new Tasks\ExecuteTransactionStatement($this->config, $sql, $params, $this->transactionId));
    }

    private function assertUserSql(string $sql): void
    {
        // PDO SQLite executes only the first statement in query() and prepare().
        $result = preg_match('~\A(?:[\s;]|\xEF\xBB\xBF|--[^\n]*\n|/\*.*?\*/)*(?:BEGIN|COMMIT|END|ROLLBACK|SAVEPOINT|RELEASE)\b~is', $sql);

        if ($result === false) {
            throw new SqliteTransactionException('Failed to validate transaction SQL');
        }

        if ($result === 1) {
            throw new SqliteTransactionException('Transaction control SQL must use the transaction API');
        }
    }
}
