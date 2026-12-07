<?php

declare(strict_types=1);

namespace Phenix\Sqlite\Internal\Tasks;

use Amp\Cancellation;
use Amp\Sync\Channel;
use Phenix\Sqlite\SqliteConfig;
use Throwable;

class ExecuteTransactionStatement extends TransactionTask
{
    /**
     * @param SqliteConfig $config
     * @param string $sql
     * @param array<mixed> $params
     */
    public function __construct(
        SqliteConfig $config,
        protected string $sql,
        protected array $params,
        string $transactionId,
    ) {
        parent::__construct($config, $transactionId);
    }

    public function run(Channel $channel, Cancellation $cancellation): Result
    {
        try {
            $pdo = $this->connect();

            if (! $pdo->inTransaction()) {
                return $this->transactionResult(Result::failure(message: "Not in a transaction, cannot execute prepared statement: {$this->sql}"), $pdo);
            }

            return $this->transactionResult($this->execute($pdo, $this->sql, $this->params), $pdo);
        } catch (Throwable $e) {
            return $this->transactionResult(Result::failure(message: $e->getMessage()), $pdo ?? null);
        }
    }
}
