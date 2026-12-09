<?php

namespace Filament\Support\Concerns;

use Closure;
use Filament\Forms\Components\RichEditor\Models\Contracts\HasRichContent;
use Filament\Support\ArrayRecord;
use Filament\Tables\Columns\Column;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Stringable;
use LogicException;
use Znck\Eloquent\Relations\BelongsToThrough;

trait HasCellState
{
    protected mixed $defaultState = null;

    protected mixed $getStateUsing = null;

    protected string | Closure | null $separator = null;

    protected bool | Closure $isDistinctList = false;

    protected ?string $inverseRelationshipName = null;

    /**
     * @var array<string, mixed>
     */
    protected array $cachedState = [];

    /**
     * @var array<string, array<Model>>
     */
    protected array $cachedRelatedRecords = [];

    protected ?bool $cachedHasMultipleRelationship = null;

    protected ?Relation $cachedRelationship = null;

    protected ?bool $cachedHasRelationship = null;

    protected ?string $cachedRelationshipName = null;

    protected ?string $cachedFullAttributeName = null;

    protected ?string $cachedAttributeName = null;

    protected ?bool $cachedHasNestedMorphToRelationship = null;

    public function inverseRelationship(?string $name): static
    {
        $this->inverseRelationshipName = $name;

        return $this;
    }

    public function distinctList(bool | Closure $condition = true): static
    {
        $this->isDistinctList = $condition;

        return $this;
    }

    public function getStateUsing(mixed $callback): static
    {
        $this->getStateUsing = $callback;

        return $this;
    }

    public function state(mixed $state): static
    {
        $this->getStateUsing($state);

        return $this;
    }

    public function default(mixed $state): static
    {
        $this->defaultState = $state;

        return $this;
    }

    public function isDistinctList(): bool
    {
        return (bool) $this->evaluate($this->isDistinctList);
    }

    public function getDefaultState(): mixed
    {
        return $this->evaluate($this->defaultState);
    }

    public function getState(): mixed
    {
        return $this->cacheState(function (): mixed {
            $state = ($this->getStateUsing !== null) ?
                $this->evaluate($this->getStateUsing) :
                $this->getStateFromRecord();

            if (is_string($state) && ($separator = $this->getSeparator())) {
                $state = explode($separator, $state);
                $state = (count($state) === 1 && blank($state[0])) ?
                    [] :
                    $state;
            }

            if (blank($state)) {
                $state = $this->getDefaultState();
            }

            return $state;
        });
    }

    public function getStateFromRecord(): mixed
    {
        $record = $this->getRecord();

        $this->cacheRelatedRecords([]);

        if ($record instanceof Model) {
            $relationship = $this->getRelationship($record);

            if ($relationship instanceof Relation) {
                $relationshipAttribute = $this->getFullAttributeName($record);
                $relatedRecords = [];
                $relationshipResults = $this->getRelationshipResults($record);

                if ((count($relationshipResults) === 1) && (! $this->hasMultipleRelationship($record))) {
                    $this->cacheRelatedRecords([reset($relationshipResults)]);
                }

                $state = collect($relationshipResults)
                    ->reduce(
                        function (Collection $carry, Model $record) use (&$relatedRecords, $relationshipAttribute): Collection {
                            if (
                                ($record instanceof HasRichContent) &&
                                $record->hasRichContentAttribute($relationshipAttribute)
                            ) {
                                $state = $record->getRichContentAttribute($relationshipAttribute);
                            } else {
                                $state = data_get($record, $relationshipAttribute);
                            }

                            if (blank($state)) {
                                return $carry;
                            }

                            $relatedRecords[] = $record;

                            return $carry->push($state);
                        },
                        initial: collect(),
                    )
                    ->when(
                        $this->isDistinctList(),
                        function (Collection $state) use (&$relatedRecords): Collection {
                            $uniqueStateKeys = $state->unique()->keys();
                            $relatedRecords = Arr::only($relatedRecords, $uniqueStateKeys->all());

                            return $state->only($uniqueStateKeys);
                        },
                    )
                    ->values();

                if (! $state->count()) {
                    return null;
                }

                $this->cacheRelatedRecords(array_values($relatedRecords));

                if (($state->count() < 2) && (! $this->hasMultipleRelationship($record))) {
                    return $state->first();
                }

                return $state->all();
            }
        }

        $name = $this->getName();

        if (
            ($record instanceof HasRichContent) &&
            $record->hasRichContentAttribute($name)
        ) {
            $state = $record->getRichContentAttribute($name);
        } else {
            $state = data_get($record, $name);
        }

        return $state;
    }

    public function clearCachedState(): void
    {
        $this->cachedState = [];
        $this->cachedRelatedRecords = [];
    }

    /**
     * @internal
     *
     * @return array<Model>
     */
    public function getRelatedRecords(): array
    {
        $this->getState();

        $recordKey = $this->getStateCacheKey();

        if (blank($recordKey)) {
            return [];
        }

        return $this->cachedRelatedRecords[$recordKey] ?? [];
    }

    public function separator(string | Closure | null $separator = ','): static
    {
        $this->separator = $separator;

        return $this;
    }

    public function getSeparator(): ?string
    {
        return $this->evaluate($this->separator);
    }

    public function hasRelationship(Model $record): bool
    {
        if (isset($this->cachedHasRelationship)) {
            return $this->cachedHasRelationship;
        }

        $name = $this->getName();

        if (! str($name)->contains('.')) {
            return $this->cachedHasRelationship = false;
        }

        if ($record->hasAttribute((string) str($name)->before('.'))) {
            return $this->cachedHasRelationship = false;
        }

        return $this->cachedHasRelationship = $record->isRelation((string) str($name)->before('.'));
    }

    /**
     * @deprecated Use `hasRelationship()` instead.
     */
    public function queriesRelationships(Model $record): bool
    {
        return $this->hasRelationship($record);
    }

    public function getRelationship(Model $record, ?string $relationshipName = null): ?Relation
    {
        $hasNestedMorphToRelationship = $this->hasNestedMorphToRelationship($record);

        if ($this->cachedRelationship instanceof Relation && (! $hasNestedMorphToRelationship)) {
            return $this->cachedRelationship;
        }

        if (isset($relationshipName)) {
            $nameParts = explode('.', $relationshipName);
        } else {
            $name = $this->getName();

            if (! str_contains($name, '.')) {
                return null;
            }

            $nameParts = explode('.', $name);
            array_pop($nameParts);
        }

        $relationship = null;

        foreach ($nameParts as $namePart) {
            if ($record->hasAttribute($namePart)) {
                break;
            }

            if (! $record->isRelation($namePart)) {
                break;
            }

            $relationship = $record->{$namePart}();
            $record = $relationship->getRelated();
        }

        if ($hasNestedMorphToRelationship) {
            return $relationship;
        }

        return $this->cachedRelationship = $relationship;
    }

    public function hasMultipleRelationship(Model $record): bool
    {
        $hasNestedMorphToRelationship = $this->hasNestedMorphToRelationship($record);

        if (isset($this->cachedHasMultipleRelationship) && (! $hasNestedMorphToRelationship)) {
            return $this->cachedHasMultipleRelationship;
        }

        $hasMultipleRelationship = false;

        $relationships = explode('.', $this->getRelationshipName($record));

        while (count($relationships)) {
            $currentRelationshipName = array_shift($relationships);

            $currentRelationshipValue = $record->getRelationValue($currentRelationshipName);

            if ($currentRelationshipValue instanceof Collection) {
                $hasMultipleRelationship = true;

                break;
            }

            if (! $currentRelationshipValue instanceof Model) {
                break;
            }

            if (! count($relationships)) {
                break;
            }

            $record = $currentRelationshipValue;
        }

        if ($hasNestedMorphToRelationship) {
            return $hasMultipleRelationship;
        }

        return $this->cachedHasMultipleRelationship = $hasMultipleRelationship;
    }

    /**
     * @param  array<string> | null  $relationships
     * @return array<Model>
     */
    public function getRelationshipResults(Model $record, ?array $relationships = null): array
    {
        $results = [];

        $relationships ??= explode('.', $this->getRelationshipName($record));

        while (count($relationships)) {
            $currentRelationshipName = array_shift($relationships);

            $currentRelationshipValue = $record->getRelationValue($currentRelationshipName);

            if ($currentRelationshipValue instanceof Collection) {
                if (! count($relationships)) {
                    $results = [
                        ...$results,
                        ...$currentRelationshipValue->all(),
                    ];

                    continue;
                }

                foreach ($currentRelationshipValue as $valueRecord) {
                    $results = [
                        ...$results,
                        ...$this->getRelationshipResults(
                            $valueRecord,
                            $relationships,
                        ),
                    ];
                }

                break;
            }

            if (! $currentRelationshipValue instanceof Model) {
                break;
            }

            if (! count($relationships)) {
                $results[] = $currentRelationshipValue;

                break;
            }

            $record = $currentRelationshipValue;
        }

        return $results;
    }

    public function getAttributeName(Model $record): string
    {
        $hasNestedMorphToRelationship = $this->hasNestedMorphToRelationship($record);

        if (($this->cachedAttributeName !== null) && (! $hasNestedMorphToRelationship)) {
            return $this->cachedAttributeName;
        }

        $name = $this->getName();

        if (! str($name)->contains('.')) {
            return $this->cachedAttributeName = $name;
        }

        $nameParts = explode('.', $name);
        $lastPart = array_pop($nameParts);

        foreach ($nameParts as $namePart) {
            if ($record->hasAttribute($namePart)) {
                break;
            }

            if (! $record->isRelation($namePart)) {
                break;
            }

            array_shift($nameParts);
            $record = $record->{$namePart}()->getRelated();
        }

        $attributeName = Arr::first([...$nameParts, $lastPart]);

        if ($hasNestedMorphToRelationship) {
            return $attributeName;
        }

        return $this->cachedAttributeName = $attributeName;
    }

    public function getFullAttributeName(Model $record): string
    {
        $hasNestedMorphToRelationship = $this->hasNestedMorphToRelationship($record);

        if (($this->cachedFullAttributeName !== null) && (! $hasNestedMorphToRelationship)) {
            return $this->cachedFullAttributeName;
        }

        $name = $this->getName();

        if (! str($name)->contains('.')) {
            return $this->cachedFullAttributeName = $name;
        }

        $nameParts = explode('.', $name);
        $lastPart = array_pop($nameParts);

        foreach ($nameParts as $namePart) {
            if ($record->hasAttribute($namePart)) {
                break;
            }

            if (! $record->isRelation($namePart)) {
                break;
            }

            array_shift($nameParts);
            $record = $record->{$namePart}()->getRelated();
        }

        $fullAttributeName = implode('.', [...$nameParts, $lastPart]);

        if ($hasNestedMorphToRelationship) {
            return $fullAttributeName;
        }

        return $this->cachedFullAttributeName = $fullAttributeName;
    }

    public function getInverseRelationshipName(Model $record): string
    {
        if (filled($this->inverseRelationshipName)) {
            return $this->inverseRelationshipName;
        }

        $nameParts = explode('.', $this->getName());
        array_pop($nameParts);

        $inverseRelationshipParts = [];

        foreach ($nameParts as $namePart) {
            if ($record->hasAttribute($namePart)) {
                break;
            }

            if (! $record->isRelation($namePart)) {
                break;
            }

            $relationship = $record->{$namePart}();
            $record = $relationship->getRelated();

            $inverseNestedRelationshipName = (string) str(class_basename($relationship->getParent()::class))
                ->when(
                    ($relationship instanceof BelongsTo ||
                        $relationship instanceof BelongsToMany ||
                        $relationship instanceof BelongsToThrough),
                    fn (Stringable $name) => $name->plural(),
                )
                ->camel();

            if ($record->hasAttribute($inverseNestedRelationshipName) || (! $record->isRelation($inverseNestedRelationshipName))) {
                // The conventional relationship doesn't exist, but we can
                // attempt to use the original relationship name instead.

                if ($record->hasAttribute($namePart) || (! $record->isRelation($namePart))) {
                    $recordClass = $record::class;

                    throw new LogicException("When trying to guess the inverse relationship for column [{$this->getName()}], relationship [{$inverseNestedRelationshipName}] was not found on model [{$recordClass}]. Please define a custom [inverseRelationship()] for this column.");
                }

                $inverseNestedRelationshipName = $namePart;
            }

            array_unshift($inverseRelationshipParts, $inverseNestedRelationshipName);
        }

        return $this->inverseRelationshipName = implode('.', $inverseRelationshipParts);
    }

    public function getRelationshipName(Model $record): ?string
    {
        $hasNestedMorphToRelationship = $this->hasNestedMorphToRelationship($record);

        if (($this->cachedRelationshipName !== null) && (! $hasNestedMorphToRelationship)) {
            return $this->cachedRelationshipName;
        }

        $name = $this->getName();

        if (! str($name)->contains('.')) {
            return null;
        }

        $nameParts = explode('.', $name);
        array_pop($nameParts);

        $relationshipParts = [];

        foreach ($nameParts as $namePart) {
            if ($record->hasAttribute($namePart)) {
                break;
            }

            if (! $record->isRelation($namePart)) {
                break;
            }

            $relationshipParts[] = $namePart;
            $record = $record->{$namePart}()->getRelated();
        }

        $relationshipName = implode('.', $relationshipParts);

        if ($hasNestedMorphToRelationship) {
            return $relationshipName;
        }

        return $this->cachedRelationshipName = $relationshipName;
    }

    /**
     * When the name of a cell traverses a `MorphTo` relationship and then continues deeper,
     * the remainder of the path resolves against the concrete related model of each record,
     * which may differ between records and is unknown while the query is being built. In
     * that case, the relationship and attribute names cannot be cached across records and
     * must be resolved fresh for each one.
     */
    public function hasNestedMorphToRelationship(Model $record): bool
    {
        if (isset($this->cachedHasNestedMorphToRelationship)) {
            return $this->cachedHasNestedMorphToRelationship;
        }

        $name = $this->getName();

        if (! str($name)->contains('.')) {
            return $this->cachedHasNestedMorphToRelationship = false;
        }

        $nameParts = explode('.', $name);
        array_pop($nameParts);

        $lastNamePartIndex = count($nameParts) - 1;

        foreach ($nameParts as $namePartIndex => $namePart) {
            if ($record->hasAttribute($namePart)) {
                break;
            }

            if (! $record->isRelation($namePart)) {
                break;
            }

            $relationship = $record->{$namePart}();

            if ($relationship instanceof MorphTo) {
                return $this->cachedHasNestedMorphToRelationship = ($namePartIndex < $lastNamePartIndex);
            }

            $record = $relationship->getRelated();
        }

        return $this->cachedHasNestedMorphToRelationship = false;
    }

    protected function cacheState(Closure $state): mixed
    {
        if (! $this->getRecord()) {
            return null;
        }

        $recordKey = $this->getStateCacheKey();

        if (blank($recordKey)) {
            return $state();
        }

        if (array_key_exists($recordKey, $this->cachedState)) {
            return $this->cachedState[$recordKey];
        }

        return $this->cachedState[$recordKey] = $state();
    }

    /**
     * @param  array<Model>  $records
     */
    protected function cacheRelatedRecords(array $records): void
    {
        if (
            (! ($this instanceof Column)) ||
            (! $this->hasTable()) ||
            (! ($this->getRecord() instanceof Model)) ||
            blank($recordKey = $this->getStateCacheKey())
        ) {
            return;
        }

        $this->cachedRelatedRecords[$recordKey] = $records;
    }

    protected function getStateCacheKey(): ?string
    {
        $record = $this->getRecord();

        if (! $record) {
            return null;
        }

        if ($this instanceof Column) {
            if ($this->cachedStateCacheKey !== null) {
                return $this->cachedStateCacheKey;
            }

            if (
                ($record instanceof Model) &&
                blank($record->getKey()) &&
                (! $this->getTable()->hasPivotRecordKeys())
            ) {
                return null;
            }

            return $this->getLivewire()->getTableRecordKey($record);
        }

        if (is_array($record)) { /** @phpstan-ignore function.impossibleType */
            return (string) ($record[ArrayRecord::getKeyName()] ?? null); /** @phpstan-ignore nullCoalesce.offset */
        }

        return (string) $record->getKey();
    }

    /**
     * @deprecated Use `getStateUsingCallback()` instead.
     */
    public function getGetStateUsingCallback(): mixed
    {
        return $this->getStateUsingCallback();
    }

    public function getStateUsingCallback(): mixed
    {
        return $this->getStateUsing;
    }
}
