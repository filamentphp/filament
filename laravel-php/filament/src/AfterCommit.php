<?php

namespace Filament;

use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** @internal */
class AfterCommit
{
    public static function singleTransaction(): ?DatabaseTransactionRecord
    {
        // Check before queuing too: Laravel's `afterCommit()` picks the latest transaction across all connections.
        /** @var DatabaseTransactionsManager $transactions */
        $transactions = app('db.transactions');
        $pending = $transactions->callbackApplicableTransactions();

        if ($pending->unique('connection')->count() > 1) {
            throw new LogicException('Multiple connections have open transactions. Broadcast after the transactions finish.');
        }

        return $pending->last();
    }

    public static function run(Model | string $subject, Closure $callback): void
    {
        if ($subject instanceof Model) {
            /** @var DatabaseTransactionsManager $transactions */
            $transactions = app('db.transactions');
            $connection = $subject->getConnection()->getName();
            $transaction = $transactions->callbackApplicableTransactions()->last(static fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection);
        } else {
            $transaction = self::singleTransaction();
        }

        if ($transaction) {
            $transaction->addCallback($callback);

            return;
        }

        $callback();
    }
}
