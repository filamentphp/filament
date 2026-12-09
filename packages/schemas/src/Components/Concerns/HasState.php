<?php

namespace Filament\Schemas\Components\Concerns;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor\Models\Contracts\HasRichContent;
use Filament\Infolists\Components\Entry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\StateCasts\Contracts\ReadOnlyStateCast;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use LogicException;

use function Livewire\store;

trait HasState
{
    use CanGetStateFromRelationships;

    protected ?Closure $afterStateHydrated = null;

    /**
     * @var array<Closure>
     */
    protected array $afterStateUpdated = [];

    protected int $afterStateUpdatedHookIndex = 0;

    /**
     * @var array<string | Closure>
     */
    protected array $afterStateUpdatedJs = [];

    protected ?Closure $beforeStateDehydrated = null;

    protected bool $shouldUpdateValidatedStateAfterBeforeStateDehydratedRuns = false;

    protected mixed $defaultState = null;

    protected ?Closure $dehydrateStateUsing = null;

    protected ?Closure $mutateDehydratedStateUsing = null;

    protected ?Closure $mutateStateForValidationUsing = null;

    protected bool $hasDefaultState = false;

    protected bool | Closure | null $isDehydrated = null;

    protected bool | Closure $isDehydratedWhenHidden = false;

    protected bool | Closure $isSaved = true;

    protected bool | Closure $isValidatedWhenNotDehydrated = true;

    protected ?string $statePath = null;

    protected string $cachedAbsoluteStatePath;

    protected mixed $getConstantStateUsing = null;

    protected bool $hasConstantState = false;

    protected string | Closure | null $separator = null;

    /**
     * @var array<Model>
     */
    protected array $relatedRecords = [];

    protected bool | Closure $isDistinctList = false;

    /**
     * @var array<StateCast | Closure>
     */
    protected array $stateCasts = [];

    public function stateCast(StateCast | Closure $cast): static
    {
        $this->stateCasts[] = $cast;

        return $this;
    }

    /**
     * @return array<StateCast>
     */
    public function getStateCasts(): array
    {
        $casts = $this->getDefaultStateCasts();

        foreach ($this->stateCasts as $cast) {
            $casts[] = $this->evaluate($cast);
        }

        return $casts;
    }

    public function hasCustomStateCasts(): bool
    {
        return filled($this->stateCasts);
    }

    /**
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        return [];
    }

    public function afterStateHydrated(?Closure $callback): static
    {
        $this->afterStateHydrated = $callback;

        return $this;
    }

    public function clearAfterStateUpdatedHooks(): static
    {
        $this->afterStateUpdated = [];

        return $this;
    }

    public function afterStateUpdated(?Closure $callback): static
    {
        if (blank($callback)) {
            $this->afterStateUpdated = [];

            return $this;
        }

        $this->afterStateUpdated[$this->afterStateUpdatedHookIndex++] = $callback;

        return $this;
    }

    public function afterStateUpdatedJs(string | Closure | null $js): static
    {
        // Security: This JavaScript is evaluated on the client via `eval()`.
        // Never pass user input — only developer-defined expressions.

        if (blank($js)) {
            $this->afterStateUpdatedJs = [];

            return $this;
        }

        $this->afterStateUpdatedJs[] = $js;

        return $this;
    }

    public function beforeStateDehydrated(?Closure $callback, bool $shouldUpdateValidatedStateAfter = false): static
    {
        $this->beforeStateDehydrated = $callback;
        $this->shouldUpdateValidatedStateAfterBeforeStateDehydratedRuns = $shouldUpdateValidatedStateAfter;

        return $this;
    }

    public function callAfterStateHydrated(): static
    {
        if (($callback = $this->afterStateHydrated) instanceof Closure) {
            $this->evaluate($callback);
        }

        return $this;
    }

    public function callAfterStateUpdated(bool $shouldBubbleToParents = true): static
    {
        $this->callAfterStateUpdatedHooks();

        if ($this->isPartiallyRenderedAfterStateUpdated()) {
            $this->partiallyRender();
        }

        if (filled($components = $this->getComponentsToPartiallyRenderAfterStateUpdated())) {
            foreach ($components as $key) {
                $component = $this->getLivewire()->getSchemaComponent($this->resolveRelativeKey($key), withHidden: true);

                if (! $component) {
                    throw new InvalidArgumentException("Could not find component [{$key}] to partially render.");
                }

                $component->partiallyRender();
            }
        }

        if ($this->isRenderlessAfterStateUpdated()) {
            $this->skipRender();
        }

        if ($shouldBubbleToParents) {
            $this->getContainer()->getParentComponent()?->callAfterStateUpdated();
        }

        return $this;
    }

    protected function callAfterStateUpdatedHooks(): static
    {
        foreach ($this->afterStateUpdated as $callbackIndex => $callback) {
            $runId = $callbackIndex . ':' . md5(json_encode($this->getState()));

            if (store($this)->has('executedAfterStateUpdatedCallbacks', iKey: $runId)) {
                continue;
            }

            $this->callAfterStateUpdatedHook($callback);

            store($this->getLivewire())->set('hasRunAfterStateUpdatedHooks', true);

            store($this)->push('executedAfterStateUpdatedCallbacks', value: $runId, iKey: $runId);
        }

        $this->clearCachedChildSchemas();

        return $this;
    }

    protected function callAfterStateUpdatedHook(Closure $hook): void
    {
        $this->evaluate($hook, [
            'old' => $this->getOldState(),
            'oldRaw' => $this->getOldRawState(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function callBeforeStateDehydrated(array &$state = []): static
    {
        if (! $this->beforeStateDehydrated instanceof Closure) {
            return $this;
        }

        $this->evaluate($this->beforeStateDehydrated);

        if ($this->shouldUpdateValidatedStateAfterBeforeStateDehydratedRuns) {
            Arr::set($state, $this->getStatePath(), $this->getState()); /** @phpstan-ignore parameterByRef.type */
        }

        return $this;
    }

    public function default(mixed $state): static
    {
        $this->defaultState = $state;
        $this->hasDefaultState = true;

        return $this;
    }

    public function dehydrated(bool | Closure $condition = true): static
    {
        $this->isDehydrated = $condition;

        return $this;
    }

    public function dehydratedWhenHidden(bool | Closure $condition = true): static
    {
        $this->isDehydratedWhenHidden = $condition;

        return $this;
    }

    public function saved(bool | Closure $condition = true): static
    {
        $this->isSaved = $condition;

        return $this;
    }

    public function validatedWhenNotDehydrated(bool | Closure $condition = true): static
    {
        $this->isValidatedWhenNotDehydrated = $condition;

        return $this;
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->afterStateHydrated(fn (Component $component) => $component->state($component->evaluate($callback)));

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getStateToDehydrate(mixed $state): array
    {
        if ($state === '') {
            $state = null;
        }

        foreach ($this->getStateCasts() as $stateCast) {
            $state = $stateCast->get($state);
        }

        if (($callback = $this->dehydrateStateUsing) instanceof Closure) {
            return [$this->getStatePath() => $this->evaluate($callback, [
                'state' => $state,
            ])];
        }

        return [$this->getStatePath() => $state];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        if (! ($isDehydrated && $this->isDehydrated())) {
            $statePath = $this->hasStatePath() ? $this->getStatePath() : null;
            $isStatePathDehydrated = filled($statePath) && $this->getRootContainer()->hasDehydratedComponent($statePath);

            // Descendants may own supplementary state outside this component's
            // state path, so they must also receive the exclusion decision. The
            // child schemas of a hidden component are only skipped when its
            // whole state path is removed below.
            foreach ($this->getChildSchemas(withHidden: blank($statePath) || $isStatePathDehydrated || (! $this->isHiddenAndNotDehydratedWhenHidden())) as $childSchema) {
                $childSchema->dehydrateState($state, isDehydrated: false);

                $this->forgetChildSchemaStateWithoutDehydratedComponents($state, $childSchema);
            }

            if (filled($statePath) && (! $isStatePathDehydrated)) {
                // When another component in the same scope shares this
                // `statePath`, removing the entire key would destroy that
                // sibling's data. Instead, only remove the state paths
                // owned by *this* component's descendants.
                if ($isDehydrated && $this->hasComponentWithStatePath($statePath)) {
                    foreach ($this->getDescendantStatePathsToForget($statePath) as $descendantStatePath) {
                        $this->forgetState($state, $descendantStatePath);
                    }

                    // Clean up the parent key when nothing meaningful
                    // remains (e.g. all siblings sharing this path were
                    // also non-dehydrated and removed their descendants).
                    if (blank(Arr::get($state, $statePath))) {
                        $this->forgetState($state, $statePath);
                    }

                    return;
                }

                $this->forgetState($state, $statePath);
            }

            return;
        }

        $childSchemas = $this->getChildSchemas(withHidden: true);

        foreach ($childSchemas as $childSchema) {
            $childSchema->dehydrateState($state, isDehydrated: ! $childSchema->isExcludedFromDehydration());

            $this->forgetChildSchemaStateWithoutDehydratedComponents($state, $childSchema);
        }

        if ($this->hasStatePath()) {
            $statePath = $this->getStatePath();

            // A layout component's state is made of its descendants' state, so it is
            // removed when none of them were dehydrated, instead of saving `[]`, `null`
            // or a value that no field validated, unless the layout transforms its state.
            if (
                (! $this instanceof Field) &&
                filled($childSchemas) &&
                (! $this->dehydrateStateUsing instanceof Closure) &&
                blank($this->getStateCasts()) &&
                (! $this->mutatesDehydratedState()) &&
                (! static::isFilledArray(Arr::get($state, $statePath))) &&
                (! $this->hasComponentWithStatePath($statePath, shouldIncludeComponentsWithSameKey: true))
            ) {
                $this->forgetState($state, $statePath);

                return;
            }

            foreach ($this->getStateToDehydrate(Arr::get($state, $statePath)) as $key => $value) {
                Arr::set($state, $key, $value); /** @phpstan-ignore parameterByRef.type */
            }
        }
    }

    /**
     * Check whether another component in the same schema scope shares the
     * given absolute `statePath`. The scope is determined by walking up
     * through parent containers that don't introduce their own `statePath`
     * (e.g. `Section`, `Tabs`) until a `statePath`-bearing ancestor is
     * found — that ancestor's container defines the boundary.
     */
    protected function hasComponentWithStatePath(string $statePath, bool $shouldIncludeComponentsWithSameKey = false): bool
    {
        $container = $this->getContainer();

        while ($parentComponent = $container->getParentComponent()) {
            $parentContainer = $parentComponent->getContainer();

            if ($parentComponent->hasStatePath()) {
                break;
            }

            if ($parentContainer->getStatePath() !== $container->getStatePath()) {
                break;
            }

            $container = $parentContainer;
        }

        return $this->searchOtherComponentWithStatePath($container, $statePath, $shouldIncludeComponentsWithSameKey);
    }

    protected function searchOtherComponentWithStatePath(Schema $container, string $statePath, bool &$hasPassedThisComponent = false): bool
    {
        foreach ($container->getComponents(withActions: false, withHidden: true) as $component) {
            if ($component === $this) {
                $hasPassedThisComponent = true;

                continue;
            }

            $componentStatePath = $component->getStatePath();

            if (
                $component->hasStatePath() &&
                ($componentStatePath === $statePath) &&
                ($hasPassedThisComponent || ($component->getKey() !== $this->getKey())) &&
                $component->isDehydrated()
            ) {
                return true;
            }

            if (filled($componentStatePath) && (! str_starts_with($statePath, "{$componentStatePath}."))) {
                continue;
            }

            foreach ($container->getChildSchemasForStatePathSearch($component) as $childSchema) {
                if ($this->searchOtherComponentWithStatePath($childSchema, $statePath, $hasPassedThisComponent)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A layout component's child schema with its own state path is removed when none of its components
     * were dehydrated, instead of saving `[]`, `null` or a value that no field validated.
     *
     * @param  array<string, mixed>  $state
     */
    protected function forgetChildSchemaStateWithoutDehydratedComponents(array &$state, Schema $childSchema): void
    {
        // The child schemas of a field, such as repeater items, are part of the field's own state.
        if ($this instanceof Field) {
            return;
        }

        if (blank($childSchema->getStatePath(isAbsolute: false))) {
            return;
        }

        $childSchemaStatePath = $childSchema->getStatePath();

        if (static::isFilledArray(Arr::get($state, $childSchemaStatePath))) {
            return;
        }

        if ($this->getRootContainer()->hasDehydratedComponent($childSchemaStatePath)) {
            return;
        }

        $this->forgetState($state, $childSchemaStatePath);
    }

    protected static function isFilledArray(mixed $value): bool
    {
        return is_array($value) && ($value !== []);
    }

    /**
     * Removes a state path, along with each ancestor inside this component's container that is left
     * without array state, so that excluding a dot-notation field does not leave its parent key behind
     * as an empty array or a value that no field validated. Ancestors that are the state path of a
     * dehydrated component are kept.
     *
     * @param  array<string, mixed>  $state
     */
    protected function forgetState(array &$state, string $statePath): void
    {
        Arr::forget($state, $statePath); /** @phpstan-ignore parameterByRef.type */
        $containerStatePath = $this->getContainer()->getStatePath();
        $ancestorStatePaths = [];

        while (str_contains($statePath, '.')) {
            $statePath = (string) Str::beforeLast($statePath, '.');

            if (filled($containerStatePath) && (! str_starts_with($statePath, "{$containerStatePath}."))) {
                break;
            }

            $ancestorStatePaths[] = $statePath;
        }

        foreach ($ancestorStatePaths as $index => $ancestorStatePath) {
            $ancestorState = Arr::get($state, $ancestorStatePath);

            if (static::isFilledArray($ancestorState)) {
                return;
            }

            // The ancestor is part of the state of a dehydrated component, which owns it.
            foreach (array_slice($ancestorStatePaths, $index) as $ownerStatePath) {
                if ($this->getRootContainer()->hasDehydratedComponent($ownerStatePath)) {
                    return;
                }
            }

            Arr::forget($state, $ancestorStatePath); /** @phpstan-ignore parameterByRef.type */
        }
    }

    /**
     * @return array<string>
     */
    protected function getDescendantStatePathsToForget(string $statePath): array
    {
        $descendantStatePathPrefix = "{$statePath}.";
        $paths = [];

        foreach ($this->getChildSchemas(withHidden: true) as $childSchema) {
            foreach ($childSchema->getFlatComponents(withActions: false, withHidden: true) as $component) {
                if (! $component->hasStatePath()) {
                    continue;
                }

                $childStatePath = $component->getStatePath();

                if (filled($childStatePath) && str_starts_with($childStatePath, $descendantStatePathPrefix)) {
                    $paths[] = $childStatePath;
                }
            }
        }

        return $paths;
    }

    public function dehydrateStateUsing(?Closure $callback): static
    {
        $this->dehydrateStateUsing = $callback;

        return $this;
    }

    /**
     * @param  array<string, mixed> | null  $hydratedDefaultState
     * @param  array<string, true>  $appliedStateCastPaths
     */
    public function hydrateState(?array &$hydratedDefaultState, bool $shouldCallHydrationHooks = true, bool $shouldApplyStateCasts = true, array &$appliedStateCastPaths = []): void
    {
        $this->hydrateDefaultState($hydratedDefaultState);

        if ($hydratedDefaultState === null) {
            $this->loadStateFromRelationships();

            $rawState = $this->getRawState();

            // Hydrate all arrayable state objects as arrays by converting
            // them to collections, then using `toArray()`.
            if (is_array($rawState) || $rawState instanceof Arrayable) {
                $rawState = collect($rawState)->toArray();

                $this->rawState($rawState);
            }
        }

        foreach ($this->getChildSchemas(withHidden: true) as $childSchema) {
            $childSchema->hydrateState($hydratedDefaultState, $shouldCallHydrationHooks, $shouldApplyStateCasts, $appliedStateCastPaths);
        }

        if ($shouldApplyStateCasts && filled($stateCasts = array_filter(
            $this->getStateCasts(),
            static fn (StateCast $stateCast): bool => ! ($stateCast instanceof ReadOnlyStateCast),
        ))) {
            $statePath = $this->getStatePath();

            if (blank($statePath) || ! isset($appliedStateCastPaths[$statePath])) {
                $rawState = $this->getRawState();
                $originalRawState = $rawState;

                foreach ($stateCasts as $stateCast) {
                    $rawState = $stateCast->set($rawState);
                }

                if ($rawState !== $originalRawState) {
                    $this->rawState($rawState);
                }

                if (filled($statePath)) {
                    $appliedStateCastPaths[$statePath] = true;
                }
            }
        }

        if ($shouldCallHydrationHooks) {
            $this->callAfterStateHydrated();
        }
    }

    /**
     * @param  array<string>  $statePaths
     */
    public function hydrateStatePartially(array $statePaths, bool $shouldCallHydrationHooks = true): void
    {
        if ($this->hasStatePath()) {
            $statePathToCheck = $this->getStatePath();

            $isStatePathMatching = in_array($statePathToCheck, $statePaths);

            // Even if the current component's state path is not in the
            // array of state paths to hydrate, a parent path may be.
            // In that case we still need to hydrate the field since
            // it is nested inside the parent state.
            while ((! $isStatePathMatching) && str($statePathToCheck)->contains('.')) {
                $statePathToCheck = (string) str($statePathToCheck)->beforeLast('.');

                $isStatePathMatching = in_array($statePathToCheck, $statePaths);
            }
        }

        if (! ($isStatePathMatching ?? false)) {
            foreach ($this->getChildSchemas(withHidden: true) as $childSchema) {
                $childSchema->hydrateStatePartially($statePaths, $shouldCallHydrationHooks);
            }

            return;
        }

        if ($this->getContainer()->shouldLoadStateFromRelationshipsWhenHydratingPartially()) {
            $this->loadStateFromRelationships();
        }

        $rawState = $this->getRawState();

        // Hydrate all arrayable state objects as arrays by converting
        // them to collections, then using `toArray()`.
        if (is_array($rawState) || $rawState instanceof Arrayable) {
            $rawState = collect($rawState)->toArray();

            $this->rawState($rawState);
        }

        foreach ($this->getChildSchemas(withHidden: true) as $childSchema) {
            $childSchema->hydrateStatePartially($statePaths, $shouldCallHydrationHooks);
        }

        $rawState = $this->getRawState();
        $originalRawState = $rawState;

        foreach ($this->getStateCasts() as $stateCast) {
            $rawState = $stateCast->set($rawState);
        }

        if ($rawState !== $originalRawState) {
            $this->rawState($rawState);
        }

        if ($shouldCallHydrationHooks) {
            $this->callAfterStateHydrated();
        }
    }

    /**
     * @param  array<string, mixed> | null  $hydratedDefaultState
     */
    public function hydrateDefaultState(?array &$hydratedDefaultState): void
    {
        if ($hydratedDefaultState === null) {
            return;
        }

        $statePath = $this->getStatePath();

        if (Arr::has($hydratedDefaultState, $statePath)) {
            return;
        }

        if (! $this->hasDefaultState()) {
            $this->hasStatePath() && $this->rawState(null);

            return;
        }

        $defaultState = $this->getDefaultState();

        $this->rawState($defaultState);

        Arr::set($hydratedDefaultState, $statePath, $defaultState); /** @phpstan-ignore parameterByRef.type */
    }

    public function fillStateWithNull(): void
    {
        if (
            (! Arr::has((array) $this->getLivewire(), $this->getStatePath())) &&
            (! $this instanceof Entry)
        ) {
            $this->state(null);
        }

        foreach ($this->getChildSchemas(withHidden: true) as $childSchema) {
            $childSchema->fillStateWithNull();
        }
    }

    public function mutateDehydratedState(mixed $state): mixed
    {

        if (! $this->mutateDehydratedStateUsing instanceof Closure) {
            return $state;
        }

        return $this->evaluate(
            $this->mutateDehydratedStateUsing,
            ['state' => $state],
        );
    }

    public function mutateStateForValidation(mixed $state): mixed
    {
        if (! $this->mutateStateForValidationUsing instanceof Closure) {
            return $state;
        }

        return $this->evaluate(
            $this->mutateStateForValidationUsing,
            ['state' => $state],
        );
    }

    public function mutatesDehydratedState(): bool
    {
        return $this->mutateDehydratedStateUsing instanceof Closure;
    }

    public function mutatesStateForValidation(): bool
    {
        return $this->mutateStateForValidationUsing instanceof Closure;
    }

    public function mutateDehydratedStateUsing(?Closure $callback): static
    {
        $this->mutateDehydratedStateUsing = $callback;

        return $this;
    }

    public function mutateStateForValidationUsing(?Closure $callback): static
    {
        $this->mutateStateForValidationUsing = $callback;

        return $this;
    }

    public function state(mixed $state): static
    {
        foreach (array_reverse($this->getStateCasts()) as $stateCast) {
            $state = $stateCast->set($state);
        }

        $this->rawState($state);

        return $this;
    }

    public function rawState(mixed $state): static
    {
        $livewire = $this->getLivewire();

        data_set($livewire, $this->getStatePath(), $this->evaluate($state));

        // For components like repeaters and builders, child schemas
        // depend on the component's state. When loading state after
        // it is already present, cached child schemas must be
        // cleared so they can be re-evaluated. `rawState()`
        // is called during this process.
        $this->clearCachedChildSchemas();

        return $this;
    }

    public function statePath(?string $path): static
    {
        $this->statePath = $path;

        return $this;
    }

    public function getDefaultState(): mixed
    {
        return $this->evaluate($this->defaultState);
    }

    public function getOldState(): mixed
    {
        if (! Livewire::isLivewireRequest()) {
            return null;
        }

        $state = $this->getOldRawState();

        if (blank($state)) {
            return null;
        }

        foreach ($this->getStateCasts() as $stateCast) {
            $state = $stateCast->get($state);
        }

        return $state;
    }

    public function getOldRawState(): mixed
    {
        if (! Livewire::isLivewireRequest()) {
            return null;
        }

        $state = $this->getLivewire()->getOldSchemaState($this->getStatePath());

        if (blank($state)) {
            return null;
        }

        return $state;
    }

    public function getStatePath(bool $isAbsolute = true): ?string
    {
        if (! $isAbsolute) {
            // Security: Strip characters that could break out of a quoted HTML attribute or a JS string (e.g. `$entangle()`, `wire:model`), so every downstream sink that embeds the state path raw is safe without per-sink escaping. Client-influenced repeater item keys flow in here, and legitimate state paths never contain these characters.
            return ($this->statePath === null) ? null : preg_replace('/[<>"\'`\x00-\x1F\x7F]/', '', $this->statePath);
        }

        if (isset($this->cachedAbsoluteStatePath)) {
            return $this->cachedAbsoluteStatePath;
        }

        $pathComponents = [];

        if (filled($containerStatePath = $this->getContainer()->getStatePath())) {
            $pathComponents[] = $containerStatePath;
        }

        if ($this->hasStatePath()) {
            $pathComponents[] = $this->getStatePath(isAbsolute: false);
        }

        return $this->cachedAbsoluteStatePath = implode('.', $pathComponents);
    }

    /**
     * @return array<string>
     */
    public function getAfterStateUpdatedJs(): array
    {
        return array_reduce(
            $this->afterStateUpdatedJs,
            function (array $carry, string | Closure $js): array {
                $js = $this->evaluate($js);

                if (blank($js)) {
                    return $carry;
                }

                $carry[] = $js;

                return $carry;
            },
            initial: [],
        );
    }

    public function hasStatePath(): bool
    {
        return filled($this->statePath);
    }

    protected function hasDefaultState(): bool
    {
        return $this->hasDefaultState;
    }

    public function isDehydrated(): bool
    {
        $isDehydrated = $this->evaluate($this->isDehydrated) ?? $this->isSaved();

        if (! $isDehydrated) {
            return false;
        }

        return ! $this->isHiddenAndNotDehydratedWhenHidden();
    }

    /**
     * Whether this component's state is part of the data that its record is saved with: the component is dehydrated,
     * and so is each ancestor component inside the schema that the record belongs to.
     *
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function isDehydratedWithRecordData(): bool
    {
        if (! $this->isDehydrated()) {
            return false;
        }

        $container = $this->getContainer();

        while ($container->getRecord(withParentComponentRecord: false) === null) {
            $parentComponent = $container->getParentComponent();

            if (! $parentComponent) {
                return true;
            }

            if (! $parentComponent->isDehydrated()) {
                return false;
            }

            $container = $parentComponent->getContainer();
        }

        return true;
    }

    public function isDehydratedWhenHidden(): bool
    {
        return (bool) $this->evaluate($this->isDehydratedWhenHidden);
    }

    public function isSaved(): bool
    {
        return (bool) $this->evaluate($this->isSaved);
    }

    public function isValidatedWhenNotDehydrated(): bool
    {
        return (bool) $this->evaluate($this->isValidatedWhenNotDehydrated);
    }

    public function isNeitherDehydratedNorValidated(): bool
    {
        if ($this->isHiddenAndNotDehydratedWhenHidden()) {
            return true;
        }

        if ($this->isDehydrated()) {
            return false;
        }

        return ! $this->isValidatedWhenNotDehydrated();
    }

    public function isHiddenAndNotDehydratedWhenHidden(): bool
    {
        if (! $this->isHidden()) {
            return false;
        }

        return ! $this->isDehydratedWhenHidden();
    }

    public function makeGetUtility(): Get
    {
        return app(Get::class, ['component' => $this]);
    }

    public function makeSetUtility(): Set
    {
        return app(Set::class, ['component' => $this]);
    }

    /**
     * @deprecated Use `makeGetUtility()` instead.
     */
    public function getGetCallback(): Get
    {
        return $this->makeGetUtility();
    }

    /**
     * @deprecated Use `makeSetUtility()` instead.
     */
    public function getSetCallback(): Set
    {
        return $this->makeSetUtility();
    }

    public function resolveRelativeStatePath(string | Component $path = '', bool $isAbsolute = false): string
    {
        if ($path instanceof Component) {
            return $path->getStatePath();
        }

        if (str($path)->startsWith('/')) {
            $isAbsolute = true;
            $path = (string) str($path)->after('/');
        }

        if ($isAbsolute) {
            return $path;
        }

        $containerPath = $this->getContainer()->getStatePath();

        while (str($path)->startsWith('../')) {
            $containerPath = Str::contains($containerPath, '.') ?
                (string) str($containerPath)->beforeLast('.') :
                null;

            $path = (string) str($path)->after('../');
        }

        if (blank($containerPath)) {
            return $path;
        }

        return filled(ltrim($path, './')) ? "{$containerPath}.{$path}" : $containerPath;
    }

    public function resolveRelativeKey(string | Component $key = '', bool $isAbsolute = false): string
    {
        if ($key instanceof Component) {
            return $key->getKey();
        }

        if (str($key)->startsWith('/')) {
            $isAbsolute = true;
            $key = (string) str($key)->after('/');
        }

        if ($isAbsolute) {
            return $key;
        }

        $containerKey = $this->getContainer()->getKey();

        while (str($key)->startsWith('../')) {
            $containerKey = Str::contains($containerKey, '.') ?
                (string) str($containerKey)->beforeLast('.') :
                null;

            $key = (string) str($key)->after('../');
        }

        if (blank($containerKey)) {
            return $key;
        }

        return filled(ltrim($key, './')) ? "{$containerKey}.{$key}" : $containerKey;
    }

    public function flushCachedAbsoluteStatePath(): void
    {
        /** @phpstan-ignore unset.possiblyHookedProperty */
        unset($this->cachedAbsoluteStatePath);
    }

    public function getConstantStateUsing(mixed $callback): static
    {
        $this->getConstantStateUsing = $callback;
        $this->hasConstantState = true;

        return $this;
    }

    public function constantState(mixed $state): static
    {
        $this->getConstantStateUsing($state);

        return $this;
    }

    public function distinctList(bool | Closure $condition = true): static
    {
        $this->isDistinctList = $condition;

        return $this;
    }

    public function isDistinctList(): bool
    {
        return (bool) $this->evaluate($this->isDistinctList);
    }

    public function getState(): mixed
    {
        $state = $this->getRawState();

        foreach ($this->getStateCasts() as $stateCast) {
            $state = $stateCast->get($state);
        }

        return $state;
    }

    public function getRawState(): mixed
    {
        $statePath = $this->getStatePath();

        if (blank($statePath)) {
            return [];
        }

        $state = data_get($this->getLivewire(), $statePath);

        if ((! is_array($state)) && blank($state)) {
            $state = null;
        }

        return $state;
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function isConstantStateFromRawState(): bool
    {
        if ($this->hasConstantState) {
            return false;
        }

        return $this->getContainer()->isConstantStateFromRawState();
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function getConstantState(): mixed
    {
        $this->relatedRecords = [];

        if ($this->hasConstantState) {
            $state = $this->evaluate($this->getConstantStateUsing);
        } else {
            $containerState = $this->getContainer()->getConstantState();

            $state = $containerState instanceof Model ?
                $this->getConstantStateFromRecord($containerState) :
                data_get($containerState, $this->getConstantStatePath());
        }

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
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function getConstantStatePath(): ?string
    {
        $statePath = $this->getStatePath();

        if (blank($statePath)) {
            return null;
        }

        $containerConstantStatePath = $this->getContainer()->getConstantStatePath();

        if (blank($containerConstantStatePath)) {
            return $statePath;
        }

        if (! str($statePath)->startsWith("{$containerConstantStatePath}.")) {
            throw new LogicException("The current component\'s state path [$statePath] does not start with the container\'s constant state path [$containerConstantStatePath].");
        }

        return (string) str($statePath)->after("{$containerConstantStatePath}.");
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function getRecordConstantStatePath(): ?string
    {
        if ($this->getRecord(withContainerRecord: false)) {
            return $this->getStatePath();
        }

        return $this->getContainer()->getConstantStatePath();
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

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    public function getConstantStateFromRecord(Model $record): mixed
    {
        $this->relatedRecords = [];

        $relationship = $this->getStateRelationship($record);

        if ($relationship) {
            $relationshipAttribute = $this->getStateRelationshipAttribute(record: $record);
            $relatedRecords = [];
            $relationshipResults = $this->getStateRelationshipResults($record);

            if ((count($relationshipResults) === 1) && (! $this->hasMultipleStateRelationship($record))) {
                $this->relatedRecords = [reset($relationshipResults)];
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

            $this->relatedRecords = array_values($relatedRecords);

            if (($state->count() < 2) && (! $this->hasMultipleStateRelationship($record))) {
                return $state->first();
            }

            return $state->all();
        }

        $name = $this->getConstantStatePath();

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

    public function getStatePathForRelationship(): ?string
    {
        return $this->getConstantStatePath();
    }

    public function shouldUpdateValidatedStateAfterBeforeStateDehydratedRuns(): bool
    {
        return $this->shouldUpdateValidatedStateAfterBeforeStateDehydratedRuns;
    }
}
