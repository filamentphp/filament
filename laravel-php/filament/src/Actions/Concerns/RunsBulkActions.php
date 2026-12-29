<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ApprovalRequest;
use Filament\Actions\StaleRecord;
use Filament\Localization;
use Filament\Resources\InvalidSelection;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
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
    public function runBulk(RecordSelection $selection, mixed $data = [], ?Closure $continueUsing = null, ?array $filters = null, ?ApprovalRequest $approval = null): array
    {
        $this->ensureRegistered?->__invoke(null);
        $resource = $this->resource ?? throw new LogicException('Bulk actions require a registered resource action.');

        if ($this->requiresTrashedRecord) {
            throw new LogicException('Restore and force delete require a single record.');
        }

        if ($this->registeredHandler !== $this->handler) {
            throw new LogicException('Bulk actions must use the registered record handler.');
        }

        $this->ensureRecordHandler();
        $registered = clone $this;
        $registered->isBulk = true;
        $targets = $selection->targets($resource);

        $connection = $selection->query($resource, $filters)->getConnection();

        if ($connection->transactionLevel() > 0) {
            throw new LogicException('Run bulk actions outside a transaction so each record can commit independently.');
        }

        $rules = $this->getApproval();
        $rounds = null;
        $snapshot = null;

        if ($rules === null) {
            abort_if($approval !== null, 409);
        } elseif ($approval === null) {
            abort_unless($rules->hasDirectRunAuthorization(), 409, Localization::get('filament-actions::approval.errors.required'));
        } else {
            if (! is_array($data)) {
                abort(422);
            }

            if ($connection !== DB::connection() || DB::transactionLevel() !== 0) {
                throw new LogicException('Start approved actions outside a transaction on the approval database.');
            }

            $rounds = $rules->rounds();
            $snapshot = $rules->snapshot($selection, $data, null);
            $rounds->check($approval->id, $snapshot);
            // An external effect can survive a rollback. Reserve the round before the first record runs.
            $rounds->reserve($approval->id);
        }

        $results = [];
        $continue = true;
        $attempted = false;

        foreach ($targets as $key => [$identifier, $generation]) {
            if (! $continue) {
                $results[] = ['key' => (string) $key, 'status' => 'unattempted'];

                continue;
            }

            try {
                $registered->ensureRegistered?->__invoke(null);
                $registered->expectedGeneration = $generation;
                $registered->withCurrentRecord($key, null, $registered->requiresReadIdentifier ? $identifier : null, static function (Action $action, Model $record) use ($resource, $selection, $key, $data, $rules, $rounds, $snapshot, $approval, &$attempted): void {
                    $currentKey = $record->getKey();

                    if ((! is_int($currentKey) && ! is_string($currentKey)) || (string) $currentKey !== (string) $key || Resource::isRecordTrashed($record)) {
                        throw new ModelNotFoundException;
                    }

                    $resource->authorizeView($record);
                    $selection->ensureSelectable($record);

                    if ($rules !== null && $rounds !== null && $snapshot !== null && $approval !== null) {
                        $rules->authorizeRequest($record, (string) $key, $snapshot['input']);
                        $rounds->check($approval->id, $snapshot, lock: true, record: $record);
                    } elseif ($rules !== null) {
                        abort_unless($rules->canRunDirectly($record, $key), 403);
                    }

                    // A refusal before the handler starts leaves the approval unused.
                    if ($rules !== null) {
                        $action->authorizeRun($record);
                    }

                    $attempted = true;
                    $action->isApprovedRun = $rules !== null;
                    $approval === null
                        ? $action->invokeHandler($key, $data, null)
                        : $action->attributeApprovedRun($approval->id, static fn (): mixed => $action->invokeHandler($key, $data, null));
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

        if ($rounds !== null && $approval !== null) {
            $statuses = array_column($results, 'status');
            $rounds->finish($approval->id, match (true) {
                ! $attempted => null,
                in_array('unknown', $statuses, true) => 'unknown',
                array_diff($statuses, ['completed']) === [] => 'success',
                in_array('completed', $statuses, true) => 'partialSuccess',
                default => 'failure',
            });
        }

        return $results;
    }
}
