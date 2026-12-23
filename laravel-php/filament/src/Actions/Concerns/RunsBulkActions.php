<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\StaleRecord;
use Filament\Resources\InvalidSelection;
use Filament\Resources\RecordSelection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

trait RunsBulkActions
{
    /**
     * @param  array<string, mixed> | null  $filters
     * @param  Closure(array{key: string, status: string}): bool | null  $continueUsing
     * @return list<array{key: string, status: string}>
     */
    public function runBulk(RecordSelection $selection, mixed $data = [], ?Closure $continueUsing = null, ?array $filters = null): array
    {
        $this->ensureRegistered?->__invoke(null);
        $resource = $this->resource ?? throw new LogicException('Bulk actions require a registered resource action.');

        if ($this->registeredHandler !== $this->handler) {
            throw new LogicException('Bulk actions must use the registered record handler.');
        }

        $this->ensureRecordHandler();
        $registered = clone $this;
        $registered->isBulk = true;
        $targets = $selection->targets($resource);

        if ($selection->query($resource, $filters)->getConnection()->transactionLevel() > 0) {
            throw new LogicException('Run bulk actions outside a transaction so each record can commit independently.');
        }

        $results = [];
        $continue = true;

        foreach ($targets as $key => $identifier) {
            if (! $continue) {
                $results[] = ['key' => (string) $key, 'status' => 'unattempted'];

                continue;
            }

            try {
                $registered->ensureRegistered?->__invoke(null);
                $registered->withCurrentRecord($key, null, $registered->requiresReadIdentifier ? $identifier : null, static function (Action $action, Model $record) use ($resource, $key, $data): void {
                    $currentKey = $record->getKey();

                    if ((! is_int($currentKey) && ! is_string($currentKey)) || (string) $currentKey !== (string) $key) {
                        throw new ModelNotFoundException;
                    }

                    $resource->authorizeView($record);
                    $action->invokeHandler($key, $data, null);
                }, $selection);
                $status = 'completed';
            } catch (AuthorizationException | InvalidSelection | ModelNotFoundException | StaleRecord | ValidationException) {
                $status = 'rejected';
            } catch (ActionFailed) {
                $status = 'failed';
            } catch (ActionInterrupted $exception) {
                $status = $exception->rollBack ? 'rejected' : 'unknown';
            } catch (Throwable $exception) {
                if ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403, 404, 422], true)) {
                    $status = 'rejected';
                } else {
                    report($exception);
                    $status = 'unknown';
                }
            }

            $results[] = $result = ['key' => (string) $key, 'status' => $status];
            $continue = $continueUsing === null ? in_array($status, ['completed', 'rejected'], true) : $continueUsing($result);
        }

        return $results;
    }
}
