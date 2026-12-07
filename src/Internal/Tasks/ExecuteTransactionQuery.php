<?php

declare(strict_types=1);

namespace Phenix\Sqlite\Internal\Tasks;

use Amp\Cancellation;
use Amp\Sync\Channel;
use Phenix\Sqlite\SqliteConfig;
use Throwable;

class ExecuteTransactionQuery extends TransactionTask
{
    public function __construct(
        SqliteConfig $config,
        private readonly string $sql,
        string $transactionId,
    ) {
        parent::__construct($config, $transactionId);
    }

    public function run(Channel $channel, Cancellation $cancellation): Result
    {
        try {
            $pdo = $this->connect();

            if (! $pdo->inTransaction()) {
                return $this->transactionResult(Result::failure(null, 'Not in a transaction - cannot execute transaction query'), $pdo);
            }

            return $this->transactionResult($this->query($pdo, $this->sql), $pdo);
        } catch (Throwable $e) {
            return $this->transactionResult(Result::failure(null, $e->getMessage()), $pdo ?? null);
        }
    }
}
