<?php

namespace Filament\Actions;

use Closure;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Expression;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Resources\InvalidSelection;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\QueryException;
use LogicException;
use Throwable;

/** @internal */
abstract class DeleteOrRestoreBulkAction extends BulkAction
{
    protected const string TRANSLATION_KEY = 'filament-actions::delete.multiple';

    /** The name of the notification translations, such as `deleted` or `restored`. */
    protected const string NOTIFICATION = 'deleted';

    protected const Heroicon ICON = Heroicon::Trash;

    protected const Heroicon MODAL_ICON = Heroicon::OutlinedTrash;

    protected const string SUBMIT_ACTION = 'delete';

    /** @var class-string<DeleteOrRestoreAction> */
    protected const string RECORD_ACTION = DeleteAction::class;

    protected ?Closure $using = null;

    protected ?Closure $beforeRecord = null;

    protected ?Closure $afterRecord = null;

    protected bool $shouldFetchSelectedRecords = true;

    protected ?string $fetchSelectedRecordsReason = null;

    protected string | Expression | Closure | null $bulkFailureNotificationTitle = null;

    abstract public static function getDefaultName(): string;

    /**
     * Writes the selected rows with one query, without loading the models.
     *
     * @param  Builder<Model>  $query
     */
    abstract protected function writeQuery(Builder $query): int;

    public static function make(?string $key = null): static
    {
        $recordAction = static::RECORD_ACTION;

        return parent::make($key ?? static::getDefaultName())
            ->label(static fn (): string => Localization::get(static::TRANSLATION_KEY . '.label'))
            ->requiresConfirmation()
            ->successNotificationTitle(static fn (): string => Localization::get(static::TRANSLATION_KEY . '.notifications.' . static::NOTIFICATION . '.title'))
            ->authorize(static function (Context $context) use ($recordAction): Response {
                $model = $context->getSlotTable()?->getActionRecords($context)?->getModel();

                return $model === null ? Response::deny() : ModelAuthorization::inspect($recordAction::getDefaultName() . 'Any', $model, callback: null);
            })
            ->hidden(static function (Context $context): bool {
                // `null` hides deleted records, `'1'` includes them and `'0'` shows only them.
                $table = $context->getSlotTable();

                return $table !== null && static::isHiddenForTrashedFilter($table->getTrashedFilterState($context));
            });
    }

    abstract protected static function isHiddenForTrashedFilter(?string $state): bool;

    /** Replaces the record's delete, restore or force delete with your own, per record. */
    public function using(?Closure $using): static
    {
        $this->using = $using;

        return $this;
    }

    /** Runs before each record is written, inside its transaction. */
    public function before(?Closure $callback): static
    {
        $this->beforeRecord = $callback;

        return $this;
    }

    /** Runs after each record is written, inside its transaction. */
    public function after(?Closure $callback): static
    {
        $this->afterRecord = $callback;

        return $this;
    }

    /**
     * Pass `false` with the reason it is safe to write the selected rows with one query, skipping per-record checks, model events and hooks.
     */
    public function fetchSelectedRecords(bool $condition = true, ?string $reason = null): static
    {
        if (! $condition && blank($reason)) {
            throw new LogicException('Explain why skipping per-record checks and model events is safe with `fetchSelectedRecords(false, reason: ...)`.');
        }

        $this->shouldFetchSelectedRecords = $condition;
        $this->fetchSelectedRecordsReason = $condition ? null : $reason;

        return $this;
    }

    /**
     * The callback may inject `$successCount` and `$totalCount`.
     */
    public function failureNotificationTitle(string | Expression | Closure | null $title): static
    {
        $this->bulkFailureNotificationTitle = $title;

        return $this;
    }

    protected function configuredModal(bool $forConfiguration = false): Modal
    {
        $modal = isset($this->surfaces['modal']) ? parent::configuredModal() : Modal::make()->icon(static::MODAL_ICON);

        if ($forConfiguration) {
            return $modal;
        }

        if ($this->usesDefaultModal) {
            $modal = $modal->withDefaultSubmitActionLabel(Localization::get(static::TRANSLATION_KEY . '.modal.actions.' . static::SUBMIT_ACTION . '.label'));
        }

        return $modal->withDefaultHeading(static fn (Context $context): string => Localization::get(static::TRANSLATION_KEY . '.modal.heading', [
            'label' => $context->getSlotTable()?->getActionRecords($context)?->getTitleCasePluralModelLabel() ?? Localization::get('filament-tables::table.default_model_label'),
        ]));
    }

    /** The registered action this bulk action runs for each record, whatever its own key. */
    public function getRecordActionName(): string
    {
        return static::getDefaultName();
    }

    protected function runSelectedRecords(Context $context, ?Resource $resource, RecordSelection $selection, array $data): array
    {
        $hasOwnWrite = $this->hasOwnWrite();

        if (! $this->shouldFetchSelectedRecords) {
            if ($hasOwnWrite || $this->selectionCallback !== null) {
                throw new LogicException('`fetchSelectedRecords(false)` skips `action()`, `using()`, `before()`, `after()` and per-record checks.');
            }

            return $this->runQuery($context, $resource, $selection);
        }

        $records = $context->getTable()->getActionRecords($context) ?? throw new LogicException('Bulk actions require a table query.');
        $recordAction = $this->makeRecordAction($context, $records);

        if ($this->selectionCallback !== null) {
            // Only records the user may delete, restore or force delete reach the callback.
            return $this->runBulkCallback($context, $this->selectionCallback, $resource, $selection, $data, $this->getIndividualRecordAuthorization($context) ?? $recordAction->getRecordAccess(...), $this->getSelectedRecordsChunkSize($context), trashed: static::RECORD_ACTION !== DeleteAction::class);
        }

        // Without its own write, the bulk action runs the resource's registered action, with its hooks and approval.
        $name = $this->getRecordActionName();
        $registered = (! $hasOwnWrite && $resource !== null && in_array($name, $resource->getRegisteredActionNames(), true))
            ? $resource->getAction($name)
            : null;

        if ($registered !== null && ! $registered instanceof (static::RECORD_ACTION)) {
            throw new LogicException('The registered action [' . $name . '] must be a [' . static::RECORD_ACTION . '] for the bulk action to run it.');
        }

        $action = $registered ?? $recordAction;
        // A failure on one record doesn't affect the others. Stop only when an outcome is unknown.
        $results = $action->runBulk($selection, $data, static fn (array $result): bool => $result['status'] !== 'unknown');
        $this->bulkDeniedKeys = $action->getBulkDeniedKeys();

        return $results;
    }

    /** Whether the bulk action writes on its own instead of running the registered action. */
    private function hasOwnWrite(): bool
    {
        return $this->using !== null || $this->beforeRecord !== null || $this->afterRecord !== null || $this->individualRecordAuthorization !== null;
    }

    private function makeRecordAction(Context $context, ActionRecords $records): DeleteOrRestoreAction
    {
        $recordAction = static::RECORD_ACTION;
        $action = $recordAction::make()
            ->model($records->getModel())
            ->using($this->using)
            ->before($this->beforeRecord)
            ->after($this->afterRecord)
            ->authorizeRecordUsing($this->getIndividualRecordAuthorization($context));
        $action->bindDefaults($context, $records, 'record', $context->getTable()->getTableRelationship());

        return $action;
    }

    /**
     * @return list<array{key: string, status: string}>
     */
    private function runQuery(Context $context, ?Resource $resource, RecordSelection $selection): array
    {
        try {
            $targets = $selection->targets($resource);
            $query = $selection->query($resource);
        } catch (InvalidSelection) {
            abort(409);
        }

        $connection = $query->getConnection();

        if ($connection->transactionLevel() > 0) {
            throw new LogicException('Run bulk actions outside a transaction so Filament can confirm the commit.');
        }

        $model = $query->getModel();
        $trashed = static::RECORD_ACTION !== DeleteAction::class;

        if (method_exists($model, 'getQualifiedDeletedAtColumn') && is_string($column = $model->getQualifiedDeletedAtColumn())) {
            // Table queries bake in their scopes, so restore the native soft-delete builder operations.
            app(SoftDeletingScope::class)->extend($query);
            $trashed ? $query->whereNotNull($column) : $query->whereNull($column);
        } elseif ($trashed) {
            throw new LogicException('Restore and force delete require a model that uses `SoftDeletes`.');
        }

        $results = [];
        $stop = false;

        foreach (array_chunk(array_map(static fn (int | string $key): string => (string) $key, array_keys($targets)), max($this->getSelectedRecordsChunkSize($context) ?? count($targets), 1)) as $keys) {
            if ($stop) {
                array_push($results, ...array_map(static fn (string $key): array => ['key' => $key, 'status' => 'unattempted'], $keys));

                continue;
            }

            try {
                $written = $this->runInTransaction(function () use ($query, $model, $keys): array {
                    /** @var list<int | string> $found */
                    $found = (clone $query)->whereKey($keys)->lockForUpdate()->pluck($model->getQualifiedKeyName())->all();
                    $matching = array_map(static fn (int | string $key): string => (string) $key, $found);

                    if ($matching !== [] && $this->writeQuery((clone $query)->whereKey($matching)) !== count($matching)) {
                        throw new ActionFailed;
                    }

                    return array_flip($matching);
                }, $connection);
                $statuses = array_map(static fn (string $key): string => is_array($written) && isset($written[$key]) ? 'completed' : 'rejected', $keys);
            } catch (Throwable $exception) {
                $status = $exception instanceof QueryException ? 'failed' : self::bulkExceptionStatus($exception);

                if ($exception instanceof QueryException) {
                    report($exception);
                }

                $stop = $status === 'unknown';
                $statuses = array_fill(0, count($keys), $status);
            }

            foreach ($keys as $index => $key) {
                $results[] = ['key' => $key, 'status' => $statuses[$index]];
            }
        }

        return $results;
    }

    protected function getBulkResultsMessage(Context $context, array $results): ?string
    {
        $statuses = array_column($results, 'status');
        $total = count($statuses);
        $completed = count(array_keys($statuses, 'completed', true));

        if ($completed === $total || in_array('unknown', $statuses, true)) {
            return null;
        }

        $variant = $completed === 0 ? 'none' : 'partial';
        $notifications = static::TRANSLATION_KEY . '.notifications.' . static::NOTIFICATION . "_{$variant}";
        $default = $completed === 0 ? Localization::get("{$notifications}.title") : Localization::choice("{$notifications}.title", $completed, ['total' => $total]);
        // The records are already written, so a broken title falls back to the default instead of hiding the results.
        $title = $this->bulkFailureNotificationTitle === null ? $default : rescue(function () use ($context, $completed, $total): string {
            $title = $context->evaluate($this->bulkFailureNotificationTitle, $this, ['successCount' => $completed, 'totalCount' => $total]);

            return is_string($title) ? $title : throw new LogicException('The failure notification title must be a string.');
        }, $default);
        $denied = count($this->bulkDeniedKeys);
        $other = $total - $completed - $denied;

        return implode(' ', array_filter([
            $title,
            $denied > 0 ? Localization::choice("{$notifications}.missing_authorization_failure_message", $denied) : null,
            $other > 0 ? Localization::choice("{$notifications}.missing_processing_failure_message", $other) : null,
        ]));
    }

    protected function inspectPlacementHandler(): ?array
    {
        return match (true) {
            ! $this->shouldFetchSelectedRecords => Inspection::unknown("`fetchSelectedRecords(false)` writes the selection with one query, without per-record checks or model events: {$this->fetchSelectedRecordsReason}"),
            $this->hasOwnWrite() => Inspection::unknown("The bulk action runs its own write with `using()`, `before()`, `after()` or `authorizeIndividualRecords()`, without the registered action's hooks or approval."),
            default => null,
        };
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = static::ICON->value;
        }

        return $props;
    }
}
