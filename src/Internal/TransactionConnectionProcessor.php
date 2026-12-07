<?php

declare(strict_types=1);

namespace Phenix\Sqlite\Internal;

use Amp\Future;
use Phenix\Sqlite\Internal\Exceptions\SqliteTransactionException;
use Phenix\Sqlite\Internal\Tasks\ExecuteTransactionQuery;
use Phenix\Sqlite\Internal\Tasks\Result;

class TransactionConnectionProcessor extends ConnectionProcessor
{
    private bool $transactionActive = true;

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

    public function popSavepoint(): void
    {
        array_pop($this->savePoints);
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
        return $this->executeQuery(new ExecuteTransactionQuery($this->config, $query, $this->transactionId));
    }

    public function execute(string $sql, array $params = []): Future
    {
        return $this->executeQuery(new Tasks\ExecuteTransactionStatement($this->config, $sql, $params, $this->transactionId));
    }
}
