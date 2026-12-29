<?php

namespace Filament\Actions;

use Filament\Localization;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** @internal */
class ActionInterrupted extends RuntimeException
{
    /** @param 'halt' | 'cancel' | 'failure' | 'partialSuccess' | 'unknown' | 'accepted' $outcome */
    public function __construct(
        public string $outcome,
        public bool $rollBack,
        string $message = '',
        private readonly ?string $requestId = null,
    ) {
        parent::__construct($message);
    }

    /** @return array{outcome: string, message?: string, requestId?: string} */
    public function response(Request $request): array
    {
        $feedback = ['outcome' => $this->outcome, ...($this->getMessage() === '' ? [] : ['message' => $this->getMessage()])];

        if ($this->requestId !== null) {
            $feedback['requestId'] = $this->requestId;
        }

        if (in_array($this->outcome, ['partialSuccess', 'unknown', 'accepted'], true)) {
            // Middleware can own the transaction even when the action doesn't start one.
            if (array_any(DB::getConnections(), static fn (mixed $connection): bool => $connection instanceof ConnectionInterface && $connection->transactionLevel() > 0)) {
                $feedback = ['outcome' => 'unknown', 'message' => Localization::get('filament-actions::action.errors.uncommitted'), ...array_intersect_key($feedback, ['requestId' => true])];
            }

            $request->attributes->set('filament.actionFeedback', $feedback);
        }

        return $feedback;
    }
}
