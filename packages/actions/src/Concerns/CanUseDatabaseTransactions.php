<?php

namespace Filament\Actions\Concerns;

use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Throwable;

trait CanUseDatabaseTransactions
{
    protected bool | Closure $hasDatabaseTransactions = false;

    protected bool $hasLostDatabaseTransaction = false;

    public function databaseTransaction(bool | Closure $condition = true): static
    {
        $this->hasDatabaseTransactions = $condition;

        return $this;
    }

    public function hasDatabaseTransactions(): bool
    {
        return (bool) $this->evaluate($this->hasDatabaseTransactions);
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->hasDatabaseTransactions()) {
            return;
        }

        DB::beginTransaction();
    }

    public function commitDatabaseTransaction(): void
    {
        if (! $this->hasDatabaseTransactions()) {
            return;
        }

        DB::commit();
    }

    public function rollBackDatabaseTransaction(): void
    {
        if (! $this->hasDatabaseTransactions()) {
            return;
        }

        DB::rollBack();
    }

    /**
     * PostgreSQL aborts the whole transaction when a query fails, even if the exception is caught.
     * A savepoint allows the action to continue with the other records.
     *
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function withDatabaseSavepoint(Closure $callback): mixed
    {
        $this->hasLostDatabaseTransaction = false;

        $transactionLevel = DB::transactionLevel();

        if (! $transactionLevel) {
            return $callback();
        }

        try {
            return DB::transaction($callback);
        } catch (Throwable $exception) {
            // MySQL rolls back the entire transaction on a deadlock, and a lost connection or a failed savepoint rollback ends it.
            $this->hasLostDatabaseTransaction = ($exception instanceof DeadlockException) || (DB::transactionLevel() !== $transactionLevel);

            throw $exception;
        }
    }

    /**
     * Once the transaction is lost, the action must not continue with the other records,
     * since they would be saved without it, and the previous records may already be rolled back or committed.
     *
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function hasLostDatabaseTransaction(): bool
    {
        return $this->hasLostDatabaseTransaction;
    }
}
