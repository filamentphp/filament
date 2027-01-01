<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ApprovalConflict;
use Filament\Actions\ApprovalRequest;
use Filament\Actions\BulkAction;
use Filament\Actions\RecordAction;
use Filament\Actions\StaleRecord;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\InvalidSelection;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Filament\Schemas\Method;
use Filament\Subject\SubjectScope;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionMethod;
use ReflectionParameter;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

trait RunsBulkActions
{
    private const int MAX_BULK_RECORDS = 250;

    /** @var class-string | null */
    protected ?string $bulkHandler = null;

    /** @var list<string> */
    protected array $bulkDeniedKeys = [];

    /** @param class-string | null $handler */
    public function bulkHandler(?string $handler): static
    {
        if ($this->ensureRegistered !== null || $this instanceof BulkAction || $this instanceof RecordAction) {
            throw new LogicException('Configure `bulkHandler()` on a custom action before registering it on the resource.');
        }

        if ($handler !== null && (
            ! method_exists($handler, '__invoke') ||
            ! array_any(new ReflectionMethod($handler, '__invoke')->getParameters(), static fn (ReflectionParameter $parameter): bool => $parameter->getName() === 'records')
        )) {
            throw new LogicException('A bulk handler must accept the selected `$records`.');
        }

        $this->bulkHandler = $handler;

        return $this;
    }

    private function checkBulkLimit(RecordSelection $selection, Resource $resource): void
    {
        if (count($selection->targets($resource)) > self::MAX_BULK_RECORDS) {
            throw ValidationException::withMessages(['arguments.selection' => Localization::get('filament-tables::validation.max_selectable_records', ['max' => self::MAX_BULK_RECORDS])]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  (Closure(Model): Response) | null  $authorizeRecord
     * @param  positive-int | null  $chunkSize
     * @return list<array{key: string, status: string}>
     */
    protected function runBulkCallback(Context $context, Method $handler, ?Resource $resource, RecordSelection $selection, array $data, ?Closure $authorizeRecord = null, ?int $chunkSize = null, bool $trashed = false): array
    {
        try {
            $targets = $selection->targets($resource);
            $records = $selection->selectedModels($resource, $chunkSize, $trashed);
        } catch (InvalidSelection) {
            abort(409);
        }

        $this->bulkDeniedKeys = [];
        $passed = [];
        $finished = false;

        $checked = (function () use ($records, $authorizeRecord, &$finished): Generator {
            foreach ($records as $key => $record) {
                if ($authorizeRecord !== null && $authorizeRecord($record)->denied()) {
                    $this->bulkDeniedKeys[] = (string) $key;

                    continue;
                }

                yield $key => $record;
            }

            $finished = true;
        })();

        if ($chunkSize === null) {
            $models = iterator_to_array($checked);
            $passed = array_fill_keys(array_keys($models), true);
            $collection = $models === [] ? null : reset($models)->newCollection(array_values($models));
        } else {
            // Only start a lazy run when the first record passes its checks.
            $read = false;
            $collection = $checked->valid() ? LazyCollection::make(static function () use ($checked, &$read, &$passed): Generator {
                // Each record is checked and reported once, so the records can only be read once.
                if ($read) {
                    throw new LogicException('The selected records can only be read once. Call `collect()` on them to read them again.');
                }

                $read = true;

                for (; $checked->valid(); $checked->next()) {
                    $passed[$checked->key()] = true;

                    yield $checked->current();
                }
            }) : null;
        }

        if ($collection !== null) {
            $handler->call($context, $context->getArguments(), $this, [
                'action' => $this,
                'data' => $data,
                'parentData' => $context->getParentData(),
                'records' => $collection,
            ]);
        }

        $denied = array_fill_keys($this->bulkDeniedKeys, true);

        return array_map(static fn (int | string $key): array => [
            'key' => (string) $key,
            'status' => match (true) {
                isset($passed[$key]) => 'completed',
                isset($denied[$key]) => 'rejected',
                // @phpstan-ignore match.alwaysTrue (A lazy collection the callback stops reading leaves the generator unfinished.)
                $finished => 'rejected',
                default => 'unattempted',
            },
        ], array_keys($targets));
    }

    /**
     * @param  array<string, mixed> | null  $filters
     * @param  Closure(array{key: string, status: string}): bool | null  $continueUsing
     * @return list<array{key: string, status: string}>
     */
    public function runBulk(RecordSelection $selection, mixed $data = [], ?Closure $continueUsing = null, ?array $filters = null, ?ApprovalRequest $approval = null): array
    {
        $this->ensureRegistered?->__invoke(null);
        // A bulk delete, restore or force delete runs its own record action on the table's query.
        $isOwnRecordAction = $this instanceof RecordAction && $this->ensureRegistered === null;
        $resource = $this->resource;

        if ($resource === null && ! $isOwnRecordAction) {
            throw new LogicException('Bulk actions require a registered resource action.');
        }

        if (! $isOwnRecordAction && $this->registeredHandler !== $this->handler) {
            throw new LogicException('Bulk actions must use the registered record handler.');
        }

        $this->bulkDeniedKeys = [];

        if ($this->bulkHandler === null) {
            if (! $isOwnRecordAction) {
                $this->ensureRecordHandler();
            }

            $registered = clone $this;
        } else {
            if ($continueUsing !== null) {
                throw new LogicException('`continueUsing` requires a per-record handler.');
            }

            $resource ??= throw new LogicException('Bulk actions require a registered resource action.');
            $this->checkBulkLimit($selection, $resource);
            // A placement can't replace the registered action's record authorization.
            $registered = $resource->getAction($this->registeredName ?? throw new LogicException('Register the bulk action first.'));
        }

        $registered->isBulk = true;
        $targets = $selection->targets($resource);

        $connection = $selection->query($resource, $filters)->getConnection();

        if ($connection->transactionLevel() > 0) {
            throw new LogicException('Run bulk actions outside a transaction so Filament can confirm the commit.');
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

        $check = static function (Action $action, Model $record, int | string $key) use ($resource, $selection, $data, $rules, $rounds, $snapshot, $approval): void {
            $currentKey = $record->getKey();

            // Restore and force delete only act on deleted records, and every other action only on active ones.
            if ((! is_int($currentKey) && ! is_string($currentKey)) || (string) $currentKey !== (string) $key || Resource::isRecordTrashed($record) !== $action->requiresTrashedRecord) {
                throw new ModelNotFoundException;
            }

            if ($resource !== null) {
                $resource->authorizeView($record);
            } else {
                ModelAuthorization::inspect('view', $record, callback: null)->authorize();
            }

            $selection->ensureSelectable($record);

            if ($rounds !== null) {
                $rules->authorizeRequest($record, (string) $key, $snapshot['input']);
                $rounds->check($approval->id, $snapshot, lock: true, record: $record);
            } elseif ($rules !== null) {
                abort_unless($rules->canRunDirectly($record, $key) && ! $rules->isRequiredFor($record, $key, $data), 403);
            }

            if ($rules !== null) {
                $action->authorizeRun($record);
                $action->isApprovedRun = true;
            }
        };

        $attempted = false;
        $results = [];

        try {
            if ($this->bulkHandler === null) {
                $results = $registered->runIndividually($selection, $targets, $check, $data, $approval, $continueUsing, $attempted, $this->bulkDeniedKeys);
            } elseif ($targets !== []) {
                try {
                    $registered->runSelection($resource ?? throw new LogicException('Bulk handlers require a resource.'), $selection, $connection, $check, $data, $approval, $attempted);
                    $status = 'completed';
                } catch (Throwable $exception) {
                    $status = $exception instanceof ApprovalConflict ? 'rejected' : self::bulkExceptionStatus($exception);
                }

                $results = array_map(static fn (int | string $key): array => ['key' => (string) $key, 'status' => $status], array_keys($targets));
            }

            return $results;
        } finally {
            if ($rounds !== null && $approval !== null) {
                $statuses = array_column($results, 'status');
                $rounds->finish($approval->id, match (true) {
                    ! $attempted => null,
                    $statuses === [], in_array('unknown', $statuses, true) => 'unknown',
                    array_diff($statuses, ['completed']) === [] => 'success',
                    in_array('completed', $statuses, true) => 'partialSuccess',
                    default => 'failure',
                });
            }
        }
    }

    /**
     * @param  array<int|string, array{?string, int|string|null}>  $targets
     * @param  Closure(Action, Model, int|string): void  $check
     * @param  Closure(array{key: string, status: string}): bool | null  $continueUsing
     * @param  list<string>  $denied
     * @return list<array{key: string, status: string}>
     */
    private function runIndividually(RecordSelection $selection, array $targets, Closure $check, mixed $data, ?ApprovalRequest $approval, ?Closure $continueUsing, bool &$attempted, array &$denied): array
    {
        $results = [];
        $continue = true;

        foreach ($targets as $key => [$identifier, $generation]) {
            if (! $continue) {
                $results[] = ['key' => (string) $key, 'status' => 'unattempted'];

                continue;
            }

            try {
                $this->ensureRegistered?->__invoke(null);
                $this->expectedGeneration = $generation;
                $this->withCurrentRecord($key, null, $this->requiresReadIdentifier ? $identifier : null, static function (Action $action, Model $record) use ($check, $key, $data, $approval, &$attempted): void {
                    $check($action, $record, $key);
                    $attempted = true;
                    $approval === null
                        ? $action->invokeHandler($key, $data, null)
                        : $action->attributeApprovedRun($approval->id, static fn (): mixed => $action->invokeHandler($key, $data, null));
                }, $selection);
                $status = 'completed';
            } catch (Throwable $exception) {
                $status = self::bulkExceptionStatus($exception);

                if (self::isBulkDenial($exception)) {
                    $denied[] = (string) $key;
                }
            }

            $results[] = $result = ['key' => (string) $key, 'status' => $status];
            $continue = $continueUsing === null ? in_array($status, ['completed', 'rejected'], true) : $continueUsing($result);
        }

        return $results;
    }

    /** @param Closure(Action, Model, int|string): void $check */
    private function runSelection(Resource $resource, RecordSelection $selection, ConnectionInterface $connection, Closure $check, mixed $data, ?ApprovalRequest $approval, bool &$attempted): void
    {
        $this->runInTransaction(function () use ($resource, $selection, $connection, $check, $data, $approval, &$attempted): void {
            $records = [];
            $context = app(Context::class, ['request' => request()]);

            foreach ($selection->targets($resource) as $key => [$identifier, $generation]) {
                $this->ensureRegistered?->__invoke(null);
                $record = $resource->resolveActionRecord($key, $selection->query($resource), lock: true);

                if ($generation !== $resource->getGeneration($record) || $identifier !== $resource->getReadIdentifier($record) || ($this->requiresReadIdentifier && $identifier === null)) {
                    throw new StaleRecord(Localization::get('filament-actions::action.errors.stale_record'));
                }

                $check($this, $record, $key);
                abort_unless($this->isAuthorized($context->withSubjectScope(new SubjectScope($record::class, $record, resource: $resource))), 403);
                $records[] = $record;
            }

            $handler = app($this->bulkHandler ?? throw new LogicException('Missing bulk handler.'));

            if (! is_callable($handler)) {
                throw new LogicException('A bulk handler must be invokable.');
            }

            $invoke = function () use ($handler, $records, $data, &$attempted): void {
                $attempted = true;
                $result = app()->call($handler, ['records' => new Collection($records), 'data' => $data, 'user' => Context::currentUser(), 'action' => $this]);

                if ($this->feedback?->outcome === 'failure') {
                    throw new ActionFailed;
                }

                if ($this->feedback !== null || $result instanceof ActionReceipt) {
                    throw new ActionInterrupted('unknown', false);
                }
            };

            $approval === null ? $invoke() : $this->attributeApprovedRun($approval->id, $invoke);

            if ($connection->transactionLevel() !== 1) {
                throw new ActionInterrupted('unknown', false);
            }
        }, $connection);
    }

    /**
     * The keys of records that the last `runBulk()` rejected because the user lacked permission.
     *
     * @return list<string>
     *
     * @internal
     */
    public function getBulkDeniedKeys(): array
    {
        return $this->bulkDeniedKeys;
    }

    /** @internal */
    protected static function isBulkDenial(Throwable $exception): bool
    {
        return $exception instanceof AuthorizationException || ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 403);
    }

    protected static function bulkExceptionStatus(Throwable $exception): string
    {
        if (
            $exception instanceof AuthorizationException || $exception instanceof InvalidSelection ||
            $exception instanceof ModelNotFoundException || $exception instanceof StaleRecord || $exception instanceof ValidationException ||
            ($exception instanceof HttpExceptionInterface && in_array($exception->getStatusCode(), [401, 403, 404, 422], true))
        ) {
            return 'rejected';
        }

        if ($exception instanceof ActionFailed) {
            return 'failed';
        }

        if ($exception instanceof ActionInterrupted) {
            return $exception->rollBack ? 'rejected' : 'unknown';
        }

        report($exception);

        return 'unknown';
    }
}
