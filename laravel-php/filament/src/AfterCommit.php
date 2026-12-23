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
    public static function run(Model | string $subject, Closure $callback): void
    {
        // `afterCommit()` alone attaches to the latest transaction, even on a different connection.
        /** @var DatabaseTransactionsManager $transactions */
        $transactions = app('db.transactions');
        $pending = $transactions->callbackApplicableTransactions();

        if ($subject instanceof Model) {
            $connection = $subject->getConnection()->getName();
            $transaction = $pending->last(static fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection);
        } else {
            if ($pending->unique('connection')->count() > 1) {
                throw new LogicException('Multiple connections have open transactions. Broadcast the subject key after the transactions finish.');
            }

            $transaction = $pending->last();
        }

        if ($transaction) {
            $transaction->addCallback($callback);

            return;
        }

        $callback();
    }
}
