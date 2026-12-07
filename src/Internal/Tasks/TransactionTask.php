<?php

declare(strict_types=1);

namespace Phenix\Sqlite\Internal\Tasks;

use PDO;
use Phenix\Sqlite\Internal\Exceptions\SqliteTransactionException;
use Phenix\Sqlite\SqliteConfig;
use Throwable;

class TransactionTask extends ConnectDatabase
{
    public function __construct(SqliteConfig $config, protected string $transactionId)
    {
        parent::__construct($config);
    }

    protected function connect(): PDO
    {
        if (isset($GLOBALS['sqlite_transactions'][$this->transactionId])) {
            return $GLOBALS['sqlite_transactions'][$this->transactionId];
        }

        if (! $this instanceof BeginTransaction) {
            $operation = match (true) {
                $this instanceof CommitTransaction => ' to commit',
                $this instanceof RollbackTransaction => ' to rollback',
                default => '',
            };

            throw new SqliteTransactionException("No active transaction{$operation}");
        }

        return $GLOBALS['sqlite_transactions'][$this->transactionId] = parent::connect();
    }

    protected function closeConnection(): void
    {
        unset($GLOBALS['sqlite_transactions'][$this->transactionId]);
    }

    protected function transactionResult(Result $result, PDO|null $pdo): Result
    {
        $active = false;

        if ($pdo !== null) {
            try {
                $pdo->exec('BEGIN');
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                $active = $pdo->inTransaction();
            }
        }

        if (! $active) {
            $this->closeConnection();
        }

        return $result->withTransactionActive($active);
    }
}
