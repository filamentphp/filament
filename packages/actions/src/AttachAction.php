<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TableSelect;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\OptionsArrayStateCast;
use Filament\Schemas\Components\StateCasts\OptionStateCast;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Services\RelationshipJoiner;
use Filament\Tables\Table;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use UnitEnum;

use function Filament\Support\apply_search_constraint;
use function Filament\Support\generate_search_column_expression;
use function Filament\Support\generate_search_pattern;
use function Filament\Support\generate_search_term_expression;
use function Filament\Support\get_query_orders;

class AttachAction extends Action
{
    use CanCustomizeProcess;

    protected ?Closure $modifyRecordSelectUsing = null;

    protected ?Closure $modifyRecordSelectOptionsQueryUsing = null;

    protected bool | Closure $canAttachAnother = true;

    protected bool | Closure $isRecordSelectPreloaded = false;

    protected string | Closure | null $tableSelectConfiguration = null;

    protected bool | Closure $isMultiple = false;

    /**
     * @var array<string> | Closure | null
     */
    protected array | Closure | null $recordSelectSearchColumns = null;

    protected bool | Closure | null $isSearchForcedCaseInsensitive = null;

    public static function getDefaultName(): ?string
    {
        return 'attach';
    }

    public function getTableSelectConfiguration(): ?string
    {
        return $this->evaluate($this->tableSelectConfiguration);
    }

    public function tableSelect(string | Closure | null $configuration): static
    {
        $this->tableSelectConfiguration = $configuration;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('filament-actions::attach.single.label'));

        $this->modalHeading(fn (): string => __('filament-actions::attach.single.modal.heading', ['label' => $this->getTitleCaseModelLabel()]));

        $this->modalSubmitActionLabel(__('filament-actions::attach.single.modal.actions.attach.label'));

        $this->modalWidth(Width::Large);

        $this->extraModalFooterActions(function (): array {
            return $this->canAttachAnother() ? [
                $this->makeModalSubmitAction('attachAnother', ['another' => true])
                    ->label(__('filament-actions::attach.single.modal.actions.attach_another.label')),
            ] : [];
        });

        $this->successNotificationTitle(__('filament-actions::attach.single.notifications.attached.title'));

        $this->defaultColor('gray');

        $this->schema(fn (AttachAction $action): array => [$action->getRecordSelect()]);

        $this->action(function (array $arguments, array $data, Schema $schema, Table $table): void {
            /** @var BelongsToMany $relationship */
            $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $table->getRelationship());

            $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);
            $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table);

            $isMultiple = is_array($data['recordId']);

            $record = $relationshipQuery
                ->{$isMultiple ? 'whereIn' : 'where'}($relationship->getQualifiedRelatedKeyName(), $data['recordId'])
                ->{$isMultiple ? 'get' : 'first'}();

            if ($isMultiple) {
                // The query is distinct by its order columns too, so a record may be returned more than once.
                $record = $record->unique();
            }

            if ($record instanceof Model) {
                $this->record($record);
            }

            $this->process(function () use ($data, $record, $relationship): void {
                $relationship->attach(
                    $record,
                    Arr::only($data, $relationship->getPivotColumns()),
                );
            }, [
                'relationship' => $relationship,
            ]);

            if ($arguments['another'] ?? false) {
                $this->callAfter();
                $this->sendSuccessNotification();

                $this->record(null);

                $schema->fill();

                $this->halt();

                return;
            }

            $this->success();
        });
    }

    public function recordSelect(?Closure $callback): static
    {
        $this->modifyRecordSelectUsing = $callback;

        return $this;
    }

    public function recordSelectOptionsQuery(?Closure $callback): static
    {
        $this->modifyRecordSelectOptionsQueryUsing = $callback;

        return $this;
    }

    public function attachAnother(bool | Closure $condition = true): static
    {
        $this->canAttachAnother = $condition;

        return $this;
    }

    /**
     * @deprecated Use `attachAnother()` instead.
     */
    public function disableAttachAnother(bool | Closure $condition = true): static
    {
        $this->attachAnother(fn (AttachAction $action): bool => ! $action->evaluate($condition));

        return $this;
    }

    public function preloadRecordSelect(bool | Closure $condition = true): static
    {
        $this->isRecordSelectPreloaded = $condition;

        return $this;
    }

    public function canAttachAnother(): bool
    {
        return (bool) $this->evaluate($this->canAttachAnother);
    }

    public function isRecordSelectPreloaded(): bool
    {
        return (bool) $this->evaluate($this->isRecordSelectPreloaded);
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(): bool
    {
        return (bool) $this->evaluate($this->isMultiple);
    }

    /**
     * @param  array<string> | Closure | null  $columns
     */
    public function recordSelectSearchColumns(array | Closure | null $columns): static
    {
        $this->recordSelectSearchColumns = $columns;

        return $this;
    }

    /**
     * @return array<string> | null
     */
    public function getRecordSelectSearchColumns(): ?array
    {
        return $this->evaluate($this->recordSelectSearchColumns);
    }

    public function getRecordSelect(): Field
    {
        if (filled($this->getTableSelectConfiguration())) {
            return $this->getTableRecordSelect();
        }

        $table = $this->getTable();

        $getOptions = function (int $optionsLimit, ?string $search = null, ?array $searchColumns = []) use ($table): array {
            /** @var BelongsToMany $relationship */
            $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $table->getRelationship());

            $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);
            $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table, $search);

            if (! isset($relationshipQuery->getQuery()->limit)) {
                $relationshipQuery->limit($optionsLimit);
            }

            $titleAttribute = $this->getRecordTitleAttribute();
            $titleAttribute = filled($titleAttribute) ? $relationshipQuery->qualifyColumn($titleAttribute) : null;

            if (filled($search) && ($searchColumns || filled($titleAttribute))) {
                /** @var Connection $databaseConnection */
                $databaseConnection = $relationshipQuery->getConnection();

                $isForcedCaseInsensitive = $this->isSearchForcedCaseInsensitive();

                $search = generate_search_term_expression($search, $isForcedCaseInsensitive, $databaseConnection);
                $searchPattern = generate_search_pattern($search, hasLeadingWildcard: true, hasTrailingWildcard: true, databaseConnection: $databaseConnection);
                $searchColumns ??= [$titleAttribute];

                $isFirst = true;

                $relationshipQuery->where(function (Builder $query) use ($databaseConnection, $isFirst, $isForcedCaseInsensitive, $searchColumns, $searchPattern): Builder {
                    foreach ($searchColumns as $searchColumn) {
                        $whereClause = $isFirst ? 'where' : 'orWhere';

                        apply_search_constraint(
                            $query,
                            generate_search_column_expression($query->qualifyColumn($searchColumn), $isForcedCaseInsensitive, $databaseConnection),
                            $searchPattern,
                            ($whereClause === 'where') ? 'and' : 'or',
                        );

                        $isFirst = false;
                    }

                    return $query;
                });
            }

            if (
                filled($titleAttribute) &&
                (! $this->hasCustomRecordTitle()) &&
                ($this->hasCustomRecordTitleAttribute() || (! $this->getTable()->hasCustomRecordTitle()))
            ) {
                if (blank(get_query_orders($relationshipQuery))) {
                    $relationshipQuery->orderBy($titleAttribute);
                }

                return $relationshipQuery
                    ->pluck($titleAttribute, $relationship->getQualifiedRelatedKeyName())
                    ->map(fn (mixed $title): mixed => ($this->hasCustomRecordTitleAttribute() && (! $title instanceof UnitEnum)) ? $title : $this->formatRecordTitle($title))
                    ->all();
            }

            $relatedKeyName = $relationship->getRelatedKeyName();

            return $relationshipQuery
                ->get()
                ->mapWithKeys(fn (Model $record): array => [$record->getRawOriginal($relatedKeyName) => $this->getRecordTitle($record)])
                ->all();
        };

        $select = Select::make('recordId')
            ->label(__('filament-actions::attach.single.modal.fields.record_id.label'))
            ->required()
            ->multiple($this->isMultiple())
            ->searchable($this->getRecordSelectSearchColumns() ?? true)
            ->getSearchResultsUsing(static fn (Select $component, string $search): array => $getOptions(optionsLimit: $component->getOptionsLimit(), search: $search, searchColumns: $component->getSearchColumns()))
            ->getOptionLabelUsing(function ($value) use ($table): ?string {
                /** @var BelongsToMany $relationship */
                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $table->getRelationship());

                $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);
                $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table);

                $record = $relationshipQuery
                    ->where($relationship->getQualifiedRelatedKeyName(), $value)
                    ->first();

                // The database may find a record by a value that is not its key, such as `02` for `2`.
                if ((! $record) || (((string) $record->getRawOriginal($relationship->getRelatedKeyName())) !== ((string) $value))) {
                    return null;
                }

                return $this->getRecordTitle($record);
            })
            ->getOptionLabelsUsing(function (array $values) use ($table): array {
                /** @var BelongsToMany $relationship */
                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $table->getRelationship());

                $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);
                $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table);

                $relatedKeyName = $relationship->getRelatedKeyName();

                return $relationshipQuery
                    ->whereIn($relationship->getQualifiedRelatedKeyName(), $values)
                    ->get()
                    ->mapWithKeys(fn (Model $record): array => [$record->getRawOriginal($relatedKeyName) => $this->getRecordTitle($record)])
                    ->all();
            })
            ->options(fn (Select $component): ?array => $this->isRecordSelectPreloaded() ? $getOptions(optionsLimit: $component->getOptionsLimit()) : null)
            ->dynamicOptions(fn (): ?bool => $this->isRecordSelectPreloaded() ? null : false)
            ->hiddenLabel();

        $relationship = $table->getRelationship();

        assert($relationship instanceof BelongsToMany);

        // A custom or string related key may be a string column, which some databases can't compare with an integer.
        if (($relationship->getRelatedKeyName() !== $relationship->getRelated()->getKeyName()) || ($relationship->getRelated()->getKeyType() === 'string')) {
            $select->stateCast(fn (Select $component): StateCast => $component->isMultiple()
                ? app(OptionsArrayStateCast::class, ['shouldCastToInteger' => false])
                : app(OptionStateCast::class, ['shouldCastToInteger' => false]));
        }

        if ($this->modifyRecordSelectUsing) {
            $select = $this->evaluate($this->modifyRecordSelectUsing, [
                'select' => $select,
            ]);
        }

        return $select;
    }

    public function getTableRecordSelect(): TableSelect
    {
        $table = $this->getTable();
        $relationship = $table->getRelationship();

        assert($relationship instanceof BelongsToMany);

        return TableSelect::make('recordId')
            ->label(__('filament-actions::attach.single.modal.fields.record_id.label'))
            ->hiddenLabel()
            ->ignoreRelatedRecords()
            ->tableConfiguration($this->getTableSelectConfiguration())
            ->model($relationship->getParent())
            ->relationshipName($relationship->getRelationName())
            ->in(function (TableSelect $component) use ($table): array {
                $state = Arr::wrap($component->getState());

                if ($state === []) {
                    return [];
                }

                /** @var BelongsToMany $relationship */
                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $table->getRelationship());

                $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);
                $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table);

                return $relationshipQuery
                    ->whereIn($relationship->getQualifiedRelatedKeyName(), $state)
                    ->pluck($relationship->getQualifiedRelatedKeyName())
                    ->map(static fn ($key): string => strval($key))
                    ->all();
            })
            ->multiple($this->isMultiple());
    }

    public function forceSearchCaseInsensitive(bool | Closure | null $condition = true): static
    {
        $this->isSearchForcedCaseInsensitive = $condition;

        return $this;
    }

    public function isSearchForcedCaseInsensitive(): ?bool
    {
        return $this->evaluate($this->isSearchForcedCaseInsensitive);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function applyRecordSelectOptionsQuery(Builder $query, BelongsToMany $relationship, Table $table, ?string $search = null): Builder
    {
        if ($this->modifyRecordSelectOptionsQueryUsing) {
            $query = $this->evaluate($this->modifyRecordSelectOptionsQueryUsing, [
                'query' => $query,
                'search' => $search,
            ]) ?? $query;
        }

        if ($table->allowsDuplicates()) {
            return $query;
        }

        $relationCountHash = $relationship->getRelationCountHash(incrementJoinCount: false);

        return $query->whereDoesntHave(
            $table->getInverseRelationshipName(),
            fn (Builder $query): Builder => $query->where(
                // https://github.com/filamentphp/filament/issues/8067
                $relationship->getParent()->getTable() === $relationship->getRelated()->getTable() ?
                    "{$relationCountHash}.{$relationship->getParent()->getKeyName()}" :
                    $relationship->getParent()->getQualifiedKeyName(),
                $relationship->getParent()->getKey(),
            ),
        );
    }
}
