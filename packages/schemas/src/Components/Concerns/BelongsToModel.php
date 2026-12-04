<?php

namespace Filament\Schemas\Components\Concerns;

use Closure;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use LogicException;
use WeakMap;

trait BelongsToModel
{
    /**
     * @var Model | array<string, mixed> | class-string<Model> | Closure | null
     */
    protected Model | array | string | Closure | null $model = null;

    protected ?Closure $loadStateFromRelationshipsUsing = null;

    protected ?Closure $saveRelationshipsUsing = null;

    protected ?Closure $saveRelationshipsBeforeChildrenUsing = null;

    protected bool | Closure $shouldSaveRelationshipsWhenDisabled = false;

    protected bool | Closure $shouldSaveRelationshipsWhenHidden = false;

    protected ?bool $cachedRelationshipSaveEligibility = null;

    /**
     * @var array<Schema> | null
     */
    protected ?array $cachedChildSchemasForRelationshipSaving = null;

    /**
     * @param  Model | array<string, mixed> | class-string<Model> | Closure | null  $model
     */
    public function model(Model | array | string | Closure | null $model = null): static
    {
        $this->model = $model;

        return $this;
    }

    /**
     * @param  Model | array<string, mixed> | null  $originalRecord
     * @param  Model | array<string, mixed>  $record
     * @param  WeakMap<Component | Schema, bool> | null  $updatedObjects
     *
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function replaceRecord(Model | array | null $originalRecord, Model | array $record, ?WeakMap $updatedObjects = null): void
    {
        $updatedObjects ??= new WeakMap;

        if (isset($updatedObjects[$this])) {
            return;
        }

        $updatedObjects[$this] = true;

        if (($model = $this->model) instanceof Closure) {
            $this->model(static function (Component $component) use ($model, $originalRecord, $record): mixed {
                $evaluatedModel = $component->evaluate($model);

                return ($evaluatedModel === $originalRecord) ? $record : $evaluatedModel;
            });
        } elseif ($model === $originalRecord) {
            $this->model($record);
        }

        foreach ([...array_values($this->cachedDefaultChildSchemas ?? []), ...array_values($this->cachedChildSchemas), ...array_values($this->childComponents)] as $children) {
            foreach (Arr::wrap($children) as $child) {
                if (($child instanceof Schema) || ($child instanceof Component)) {
                    $child->replaceRecord($originalRecord, $record, $updatedObjects);
                }
            }
        }
    }

    public function saveRelationships(): void
    {
        $callback = $this->saveRelationshipsUsing;

        if (! $callback) {
            return;
        }

        if (! $this->shouldSaveRelationships()) {
            return;
        }

        if (! ($this->getRecord()?->exists)) {
            return;
        }

        $this->evaluate($callback);
    }

    public function saveRelationshipsBeforeChildren(): void
    {
        $callback = $this->saveRelationshipsBeforeChildrenUsing;

        if (! $callback) {
            return;
        }

        if (! $this->shouldSaveRelationships()) {
            return;
        }

        if (! ($this->getRecord()?->exists)) {
            return;
        }

        $this->evaluate($callback);
    }

    /**
     * @return array<Schema>
     *
     * @internal
     */
    public function cacheRelationshipSaveEligibility(): array
    {
        $this->cachedRelationshipSaveEligibility = null;
        $this->cachedChildSchemasForRelationshipSaving = null;

        if ($this->saveRelationshipsUsing || $this->saveRelationshipsBeforeChildrenUsing) {
            $this->cachedRelationshipSaveEligibility = $this->shouldSaveRelationships();
        }

        return $this->cachedChildSchemasForRelationshipSaving = $this->getChildSchemasForRelationshipSaving();
    }

    /**
     * Moves the relationship saving decisions made when the form was submitted from repeater or builder item keys
     * to new item keys, such as when items are re-keyed to copies of their records. Only items that were allowed
     * to save relationships at submission are moved, and their decisions are never calculated again.
     *
     * @param  array<array-key, array-key>  $keys  Submitted item keys, mapped to their new keys.
     */
    public function moveRelationshipSavingToKeys(array $keys): static
    {
        if ($this->cachedChildSchemasForRelationshipSaving === null) {
            return $this;
        }

        if (count(array_unique($keys)) !== count($keys)) {
            throw new LogicException('Cannot move relationship saving from multiple items to the same key.');
        }

        $childSchemas = array_diff_key($this->cachedChildSchemasForRelationshipSaving, $keys);
        $movedChildSchemas = [];

        foreach ($keys as $originalKey => $key) {
            // Another item's submission decisions must never be replaced, or its excluded state could be saved.
            if (array_key_exists($key, $childSchemas) || array_key_exists($key, $movedChildSchemas)) {
                throw new LogicException("Cannot move relationship saving to [{$key}], as another item is already saved there.");
            }

            $childSchema = $this->cachedChildSchemasForRelationshipSaving[$originalKey] ?? null;

            if (! $childSchema) {
                continue;
            }

            static::forgetRelationshipRecordsInMovedSchema($childSchema);

            $movedChildSchemas[$key] = [$originalKey, $childSchema];
        }

        // Only rename items once every move is known to be valid, so a failed move does not leave them half-moved.
        foreach ($movedChildSchemas as $key => [$originalKey, $childSchema]) {
            // Repeater and builder items use their key as their state path.
            if ($childSchema->getStatePath(isAbsolute: false) === (string) $originalKey) {
                $childSchema->statePath((string) $key);
                $childSchema->flushCachedAbsoluteStatePaths();
            }

            $childSchemas[$key] = $childSchema;
        }

        $this->cachedChildSchemasForRelationshipSaving = $childSchemas;

        return $this;
    }

    /**
     * Relationships inside a moved item cached the original item's related records, so they must load them again from
     * its new record. Nested relationship repeaters can't be moved, as their own items are keyed by the original records.
     */
    protected static function forgetRelationshipRecordsInMovedSchema(Schema $schema): void
    {
        foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
            if (method_exists($component, 'clearCachedExistingRecord')) {
                $component->clearCachedExistingRecord();
            } elseif (method_exists($component, 'clearCachedExistingRecords') && method_exists($component, 'getRelationshipName') && filled($component->getRelationshipName())) {
                throw new LogicException("Cannot move relationship saving to items containing the [{$component->getName()}] relationship repeater.");
            }

            foreach ($component->cachedChildSchemasForRelationshipSaving ?? [] as $childSchema) {
                static::forgetRelationshipRecordsInMovedSchema($childSchema);
            }
        }
    }

    /**
     * @return array<Schema>
     *
     * @internal
     */
    public function getChildSchemasForRelationshipSaving(): array
    {
        $childSchemas = $this->getChildSchemas(withHidden: $this->shouldSaveRelationshipsWhenHidden());

        if ($this->cachedChildSchemasForRelationshipSaving === null) {
            // Relationships inside this component are only saved when its own would be, which
            // already decides for components disabled with `disabled()`, so a disabled layout
            // using `saved()` saves them. A child schema disabled by a schema, including the
            // root, is only saved with `saveRelationshipsWhenDisabled()`, and a directly hidden
            // child schema never is.
            if (! $this->shouldSaveRelationships()) {
                return [];
            }

            $shouldSaveRelationshipsWhenDisabled = $this->shouldSaveRelationshipsWhenDisabled();

            return array_filter(
                $childSchemas,
                static fn (Schema $schema): bool => (! $schema->isDirectlyHidden()) && ($shouldSaveRelationshipsWhenDisabled || (! static::isDisabledBySchema($schema))),
            );
        }

        $cachedChildSchemas = [];

        foreach ($this->cachedChildSchemasForRelationshipSaving as $key => $childSchema) {
            if (! isset($childSchemas[$key])) {
                continue;
            }

            // A singular relationship can rebuild its schema after creating its record.
            // Keep the submitted components and their eligibility, but bind the new model.
            if ($childSchema !== $childSchemas[$key]) {
                $childSchema->model($childSchemas[$key]->model);

                // Array-backed schemas share components that may have been reparented.
                foreach ($childSchema->getComponents(withActions: false, withHidden: true) as $component) {
                    $component->container($childSchema);
                }
            }

            $cachedChildSchemas[$key] = $childSchema;
        }

        return $cachedChildSchemas;
    }

    protected static function isDisabledBySchema(Schema $schema): bool
    {
        do {
            if ($schema->isDirectlyDisabled()) {
                return true;
            }

            $schema = $schema->getParentComponent()?->getContainer();
        } while ($schema);

        return false;
    }

    /**
     * @internal
     */
    public function shouldSaveRelationships(): bool
    {
        if ($this->cachedRelationshipSaveEligibility === false) {
            return false;
        }

        $isDisabled = $this->isDisabled();
        $isHidden = $this->isHidden();
        $isSaved = $this->isSaved();

        if ($isDisabled && (! $this->shouldSaveRelationshipsWhenDisabled()) && (! $isSaved)) {
            return false;
        }

        if ($isHidden && (! $this->shouldSaveRelationshipsWhenHidden())) {
            return false;
        }

        // `saveRelationshipsWhenDisabled()` overrides the `saved(false)` that `disabled()` sets, but
        // `saveRelationshipsWhenHidden()` does not override `saved(false)`.
        return $isDisabled || $isSaved;
    }

    public function loadStateFromRelationships(bool $shouldHydrate = false): void
    {
        $callback = $this->loadStateFromRelationshipsUsing;

        if (! $callback) {
            return;
        }

        if (! $this->getRecord()?->exists) {
            return;
        }

        $this->evaluate($callback);

        if ($shouldHydrate) {
            $this->castStateAfterLoadingFromRelationships();

            $this->callAfterStateHydrated();

            foreach ($this->getChildSchemas(withHidden: true) as $childSchema) {
                $childSchema->callAfterStateHydrated();
            }

            $this->fillStateWithNull();
        }
    }

    public function castStateAfterLoadingFromRelationships(): void
    {
        foreach ($this->getChildSchemas(withHidden: true) as $childSchema) {
            foreach ($childSchema->getComponents(withActions: false, withHidden: true) as $component) {
                $component->castStateAfterLoadingFromRelationships();
            }
        }

        $rawState = $this->getRawState();
        $originalRawState = $rawState;

        foreach ($this->getStateCasts() as $stateCast) {
            $rawState = $stateCast->set($rawState);
        }

        if ($rawState !== $originalRawState) {
            $this->rawState($rawState);
        }
    }

    public function saveRelationshipsUsing(?Closure $callback): static
    {
        $this->saveRelationshipsUsing = $callback;

        return $this;
    }

    public function saveRelationshipsBeforeChildrenUsing(?Closure $callback): static
    {
        $this->saveRelationshipsBeforeChildrenUsing = $callback;

        return $this;
    }

    public function saveRelationshipsWhenDisabled(bool | Closure $condition = true): static
    {
        $this->shouldSaveRelationshipsWhenDisabled = $condition;

        return $this;
    }

    public function shouldSaveRelationshipsWhenDisabled(): bool
    {
        return (bool) $this->evaluate($this->shouldSaveRelationshipsWhenDisabled);
    }

    public function saveRelationshipsWhenHidden(bool | Closure $condition = true): static
    {
        $this->shouldSaveRelationshipsWhenHidden = $condition;

        return $this;
    }

    public function shouldSaveRelationshipsWhenHidden(): bool
    {
        return (bool) $this->evaluate($this->shouldSaveRelationshipsWhenHidden);
    }

    public function loadStateFromRelationshipsUsing(?Closure $callback): static
    {
        $this->loadStateFromRelationshipsUsing = $callback;

        return $this;
    }

    /**
     * @return class-string<Model>|null
     */
    public function getModel(): ?string
    {
        $model = $this->evaluate($this->model);

        if ($model instanceof Model) {
            return $model::class;
        }

        if (is_array($model)) {
            return null;
        }

        if (filled($model)) {
            return $model;
        }

        return $this->getContainer()->getModel();
    }

    /**
     * @return Model | array<string, mixed> | null
     */
    public function getRecord(bool $withContainerRecord = true): Model | array | null
    {
        $model = $this->evaluate($this->model);

        if (($model instanceof Model) || is_array($model)) {
            return $model;
        }

        if (is_string($model)) {
            return null;
        }

        if (! $withContainerRecord) {
            return null;
        }

        return $this->getContainer()->getRecord();
    }

    public function getModelInstance(): ?Model
    {
        $model = $this->evaluate($this->model);

        if (($model === null) || is_array($model)) {
            return $this->getContainer()->getModelInstance();
        }

        if ($model instanceof Model) {
            return $model;
        }

        return app($model);
    }
}
