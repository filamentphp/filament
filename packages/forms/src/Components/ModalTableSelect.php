<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\View\FormsIconAlias;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\OptionsArrayStateCast;
use Filament\Schemas\Components\StateCasts\OptionStateCast;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Support\Services\RelationshipJoiner;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Filament\Support\View\Components\BadgeComponent;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;
use Znck\Eloquent\Relations\BelongsToThrough;

class ModalTableSelect extends Field implements Contracts\HasNestedRecursiveValidationRules, HasEmbeddedView
{
    use Concerns\CanLimitItemsCount;
    use Concerns\HasNestedRecursiveValidationRules;
    use Concerns\HasPivotData;
    use Concerns\HasPlaceholder;

    protected ?string $publishedViewOverrideCheckPath = 'filament-forms::components.modal-table-select';

    protected ?Model $cachedSelectedRecord = null;

    protected mixed $cachedSelectedRecordState = null;

    protected ?string $cachedSelectedRecordStatePath = null;

    protected bool | Closure $isMultiple = false;

    protected ?Closure $getOptionLabelUsing = null;

    protected ?Closure $getSelectedRecordUsing = null;

    protected ?Closure $getOptionLabelsUsing = null;

    protected string | Closure | null $relationshipTitleAttribute = null;

    protected ?Closure $getOptionLabelFromRecordUsing = null;

    protected string | Closure | null $relationship = null;

    protected ?Closure $modifyRelationshipQueryUsing = null;

    protected bool $shouldUseLoadedRelationshipForSelectedRecords = true;

    protected string | Closure | null $tableConfiguration = null;

    protected ?Closure $modifyTableSelectUsing = null;

    protected ?Closure $modifySelectActionUsing = null;

    protected bool | Closure | null $hasBadges = null;

    protected string | Closure | null $badgeColor = null;

    /**
     * @var array<mixed> | Closure
     */
    protected array | Closure $tableArguments = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prohibited(static fn (ModalTableSelect $component): bool => filled($component->getRawState()) && blank($component->getState()));

        $this->registerActions([
            static fn (ModalTableSelect $component): ?Action => $component->isDisabled() ? null : $component->getSelectAction(),
        ]);
    }

    public function tableSelect(?Closure $callback): static
    {
        $this->modifyTableSelectUsing = $callback;

        return $this;
    }

    public function selectAction(?Closure $callback): static
    {
        $this->modifySelectActionUsing = $callback;

        return $this;
    }

    /**
     * @param  array<mixed> | Closure  $arguments
     */
    public function tableArguments(array | Closure $arguments): static
    {
        $this->tableArguments = $arguments;

        return $this;
    }

    public function getSelectAction(): Action
    {
        $action = Action::make('select')
            ->label(__('filament-forms::components.modal_table_select.actions.select.label'))
            ->slideOver()
            ->modalHeading($this->getLabel())
            ->modalSubmitActionLabel(__('filament-forms::components.modal_table_select.actions.select.actions.select.label'))
            ->icon(FilamentIcon::resolve(FormsIconAlias::COMPONENTS_MODAL_TABLE_SELECT_ACTIONS_SELECT) ?? Heroicon::PencilSquare)
            ->iconPosition(IconPosition::After)
            ->fillForm(['selection' => $this->getState()])
            ->schema([$this->getTableSelect()])
            ->action(static fn (ModalTableSelect $component, array $data) => $component->state($data['selection'])->callAfterStateUpdated());

        if ($this->isMultiple() || blank($this->getState())) {
            $action->link();
        } else {
            $action->iconButton();
        }

        if ($this->modifySelectActionUsing instanceof Closure) {
            $action = $this->evaluate($this->modifySelectActionUsing, [
                'action' => $action,
            ]) ?? $action;
        }

        return $action->extraAttributes(
            static fn (ModalTableSelect $component): array => ['aria-describedby' => $component->getAccessibilityAttributes()['aria-describedby']],
            merge: true,
        );
    }

    public function getTableSelect(): TableSelect
    {
        $select = TableSelect::make('selection')
            ->label($this->getLabel())
            ->hiddenLabel()
            ->tableConfiguration($this->getTableConfiguration())
            ->relationshipName($this->getRelationshipName())
            ->multiple($this->isMultiple())
            ->maxItems($this->getMaxItems())
            ->tableArguments($this->getTableArguments());

        if ($this->modifyTableSelectUsing instanceof Closure) {
            $select = $this->evaluate(
                $this->modifyTableSelectUsing,
                namedInjections: [
                    'select' => $select,
                    'tableSelect' => $select,
                ],
                typedInjections: [
                    TableSelect::class => $select,
                ],
            ) ?? $select;
        }

        return $select;
    }

    public function getOptionLabelUsing(?Closure $callback): static
    {
        $this->getOptionLabelUsing = $callback;

        return $this;
    }

    public function getSelectedRecordUsing(?Closure $callback): static
    {
        $this->getSelectedRecordUsing = $callback;

        return $this;
    }

    public function getOptionLabelsUsing(?Closure $callback): static
    {
        $this->getOptionLabelsUsing = $callback;

        return $this;
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function getOptionLabel(bool $withDefault = true): string | Htmlable | null
    {
        $state = null;

        $label = $this->evaluate($this->getOptionLabelUsing, [
            'value' => function () use (&$state): mixed {
                return $state = $this->getState();
            },
        ]);

        if ($withDefault) {
            $label ??= ($state ?? $this->getState());
        }

        return $label;
    }

    /**
     * @return array<string | Htmlable>
     */
    public function getOptionLabels(bool $withDefaults = true): array
    {
        $labels = $this->evaluate($this->getOptionLabelsUsing, [
            'values' => $this->getState(...),
        ]);

        if ($labels instanceof Arrayable) {
            $labels = $labels->toArray();
        }

        foreach ($labels as $value => $label) {
            if (filled($label)) {
                continue;
            }

            if ($withDefaults) {
                $labels[$value] = $value;

                continue;
            }

            unset($labels[$value]);
        }

        return $labels;
    }

    public function isMultiple(): bool
    {
        return (bool) $this->evaluate($this->isMultiple);
    }

    public function relationship(string | Closure | null $name = null, string | Closure | null $titleAttribute = null, ?Closure $modifyQueryUsing = null, bool $ignoreRecord = false): static
    {
        $this->relationship = $name ?? $this->getName();
        $this->relationshipTitleAttribute = $titleAttribute;
        $this->modifyRelationshipQueryUsing = $modifyQueryUsing;

        $this->loadStateFromRelationshipsUsing(static function (ModalTableSelect $component): void {
            $component->fillStateFromRelationship();
        });

        $this->getOptionLabelUsing(static function (ModalTableSelect $component) {
            $record = $component->getSelectedRecord();

            if (! $record instanceof Model) {
                return null;
            }

            if ($component->hasOptionLabelFromRecordUsingCallback()) {
                return $component->getOptionLabelFromRecord($record);
            }

            $relationshipTitleAttribute = $component->getRelationshipTitleAttribute();

            if (str_contains($relationshipTitleAttribute, '->')) {
                $relationshipTitleAttribute = str_replace('->', '.', $relationshipTitleAttribute);
            }

            return data_get($record, $relationshipTitleAttribute);
        });

        $this->getSelectedRecordUsing(static function (ModalTableSelect $component, $state): ?Model {
            return $component->getSelectedRecordFromRelationship($state);
        });

        $this->getOptionLabelsUsing(static function (ModalTableSelect $component, array $values): array {
            return $component->getOptionLabelsFromRelationship($values);
        });

        $this->saveRelationshipsUsing(static function (ModalTableSelect $component): void {
            $component->saveStateToRelationship();
        });

        $this->dehydrated(static fn (ModalTableSelect $component): bool => (! $component->isMultiple()) && $component->isSaved());

        return $this;
    }

    public function getSelectedRecordFromRelationship(mixed $state): ?Model
    {
        $relationship = $this->getRelationship();

        if (
            (! $this->modifyRelationshipQueryUsing) &&
            $this->shouldUseLoadedRelationshipForSelectedRecords &&
            ($relationship instanceof BelongsTo)
        ) {
            $record = $this->getRecord();

            if (
                ($record instanceof Model) &&
                $record->relationLoaded($this->getRelationshipName())
            ) {
                $relatedRecord = $record->getRelationValue($this->getRelationshipName());
                $relatedKey = $relatedRecord?->getAttribute($relationship->getOwnerKeyName());

                if (
                    ($relatedRecord instanceof Model) &&
                    ((string) (($relatedKey instanceof BackedEnum) ? $relatedKey->value : $relatedKey) === (string) $state)
                ) {
                    return $relatedRecord;
                }
            }
        }

        $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $this->getRelationship());

        $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

        $qualifiedRelatedKeyName = $this->getQualifiedRelatedKeyNameForRelationship($relationship);

        $relationshipQuery->where($qualifiedRelatedKeyName, $state);

        if ($this->modifyRelationshipQueryUsing instanceof Closure) {
            $relationshipQuery = $this->evaluate($this->modifyRelationshipQueryUsing, [
                'query' => $relationshipQuery,
                'search' => null,
            ]) ?? $relationshipQuery;
        }

        $record = $relationshipQuery->first();
        $relatedKey = $record?->getAttribute(Str::afterLast($qualifiedRelatedKeyName, '.'));

        if ((! $record) || ((string) (($relatedKey instanceof BackedEnum) ? $relatedKey->value : $relatedKey) !== (string) $state)) {
            return null;
        }

        return $record;
    }

    /**
     * @param  array<string | int>  $values
     * @return array<string | int, string>
     */
    public function getOptionLabelsFromRelationship(array $values): array
    {
        $relationship = $this->getRelationship();
        $record = $this->getRecord();
        $relationshipName = $this->getRelationshipName();

        if (
            (! $this->modifyRelationshipQueryUsing) &&
            $this->shouldUseLoadedRelationshipForSelectedRecords &&
            ($record instanceof Model) &&
            $record->relationLoaded($relationshipName) &&
            (
                ($relationship instanceof BelongsToMany) ||
                ($relationship instanceof HasOneOrMany)
            )
        ) {
            $relatedRecords = $record->getRelationValue($relationshipName);

            if ($relatedRecords instanceof Collection) {
                $relatedKeyName = ($relationship instanceof BelongsToMany)
                    ? $relationship->getRelatedKeyName()
                    : $relationship->getRelated()->getKeyName();

                $loadedKeys = $relatedRecords->pluck($relatedKeyName)->map(fn ($key): string => (string) $key)->all();
                $requestedKeys = array_map(fn (string | int $value): string => (string) $value, $values);

                if (empty(array_diff($requestedKeys, $loadedKeys))) {
                    $relationshipTitleAttribute = $this->getRelationshipTitleAttribute();

                    if (str_contains($relationshipTitleAttribute, '->')) {
                        $relationshipTitleAttribute = str_replace('->', '.', $relationshipTitleAttribute);
                    }

                    $filteredRecords = $relatedRecords->filter(
                        fn (Model $relatedRecord): bool => in_array(
                            (string) $relatedRecord->getAttribute($relatedKeyName),
                            $requestedKeys,
                            strict: true,
                        ),
                    );

                    if ($this->hasOptionLabelFromRecordUsingCallback()) {
                        return $filteredRecords
                            ->mapWithKeys(fn (Model $relatedRecord): array => [
                                $relatedRecord->getAttribute($relatedKeyName) => $this->getOptionLabelFromRecord($relatedRecord),
                            ])
                            ->toArray();
                    }

                    return $filteredRecords
                        ->pluck($relationshipTitleAttribute, $relatedKeyName)
                        ->toArray();
                }
            }
        }

        $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $this->getRelationship());

        $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

        $qualifiedRelatedKeyName = $this->getQualifiedRelatedKeyNameForRelationship($relationship);

        $relationshipQuery->whereIn($qualifiedRelatedKeyName, $values);

        if ($this->modifyRelationshipQueryUsing instanceof Closure) {
            $relationshipQuery = $this->evaluate($this->modifyRelationshipQueryUsing, [
                'query' => $relationshipQuery,
                'search' => null,
            ]) ?? $relationshipQuery;
        }

        if ($this->hasOptionLabelFromRecordUsingCallback()) {
            return $relationshipQuery
                ->get()
                ->mapWithKeys(fn (Model $record): array => [
                    $record->{Str::afterLast($qualifiedRelatedKeyName, '.')} => $this->getOptionLabelFromRecord($record),
                ])
                ->toArray();
        }

        $relationshipTitleAttribute = $this->getRelationshipTitleAttribute();

        if (str_contains($relationshipTitleAttribute, '->')) {
            if (! str_contains($relationshipTitleAttribute, ' as ')) {
                $relationshipTitleAttribute .= " as {$relationshipTitleAttribute}";
            }

            $relationshipTitleAttribute = $relationshipQuery->qualifyColumn($relationshipTitleAttribute);

            // `pluck()` only selects the aliased column if no columns are selected yet, but `RelationshipJoiner`
            // or a `modifyQueryUsing()` function may have selected some already.
            if (filled($relationshipQuery->getQuery()->columns)) {
                $relationshipQuery->addSelect($relationshipTitleAttribute);
            }
        } else {
            $relationshipTitleAttribute = $relationshipQuery->qualifyColumn($relationshipTitleAttribute);
        }

        return $relationshipQuery
            ->pluck($relationshipTitleAttribute, $qualifiedRelatedKeyName)
            ->toArray();
    }

    public function fillStateFromRelationship(): void
    {
        if (filled($this->getState())) {
            return;
        }

        $relationship = $this->getRelationship();
        $relationshipName = $this->getRelationshipName();

        if (
            (! $this->modifyRelationshipQueryUsing) &&
            (! str_contains($relationshipName, '.')) &&
            ($record = $this->getRecord()) instanceof Model &&
            $record->relationLoaded($relationshipName)
        ) {
            $relatedRecords = $record->getRelationValue($relationshipName);

            if (
                ($relationship instanceof BelongsToMany) ||
                ($relationship instanceof HasOneOrManyThrough)
            ) {
                // A `HasOneThrough` relationship returns a single record.
                $relatedKeys = Collection::wrap($relatedRecords)
                    ->pluck(($relationship instanceof BelongsToMany) ? $relationship->getRelatedKeyName() : $relationship->getRelated()->getKeyName())
                    ->map(static fn ($key): string => strval($key));

                $this->state(
                    $this->isMultiple()
                        ? $relatedKeys->all()
                        : $relatedKeys->first(),
                );

                return;
            }

            if ($relationship instanceof BelongsToThrough) {
                $this->state(
                    $relatedRecords?->getAttribute(
                        $relationship->getRelated()->getKeyName(),
                    ),
                );

                return;
            }

            if ($relationship instanceof HasMany) {
                $this->state(
                    $relatedRecords
                        ->pluck($relationship->getRelated()->getKeyName())
                        ->map(static fn ($key): string => strval($key))
                        ->all(),
                );

                return;
            }

            if ($relationship instanceof HasOne) {
                $this->state(
                    $relatedRecords?->getAttribute(
                        $relationship->getRelated()->getKeyName(),
                    ),
                );

                return;
            }

            /** @var BelongsTo $relationship */
            $this->state(
                $relatedRecords?->getAttribute(
                    $relationship->getOwnerKeyName(),
                ),
            );

            return;
        }

        if (
            ($relationship instanceof BelongsToMany) ||
            ($relationship instanceof HasOneOrManyThrough)
        ) {
            $this->modifyRelationshipQuery($relationship->getQuery());

            // A `HasOneThrough` relationship returns a single record.
            $relatedRecords = Collection::wrap($relationship->getResults());

            // Cast the related keys to a string, otherwise
            // JavaScript can't handle deselection.
            //
            // https://github.com/filamentphp/filament/issues/1111
            $relatedKeys = $relatedRecords
                ->pluck(($relationship instanceof BelongsToMany) ? $relationship->getRelatedKeyName() : $relationship->getRelated()->getKeyName())
                ->map(static fn ($key): string => strval($key));

            $this->state(
                $this->isMultiple()
                    ? $relatedKeys->all()
                    : $relatedKeys->first(),
            );

            return;
        }

        if ($relationship instanceof BelongsToThrough) {
            /** @var ?Model $relatedModel */
            $relatedModel = $relationship->getResults();

            $this->state(
                $relatedModel?->getAttribute(
                    $relationship->getRelated()->getKeyName(),
                ),
            );

            return;
        }

        if ($relationship instanceof HasMany) {
            $relationship->getQuery()->getQuery()->columns ??= [$relationship->getRelated()->qualifyColumn('*')];

            $this->modifyRelationshipQuery($relationship->getQuery());

            /** @var Collection $relatedRecords */
            $relatedRecords = $relationship->getResults();

            $this->state(
                // Cast the related keys to a string, otherwise
                // JavaScript can't handle deselection.
                //
                // https://github.com/filamentphp/filament/issues/1111
                $relatedRecords
                    ->pluck($relationship->getRelated()->getKeyName())
                    ->map(static fn ($key): string => strval($key))
                    ->all(),
            );

            return;
        }

        if ($relationship instanceof HasOne) {
            $relationship->getQuery()->getQuery()->columns ??= [$relationship->getRelated()->qualifyColumn('*')];

            $this->modifyRelationshipQuery($relationship->getQuery());

            $relatedModel = $relationship->getResults();

            $this->state(
                $relatedModel?->getAttribute(
                    $relationship->getRelated()->getKeyName(),
                ),
            );

            return;
        }

        /** @var BelongsTo $relationship */
        $relatedModel = $relationship->getResults();

        $this->state(
            $relatedModel?->getAttribute(
                $relationship->getOwnerKeyName(),
            ),
        );
    }

    protected function modifyRelationshipQuery(Builder $query): void
    {
        if (! $this->modifyRelationshipQueryUsing instanceof Closure) {
            return;
        }

        app(RelationshipJoiner::class)->scopeQueryToModifiedQuery($query, $this->evaluate($this->modifyRelationshipQueryUsing, [
            'query' => $query,
            'search' => null,
        ]));
    }

    public function saveStateToRelationship(): void
    {
        $relationship = $this->getRelationship();
        $record = $this->getRecord();
        $relationshipName = $this->getRelationshipName();
        $state = $this->getState();

        if (($relationship instanceof HasOne) || ($relationship instanceof HasMany)) {
            $relatedKeys = empty($state) ? [] : Arr::wrap($state);
            $qualifiedRelatedKeyName = $relationship->getRelated()->getQualifiedKeyName();

            // Only records that were deselected or newly selected are updated. The foreign key
            // of the others may not be nullable, and their timestamps should not change.
            $query = $relationship->getQuery()->whereNotIn($qualifiedRelatedKeyName, $relatedKeys);

            $this->modifyRelationshipQuery($query);

            $query->update([
                $relationship->getForeignKeyName() => null,
            ]);

            if ($relatedKeys) {
                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn () => $this->getRelationship());
                $foreignKeyValue = $record->getAttribute($relationship->getLocalKeyName());

                $query = $relationship->getQuery()
                    ->whereIn($qualifiedRelatedKeyName, $relatedKeys)
                    ->where(static fn (Builder $query) => $query
                        ->whereNull($relationship->getQualifiedForeignKeyName())
                        ->orWhere($relationship->getQualifiedForeignKeyName(), '!=', $foreignKeyValue));

                $this->modifyRelationshipQuery($query);

                $query->update([
                    $relationship->getForeignKeyName() => $foreignKeyValue,
                ]);
            }

            $record->unsetRelation($relationshipName);

            return;
        }

        if (
            ($relationship instanceof HasOneOrMany) ||
            ($relationship instanceof HasOneOrManyThrough) ||
            ($relationship instanceof BelongsToThrough)
        ) {
            return;
        }

        if (! $relationship instanceof BelongsToMany) {
            // Security: If the model is new and the foreign key is already
            // filled, don't overwrite it — the key may have been set by
            // authorization logic or event listeners before save.
            if (
                $record->wasRecentlyCreated &&
                filled($record->getAttributeValue($relationship->getForeignKeyName()))
            ) {
                return;
            }

            $relationship->associate($state);

            if ($record->wasRecentlyCreated) {
                $record->save();
            }

            return;
        }

        $this->modifyRelationshipQuery($relationship->getQuery());

        /** @var Collection $relatedRecords */
        $relatedRecords = $relationship->getResults();

        $state = Arr::wrap($state ?? []);

        $recordsToDetach = array_diff(
            $relatedRecords
                ->pluck($relationship->getRelatedKeyName())
                ->map(static fn ($key): string => strval($key))
                ->all(),
            $state,
        );

        if (count($recordsToDetach) > 0) {
            $relationship->detach($recordsToDetach);
        }

        $pivotData = $this->getPivotData();

        if ($pivotData === []) {
            $relationship->sync($state, detaching: false);
            $record->unsetRelation($relationshipName);

            return;
        }

        $relationship->syncWithPivotValues($state, $pivotData, detaching: false);
        $record->unsetRelation($relationshipName);
    }

    public function getOptionLabelFromRecordUsing(?Closure $callback): static
    {
        $this->getOptionLabelFromRecordUsing = $callback;

        return $this;
    }

    public function hasOptionLabelFromRecordUsingCallback(): bool
    {
        return $this->getOptionLabelFromRecordUsing instanceof Closure;
    }

    public function getOptionLabelFromRecord(Model $record): string | Htmlable
    {
        return $this->evaluate(
            $this->getOptionLabelFromRecordUsing,
            namedInjections: [
                'record' => $record,
            ],
            typedInjections: [
                Model::class => $record,
                $record::class => $record,
            ],
        );
    }

    public function getRelationshipTitleAttribute(): ?string
    {
        return $this->evaluate($this->relationshipTitleAttribute);
    }

    public function getLabel(): string | Htmlable | null
    {
        if ($this->label === null && $this->hasRelationship()) {
            $label = (string) str($this->getRelationshipName())
                ->before('.')
                ->kebab()
                ->replace(['-', '_'], ' ')
                ->ucfirst();

            return ($this->shouldTranslateLabel) ? __($label) : $label;
        }

        return parent::getLabel();
    }

    public function getRelationship(): BelongsTo | BelongsToMany | HasOneOrMany | HasOneOrManyThrough | BelongsToThrough | null
    {
        if (! $this->hasRelationship()) {
            return null;
        }

        $record = $this->getModelInstance();

        $relationship = null;

        $relationshipName = $this->getRelationshipName();

        foreach (explode('.', $relationshipName) as $nestedRelationshipName) {
            if ($record->hasAttribute($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            if (! $record->isRelation($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            $relationship = $record->{$nestedRelationshipName}();
            $record = $relationship->getRelated();
        }

        if (! $relationship) {
            throw new LogicException("The relationship [{$relationshipName}] does not exist on the model [{$this->getModel()}].");
        }

        return $relationship;
    }

    public function getRelationshipName(): ?string
    {
        return $this->evaluate($this->relationship);
    }

    public function getSelectedRecord(): ?Model
    {
        $state = $this->getState();
        $statePath = $this->getStatePath();

        if (
            $this->cachedSelectedRecord instanceof Model &&
            ($this->cachedSelectedRecordState === $state) &&
            ($this->cachedSelectedRecordStatePath === $statePath)
        ) {
            return $this->cachedSelectedRecord;
        }

        if (blank($state)) {
            return $this->cachedSelectedRecord = null;
        }

        $this->cachedSelectedRecord = $this->evaluate($this->getSelectedRecordUsing);
        $this->cachedSelectedRecordState = $state;
        $this->cachedSelectedRecordStatePath = $statePath;

        return $this->cachedSelectedRecord;
    }

    public function hasRelationship(): bool
    {
        return filled($this->getRelationshipName());
    }

    protected function getQualifiedRelatedKeyNameForRelationship(Relation $relationship): string
    {
        if ($relationship instanceof BelongsToMany) {
            return $relationship->getQualifiedRelatedKeyName();
        }

        if (
            ($relationship instanceof HasOneOrMany) ||
            ($relationship instanceof HasOneOrManyThrough) ||
            ($relationship instanceof BelongsToThrough)
        ) {
            return $relationship->getRelated()->getQualifiedKeyName();
        }

        /** @var BelongsTo $relationship */

        return $relationship->getQualifiedOwnerKeyName();
    }

    /**
     * @return ?array<string>
     */
    public function getInValidationRuleValues(): ?array
    {
        $values = parent::getInValidationRuleValues();

        if ($values !== null) {
            return $values;
        }

        $state = $this->getState();

        if (blank($state)) {
            return null;
        }

        if ($this->isMultiple()) {
            $shouldUseLoadedRelationshipForSelectedRecords = $this->shouldUseLoadedRelationshipForSelectedRecords;
            $this->shouldUseLoadedRelationshipForSelectedRecords = false;

            try {
                return array_keys($this->getOptionLabels(withDefaults: false));
            } finally {
                $this->shouldUseLoadedRelationshipForSelectedRecords = $shouldUseLoadedRelationshipForSelectedRecords;
            }
        }

        $this->cachedSelectedRecord = null;
        $this->cachedSelectedRecordState = null;
        $this->cachedSelectedRecordStatePath = null;

        $shouldUseLoadedRelationshipForSelectedRecords = $this->shouldUseLoadedRelationshipForSelectedRecords;
        $this->shouldUseLoadedRelationshipForSelectedRecords = false;

        try {
            return blank($this->getOptionLabel(withDefault: false)) ? [] : null;
        } finally {
            $this->shouldUseLoadedRelationshipForSelectedRecords = $shouldUseLoadedRelationshipForSelectedRecords;
        }
    }

    public function hasInValidationOnMultipleValues(): bool
    {
        return $this->isMultiple();
    }

    public function tableConfiguration(string | Closure $tableConfiguration): static
    {
        $this->tableConfiguration = $tableConfiguration;

        return $this;
    }

    public function getTableConfiguration(): string
    {
        return $this->evaluate($this->tableConfiguration) ?? throw new LogicException('The [tableConfiguration()] method must be set when using a [TableSelect] component.');
    }

    /**
     * @return array<mixed>
     */
    public function getTableArguments(): array
    {
        return $this->evaluate($this->tableArguments) ?? [];
    }

    public function badge(bool | Closure | null $condition = true): static
    {
        $this->hasBadges = $condition;

        return $this;
    }

    public function hasBadges(): bool
    {
        return $this->evaluate($this->hasBadges) ?? $this->isMultiple();
    }

    public function badgeColor(string | Closure | null $color): static
    {
        $this->badgeColor = $color;

        return $this;
    }

    public function getBadgeColor(): ?string
    {
        return $this->evaluate($this->badgeColor);
    }

    /**
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        if ($this->hasCustomStateCasts()) {
            return parent::getDefaultStateCasts();
        }

        if ($this->isMultiple()) {
            return [app(OptionsArrayStateCast::class)];
        }

        return [app(OptionStateCast::class, ['isNullable' => true])];
    }

    public function toEmbeddedHtml(): string
    {
        $extraAttributes = $this->getExtraAttributes();
        $id = $this->getId();
        $isDisabled = $this->isDisabled();
        $isMultiple = $this->isMultiple();
        $hasBadges = $this->hasBadges();
        $badgeColor = $this->getBadgeColor();

        $optionLabel = $isMultiple ? null : $this->getOptionLabel();
        $optionLabels = $isMultiple ? $this->getOptionLabels() : [];
        $placeholder = $this->getPlaceholder();

        $attributes = (new FilamentComponentAttributeBag)
            ->merge([
                'aria-labelledby' => "{$id}-label",
                'id' => $id,
                'role' => 'group',
            ], escape: false)
            ->merge($extraAttributes, escape: false)
            ->merge(['aria-describedby' => $this->getAccessibilityAttributes()['aria-describedby'] ?? null], escape: false)
            ->class([
                'fi-fo-modal-table-select',
                'fi-fo-modal-table-select-disabled' => $isDisabled,
                'fi-fo-modal-table-select-multiple' => $isMultiple,
            ]);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php if (((! $isMultiple) && filled($optionLabel)) || ($isMultiple && filled($optionLabels))) { ?>
                <?php if ($isMultiple && $hasBadges) { ?>
                    <div class="fi-fo-modal-table-select-badges-ctn">
                        <?php foreach ($optionLabels as $loopOptionLabel) { ?>
                            <?= $this->generateBadgeHtml($loopOptionLabel, $badgeColor) ?>
                        <?php } ?>
                    </div>
                <?php } else { ?>
                    <div>
                        <?php if ($hasBadges) { ?>
                            <?= $this->generateBadgeHtml($optionLabel, $badgeColor) ?>
                        <?php } elseif ($isMultiple) { ?>
                            <?php $isLastOption = false; ?>
                            <?php $optionLabelKeys = array_keys($optionLabels); ?>
                            <?php $optionLabelLastKey = end($optionLabelKeys); ?>
                            <?php foreach ($optionLabels as $optionLabelKey => $loopOptionLabel) { ?>
                                <?= e($loopOptionLabel) . (($optionLabelKey === $optionLabelLastKey) ? '' : ', ') ?>
                            <?php } ?>
                        <?php } else { ?>
                            <?= e($optionLabel) ?>
                        <?php } ?>
                    </div>
                <?php } ?>
            <?php } elseif (filled($placeholder)) { ?>
                <div class="fi-fo-modal-table-select-placeholder">
                    <?= e($placeholder) ?>
                </div>
            <?php } ?>

            <?php if ((! $isDisabled) && ($selectAction = $this->getAction('select'))) { ?>
                <div>
                    <?= $selectAction->toHtml() ?>
                </div>
            <?php } ?>
        </div>

        <?php return $this->wrapEmbeddedHtml(ob_get_clean(), labelTag: 'div');
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function generateBadgeHtml(string | Htmlable $label, ?string $color): string
    {
        $attributes = (new FilamentComponentAttributeBag)
            ->class([
                'fi-badge',
                'fi-size-md',
            ])
            ->color(BadgeComponent::class, $color ?? 'primary');

        ob_start(); ?>

        <span <?= $attributes->toHtml() ?>>
            <span class="fi-badge-label-ctn">
                <span class="fi-badge-label">
                    <?= e($label) ?>
                </span>
            </span>
        </span>

        <?php return ob_get_clean();
    }
}
