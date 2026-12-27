<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use WeakMap;

trait BelongsToModel
{
    /**
     * @var Model | array<string, mixed> | class-string<Model> | Closure | null
     */
    public Model | array | string | Closure | null $model = null;

    /**
     * @param  Model | array<string, mixed> | class-string<Model> | Closure | null  $model
     */
    public function model(Model | array | string | Closure | null $model = null): static
    {
        $this->model = $model;

        return $this;
    }

    /**
     * @param  Model | array<string, mixed> | Closure | null  $record
     */
    public function record(Model | array | Closure | null $record): static
    {
        $this->model($record);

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
            $this->model(static function (Schema $schema) use ($model, $originalRecord, $record): mixed {
                $evaluatedModel = $schema->evaluate($model);

                return ($evaluatedModel === $originalRecord) ? $record : $evaluatedModel;
            });
        } elseif ($model === $originalRecord) {
            $this->record($record);
        }

        // Include static definitions without initializing dynamic schemas or their state.
        foreach ($this->cachedComponents ?? Arr::wrap($this->components) as $component) {
            if ($component instanceof Component) {
                $component->replaceRecord($originalRecord, $record, $updatedObjects);
            }
        }
    }

    public function saveRelationships(): void
    {
        foreach ($this->getComponents(withActions: false, withHidden: true) as $component) {
            $component->saveRelationshipsBeforeChildren();

            foreach ($component->getChildSchemasForRelationshipSaving() as $childSchema) {
                $childSchema->saveRelationships();
            }

            $component->saveRelationships();
        }
    }

    /**
     * Whether this child schema excludes the relationships of all of its components from saving. A directly hidden
     * schema always does. A schema disabled directly or by an ancestor schema, including the top-level schema, does
     * unless the component that the disabled schema belongs to saves relationships when disabled. Disabling by a component is decided by
     * that component's own `shouldSaveRelationships()`.
     *
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function isExcludedFromRelationshipSaving(bool $isSavedWhenDisabled): bool
    {
        if ($this->isDirectlyHidden()) {
            return true;
        }

        if ($isSavedWhenDisabled) {
            return false;
        }

        $schema = $this;

        do {
            $component = $schema->getParentComponent();

            // A component that saves relationships when disabled opts in everything below it. Disabled schemas below
            // it without their own opt-in were already checked on the way up.
            if (($schema !== $this) && $component?->shouldSaveRelationshipsWhenDisabled()) {
                return false;
            }

            if ($schema->isDirectlyDisabled()) {
                return true;
            }

            $schema = $component?->getContainer();
        } while ($schema);

        return false;
    }

    protected function cacheRelationshipSaveEligibility(): void
    {
        foreach ($this->getComponents(withActions: false, withHidden: true) as $component) {
            foreach ($component->cacheRelationshipSaveEligibility() as $childSchema) {
                $childSchema->cacheRelationshipSaveEligibility();
            }
        }
    }

    public function loadStateFromRelationships(bool $shouldHydrate = false): void
    {
        foreach ($this->getComponents(withActions: false, withHidden: true) as $component) {
            $component->loadStateFromRelationships($shouldHydrate);

            foreach ($component->getChildSchemas(withHidden: true) as $childSchema) {
                $childSchema->loadStateFromRelationships($shouldHydrate);
            }
        }
    }

    /**
     * @return class-string<Model>|null
     */
    public function getModel(): ?string
    {
        $this->model = $this->evaluate($this->model);

        if ($this->model instanceof Model) {
            return $this->model::class;
        }

        if (is_array($this->model)) {
            return null;
        }

        if (filled($this->model)) {
            return $this->model;
        }

        return $this->getParentComponent()?->getModel();
    }

    /**
     * @return Model | array<string, mixed> | null
     */
    public function getRecord(bool $withParentComponentRecord = true): Model | array | null
    {
        $this->model = $this->evaluate($this->model);

        if (($this->model instanceof Model) || is_array($this->model)) {
            return $this->model;
        }

        if (is_string($this->model)) {
            return null;
        }

        if (! $withParentComponentRecord) {
            return null;
        }

        return $this->getParentComponent()?->getRecord();
    }

    public function getModelInstance(): ?Model
    {
        $this->model = $this->evaluate($this->model);

        if (($this->model === null) || is_array($this->model)) {
            return $this->getParentComponent()?->getModelInstance();
        }

        if ($this->model instanceof Model) {
            return $this->model;
        }

        return app($this->model);
    }
}
