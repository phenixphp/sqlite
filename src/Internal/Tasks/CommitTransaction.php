<?php

declare(strict_types=1);

namespace Phenix\Sqlite\Internal\Tasks;

use Amp\Cancellation;
use Amp\Sync\Channel;
use Throwable;

class CommitTransaction extends TransactionTask
{
    public function run(Channel $channel, Cancellation $cancellation): Result
    {
        try {
            $dbPath = $this->config->getPath();

            $pdo = $this->connect();

            if (! $pdo->inTransaction()) {
                $this->closeConnection();

                return $this->transactionResult(Result::failure(null, sprintf(
                    'No active transaction to commit (db = %s)',
                    $dbPath
                )), $pdo);
            }

            $pdo->commit();

            $this->closeConnection();

            return $this->transactionResult(Result::success(['committed' => true]), $pdo);
        } catch (Throwable $e) {
            if (! isset($pdo) || ! $pdo->inTransaction()) {
                $this->closeConnection();
            }

            return $this->transactionResult(Result::failure(null, $e->getMessage() . ' [DB: ' . ($dbPath ?? 'unknown') . ']'), $pdo ?? null);
        }
    }
}
