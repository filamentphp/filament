<?php

namespace Filament\Actions;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** @internal */
class ActionInterrupted extends RuntimeException
{
    /** @param 'halt' | 'cancel' | 'failure' | 'partialSuccess' | 'unknown' $outcome */
    public function __construct(
        public string $outcome,
        public bool $rollBack,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    /** @return array{outcome: string, message?: string} */
    public function response(Request $request): array
    {
        $feedback = ['outcome' => $this->outcome, ...($this->getMessage() === '' ? [] : ['message' => $this->getMessage()])];

        if (in_array($this->outcome, ['partialSuccess', 'unknown'], true)) {
            // Middleware can own the transaction even when the action doesn't start one.
            if (array_any(DB::getConnections(), static fn (mixed $connection): bool => $connection instanceof ConnectionInterface && $connection->transactionLevel() > 0)) {
                $feedback = ['outcome' => 'unknown', 'message' => 'The transaction has not committed yet. Check the result before continuing.'];
            }

            $request->attributes->set('filament.actionFeedback', $feedback);
        }

        return $feedback;
    }
}
