<?php

declare(strict_types=1);

namespace Phenix\Sqlite\Internal;

use Amp\ForbidCloning;
use Amp\Sql\SqlTransactionIsolation;
use Closure;
use Phenix\Sqlite\Contracts\SqliteResult;
use Phenix\Sqlite\Contracts\SqliteStatement;
use Phenix\Sqlite\Contracts\SqliteTransaction;
use Phenix\Sqlite\Internal\Exceptions\SqliteTransactionException;
use Revolt\EventLoop;
use Throwable;
use WeakReference;

class SqliteConnectionTransaction implements SqliteTransaction
{
    use ForbidCloning;

    private bool $active = true;

    /** @var list<Closure():void> */
    private array $onCommitCallbacks = [];

    /** @var list<Closure():void> */
    private array $onRollbackCallbacks = [];

    public function __construct(
        private readonly TransactionConnectionProcessor $processor,
        private readonly SqlTransactionIsolation $isolation,
        private readonly string|null $savepointId = null,
        private readonly self|null $parent = null,
    ) {
    }

    public function query(string $sql): SqliteResult
    {
        if (! $this->isActive()) {
            $this->throwTransactionException();
        }

        return $this->processor->query($sql)->await();
    }

    public function prepare(string $sql): SqliteStatement
    {
        if (! $this->isActive()) {
            $this->throwTransactionException();
        }

        return new SqliteConnectionStatement(
            processor: $this->processor,
            sql: $sql,
            parameterCount: $this->processor->countParameters($sql),
            columnDefinitions: [],
            transaction: WeakReference::create($this),
        );
    }

    public function execute(string $sql, array $params = []): SqliteResult
    {
        $statement = $this->prepare($sql);

        return $statement->execute($params);
    }

    public function beginTransaction(): SqliteTransaction
    {
        if (! $this->isActive()) {
            $this->throwTransactionException();
        }

        $this->processor->beginTransactionOperation();

        try {
            $savepointId = 'sp_' . uniqid();
            $this->processor->queryTransactionControl("SAVEPOINT {$savepointId}")->await();
            $this->processor->pushSavepoint($savepointId);

            return new self(
                $this->processor,
                $this->isolation,
                $savepointId,
                $this,
            );
        } finally {
            $this->processor->endTransactionOperation();
        }
    }

    public function commit(): void
    {
        if (! $this->isActive()) {
            $this->throwTransactionException();
        }

        $this->processor->beginTransactionOperation();

        try {
            if ($this->savepointId !== null) {
                $this->processor->assertCurrentSavepoint($this->savepointId);
                $this->processor->queryTransactionControl("RELEASE SAVEPOINT {$this->savepointId}")->await();
                $this->processor->popSavepoint($this->savepointId);
            } else {
                $this->processor->commitTransaction()->await();
            }

            $this->active = false;
        } finally {
            $this->processor->endTransactionOperation();
        }

        foreach ($this->onCommitCallbacks as $callback) {
            $callback();
        }
    }

    public function rollback(): void
    {
        if (! $this->isActive()) {
            $this->throwTransactionException();
        }

        $this->processor->beginTransactionOperation();

        try {
            if ($this->savepointId !== null) {
                $this->processor->beginSavepointRollback();
                $this->processor->queryTransactionControl("ROLLBACK TO SAVEPOINT {$this->savepointId}")->await();
                $this->processor->discardSavepointsAfter($this->savepointId);
                $this->processor->queryTransactionControl("RELEASE SAVEPOINT {$this->savepointId}")->await();
                $this->processor->popSavepoint($this->savepointId);
            } else {
                try {
                    $this->processor->rollbackTransaction()->await();
                } finally {
                    $this->active = false;
                }
            }

            $this->active = false;
        } finally {
            if ($this->savepointId !== null) {
                $this->processor->endSavepointRollback();
            }
            $this->processor->endTransactionOperation();
        }

        foreach ($this->onRollbackCallbacks as $callback) {
            $callback();
        }
    }

    public function isActive(): bool
    {
        return $this->active
            && $this->processor->isTransactionActive()
            && ($this->savepointId === null || $this->processor->hasSavepoint($this->savepointId))
            && ($this->parent === null || $this->parent->isActive());
    }

    public function getTransactionIsolation(): SqlTransactionIsolation
    {
        return $this->isolation;
    }

    public function getIsolation(): SqlTransactionIsolation
    {
        return $this->getTransactionIsolation();
    }

    public function getSavepointIdentifier(): string|null
    {
        return $this->savepointId;
    }

    public function onCommit(Closure $onCommit): void
    {
        $this->onCommitCallbacks[] = $onCommit;
    }

    public function onRollback(Closure $onRollback): void
    {
        $this->onRollbackCallbacks[] = $onRollback;
    }

    public function isClosed(): bool
    {
        return $this->processor->isClosed();
    }

    public function getLastUsedAt(): int
    {
        return $this->processor->getLastUsedAt();
    }

    public function close(): void
    {
        if ($this->isActive()) {
            $this->rollback();
        }
    }

    public function onClose(Closure $onClose): void
    {
        $this->processor->onClose($onClose);
    }

    public function __destruct()
    {
        if (! $this->isActive() || $this->savepointId !== null) {
            return;
        }

        $processor = $this->processor;
        EventLoop::queue(static function () use ($processor): void {
            try {
                $processor->rollbackTransaction()->await();
            } catch (Throwable) {
                // Destructors cannot report cleanup failures to their caller.
            }
        });
    }

    protected function throwTransactionException(): never
    {
        throw new SqliteTransactionException('Transaction is not active');
    }
}
