<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Services\RelationshipJoiner;
use Filament\Tables\Table;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use UnitEnum;

use function Filament\Support\apply_search_constraint;
use function Filament\Support\generate_search_pattern;
use function Filament\Support\get_query_orders;

class AssociateAction extends Action
{
    use CanCustomizeProcess;

    protected ?Closure $modifyRecordSelectUsing = null;

    protected ?Closure $modifyRecordSelectOptionsQueryUsing = null;

    protected bool | Closure $canAssociateAnother = true;

    protected bool | Closure $isRecordSelectPreloaded = false;

    /**
     * @var array<string> | Closure | null
     */
    protected array | Closure | null $recordSelectSearchColumns = null;

    protected bool | Closure | null $isSearchForcedCaseInsensitive = null;

    protected bool | Closure $isMultiple = false;

    public static function getDefaultName(): ?string
    {
        return 'associate';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('filament-actions::associate.single.label'));

        $this->modalHeading(static fn (AssociateAction $action): string => __('filament-actions::associate.single.modal.heading', ['label' => $action->getTitleCaseModelLabel()]));

        $this->modalSubmitActionLabel(__('filament-actions::associate.single.modal.actions.associate.label'));

        $this->modalWidth(Width::Large);

        $this->extraModalFooterActions(static function (AssociateAction $action): array {
            return $action->canAssociateAnother() ? [
                $action->makeModalSubmitAction('associateAnother', arguments: ['another' => true])
                    ->label(__('filament-actions::associate.single.modal.actions.associate_another.label')),
            ] : [];
        });

        $this->successNotificationTitle(__('filament-actions::associate.single.notifications.associated.title'));

        $this->defaultColor('gray');

        $this->schema(static fn (AssociateAction $action): array => [$action->getRecordSelect()]);

        $this->action(static function (AssociateAction $action, array $arguments, array $data, Schema $schema, Table $table): void {
            /** @var HasMany | MorphMany $relationship */
            $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(static fn () => $table->getRelationship());

            $relationshipQuery = $relationship->getQuery();
            $relationshipQuery = $action->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table);

            $record = $relationshipQuery->find($data['recordId']);

            $recordKeyLookup = array_fill_keys(array_map(strval(...), Arr::wrap($data['recordId'])), true);

            $hasFailed = false;

            foreach (($action->isMultiple() ? $record : [$record]) as $record) {
                if (! $record instanceof Model) {
                    continue;
                }

                // A query that selects columns of another table may hydrate a different key than the one found.
                if (! isset($recordKeyLookup[(string) $record->getKey()])) {
                    $hasFailed = true;

                    continue;
                }

                $action->record($record);

                /** @var BelongsTo $inverseRelationship */
                $inverseRelationship = $table->getInverseRelationshipFor($record);

                $result = $action->process(static function () use ($inverseRelationship, $record, $relationship): bool {
                    $inverseRelationship->associate($relationship->getParent());

                    return $record->save();
                }, [
                    'inverseRelationship' => $inverseRelationship,
                    'relationship' => $relationship,
                ]);

                if ($result === false) {
                    $hasFailed = true;
                }
            }

            if ($hasFailed) {
                $action->failure();

                return;
            }

            if ($arguments['another'] ?? false) {
                $action->callAfter();
                $action->sendSuccessNotification();

                $action->record(null);

                $schema->fill();

                $action->halt();

                return;
            }

            $action->success();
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

    public function associateAnother(bool | Closure $condition = true): static
    {
        $this->canAssociateAnother = $condition;

        return $this;
    }

    /**
     * @deprecated Use `associateAnother()` instead.
     */
    public function disableAssociateAnother(bool | Closure $condition = true): static
    {
        $this->associateAnother(static fn (AssociateAction $action): bool => ! $action->evaluate($condition));

        return $this;
    }

    public function preloadRecordSelect(bool | Closure $condition = true): static
    {
        $this->isRecordSelectPreloaded = $condition;

        return $this;
    }

    public function canAssociateAnother(): bool
    {
        return (bool) $this->evaluate($this->canAssociateAnother);
    }

    public function isRecordSelectPreloaded(): bool
    {
        return (bool) $this->evaluate($this->isRecordSelectPreloaded);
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

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(): bool
    {
        return (bool) $this->evaluate($this->isMultiple);
    }

    public function getRecordSelect(): Select
    {
        $table = $this->getTable();

        $getOptions = function (int $optionsLimit, ?string $search = null, ?array $searchColumns = []) use ($table): array {
            /** @var HasMany | MorphMany $relationship */
            $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(static fn () => $table->getRelationship());

            $relationshipQuery = $relationship->getQuery();
            $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table, $search);

            if ($relationshipQuery->getQuery()->limit === null) {
                $relationshipQuery->limit($optionsLimit);
            }

            $titleAttribute = $this->getRecordTitleAttribute();
            $titleAttribute = filled($titleAttribute) ? $relationshipQuery->qualifyColumn($titleAttribute) : null;

            if (filled($search) && ($searchColumns || filled($titleAttribute))) {
                /** @var Connection $databaseConnection */
                $databaseConnection = $relationshipQuery->getConnection();

                $isForcedCaseInsensitive = $this->isSearchForcedCaseInsensitive();

                $searchPattern = generate_search_pattern($search, hasLeadingWildcard: true, hasTrailingWildcard: true, databaseConnection: $databaseConnection);
                $searchColumns ??= [$titleAttribute];

                $isFirst = true;

                $relationshipQuery->where(static function (Builder $query) use ($isFirst, $isForcedCaseInsensitive, $searchColumns, $searchPattern): Builder {
                    foreach ($searchColumns as $searchColumn) {
                        $whereClause = $isFirst ? 'where' : 'orWhere';

                        apply_search_constraint(
                            $query,
                            $query->qualifyColumn($searchColumn),
                            $searchPattern,
                            ($whereClause === 'where') ? 'and' : 'or',
                            isSearchForcedCaseInsensitive: $isForcedCaseInsensitive,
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
                    ->pluck($titleAttribute, $relationship->getModel()->getQualifiedKeyName())
                    ->map(fn (mixed $title): mixed => ($this->hasCustomRecordTitleAttribute() && (! $title instanceof UnitEnum)) ? $title : $this->formatRecordTitle($title))
                    ->all();
            }

            return $relationshipQuery
                ->get()
                ->mapWithKeys(fn (Model $record): array => [$record->getKey() => $this->getRecordTitle($record)])
                ->all();
        };

        $select = Select::make('recordId')
            ->label(__('filament-actions::associate.single.modal.fields.record_id.label'))
            ->required()
            ->multiple($this->isMultiple())
            ->searchable($this->getRecordSelectSearchColumns() ?? true)
            ->getSearchResultsUsing(static fn (Select $component, string $search): array => $getOptions(optionsLimit: $component->getOptionsLimit(), search: $search, searchColumns: $component->getSearchColumns()))
            ->getOptionLabelUsing(function ($value) use ($table): ?string {
                /** @var HasMany | MorphMany $relationship */
                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(static fn () => $table->getRelationship());

                $relationshipQuery = $relationship->getQuery();
                $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table);

                $record = $relationshipQuery->find($value);

                // The database may find a record by a value that is not its key, such as `02` for `2`.
                if ((! $record) || (((string) $record->getKey()) !== ((string) $value))) {
                    return null;
                }

                return $this->getRecordTitle($record);
            })
            ->getOptionLabelsUsing(function (array $values) use ($table): array {
                /** @var HasMany | MorphMany $relationship */
                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(static fn () => $table->getRelationship());

                $relationshipQuery = $relationship->getQuery();
                $relationshipQuery = $this->applyRecordSelectOptionsQuery($relationshipQuery, $relationship, $table);

                return $relationshipQuery->findMany($values)
                    ->mapWithKeys(fn (Model $record): array => [$record->getKey() => $this->getRecordTitle($record)])
                    ->all();
            })
            ->options(fn (Select $component): ?array => $this->isRecordSelectPreloaded() ? $getOptions(optionsLimit: $component->getOptionsLimit()) : null)
            ->dynamicOptions(fn (): ?bool => $this->isRecordSelectPreloaded() ? null : false)
            ->hiddenLabel();

        if ($this->modifyRecordSelectUsing instanceof Closure) {
            $select = $this->evaluate($this->modifyRecordSelectUsing, [
                'select' => $select,
            ]);
        }

        return $select;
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
    protected function applyRecordSelectOptionsQuery(Builder $query, HasMany | MorphMany $relationship, Table $table, ?string $search = null): Builder
    {
        // If the query is modified to join another table, its columns must not replace the related record's.
        if (empty($query->getQuery()->columns)) {
            $query->select($query->getModel()->getTable() . '.*');
        }

        if ($this->modifyRecordSelectOptionsQueryUsing instanceof Closure) {
            $query = $this->evaluate($this->modifyRecordSelectOptionsQueryUsing, [
                'query' => $query,
                'search' => $search,
            ]) ?? $query;
        }

        if ($relationship instanceof MorphMany) {
            return $query->whereNotMorphedTo($table->getInverseRelationshipName(), $relationship->getParent());
        }

        $relationCountHash = $relationship->getRelationCountHash(incrementJoinCount: false);

        return $query->whereDoesntHave(
            $table->getInverseRelationshipName(),
            static fn (Builder $query): Builder => $query->where(
                // https://github.com/filamentphp/filament/issues/8067
                $relationship->getParent()->getTable() === $relationship->getRelated()->getTable() ?
                    "{$relationCountHash}.{$relationship->getParent()->getKeyName()}" :
                    $relationship->getParent()->getQualifiedKeyName(),
                $relationship->getParent()->getKey(),
            ),
        );
    }
}
