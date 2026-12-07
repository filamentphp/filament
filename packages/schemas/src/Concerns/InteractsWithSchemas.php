<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Concerns\HasFileAttachments;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Contracts\TranslatableContentDriver;
use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Exceptions\PropertyNotFoundException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use LogicException;
use ReflectionAttribute;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;

use function Livewire\store;

trait InteractsWithSchemas
{
    use ResolvesDynamicLivewireProperties;
    use WithFileUploads;

    /**
     * @var array <string, TemporaryUploadedFile | array<TemporaryUploadedFile> | null>
     */
    public array $componentFileAttachments = [];

    #[Locked]
    public bool $areSchemaStateUpdateHooksDisabledForTesting = false;

    /**
     * @var array<string, mixed>
     */
    protected array $oldSchemaState = [];

    protected bool $hasStateChangedSinceMountedActionsCheck = false;

    /**
     * @var array<string>
     */
    #[Locked]
    public array $discoveredSchemaNames = [];

    /**
     * @var array<string, bool>
     */
    #[Locked]
    public array $loadedLazySchemas = [];

    /**
     * @var array<string, Schema>
     */
    protected array $renderedLazySchemas = [];

    /**
     * @var array<string, ?Schema>
     */
    protected array $cachedSchemas = [];

    protected bool $isCachingSchemas = false;

    protected ?Schema $currentlyValidatingSchema = null;

    #[Unexposed]
    public function renderingInteractsWithSchemas(): void
    {
        $this->renderedLazySchemas = [];
    }

    #[Unexposed]
    public function isCachingSchemas(): bool
    {
        return $this->isCachingSchemas;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function callSchemaComponentMethod(string $componentKey, string $method, array $arguments = []): mixed
    {
        // Security: This method is callable from the frontend and dispatches
        // to `#[Exposed]` methods on schema components.
        // Only methods marked with that attribute are allowed.

        $this->unmountUnavailableActionsBeforeSchemaAccess($componentKey);

        $component = $this->getSchemaComponent($componentKey);

        if (! $component) {
            return null;
        }

        if (! method_exists($component, $method)) {
            return null;
        }

        $methodReflection = new ReflectionMethod($component, $method);

        if (! $methodReflection->getAttributes(Exposed::class, ReflectionAttribute::IS_INSTANCEOF)) {
            return null;
        }

        if ($methodReflection->getAttributes(Renderless::class)) {
            app(PartialsComponentHook::class)->skipPartialRender($this);
        } else {
            $schema = $component->getContainer();
            $schemaToPartiallyRender = null;

            while ($schema !== null) {
                if ($schema->shouldPartiallyRender()) {
                    $schemaToPartiallyRender = $schema;
                }

                $schema = $schema->getParentComponent()?->getContainer();
            }

            if ($schemaToPartiallyRender) {
                app(PartialsComponentHook::class)->renderPartial($this, function () use ($schemaToPartiallyRender): array {
                    for ($schema = $schemaToPartiallyRender; $schema !== null; $schema = $schema->getParentComponent()?->getContainer()) {
                        if ($schema->isHidden()) {
                            return [];
                        }
                    }

                    return [
                        "schema.{$schemaToPartiallyRender->getKey()}" => $schemaToPartiallyRender->toHtml(...),
                    ];
                });
            }
        }

        return $component->{$method}(...$arguments);
    }

    /**
     * Checks the mounted actions again before one of their modal schemas is used.
     */
    protected function unmountUnavailableActionsBeforeSchemaAccess(string $key): void
    {
        if (str_starts_with($key, 'mountedActionSchema') && method_exists($this, 'unmountUnavailableActions')) {
            $this->unmountUnavailableActions();
        }
    }

    #[Exposed]
    public function partiallyRenderSchemaComponent(string $componentKey): void
    {
        $this->unmountUnavailableActionsBeforeSchemaAccess($componentKey);

        $this->getSchemaComponent($componentKey)?->partiallyRender();
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    #[Exposed]
    public function loadLazySchema(string $schemaKey): void
    {
        if ($this->loadedLazySchemas[$schemaKey] ?? false) {
            app(PartialsComponentHook::class)->skipPartialRender($this);

            return;
        }

        $this->unmountUnavailableActionsBeforeSchemaAccess($schemaKey);

        $rootSchema = $this->getCachedSchema((string) str($schemaKey)->before('.'));

        if (! $rootSchema) {
            app(PartialsComponentHook::class)->skipPartialRender($this);

            return;
        }

        $findSchema = function (Schema $schema) use (&$findSchema, $schemaKey): ?Schema {
            if ($schema->isHidden()) {
                return null;
            }

            if (($schema->getKey() === $schemaKey) && $schema->isLazyLoaded()) {
                return $schema;
            }

            foreach ($schema->getComponents(withActions: false) as $component) {
                $componentInheritanceKey = $component->getInheritanceKey();

                if (
                    filled($componentInheritanceKey) &&
                    ($componentInheritanceKey !== $schemaKey) &&
                    (! str_starts_with($schemaKey, "{$componentInheritanceKey}."))
                ) {
                    continue;
                }

                $component->prepareChildSchemasForLookup();

                foreach ($component->getChildSchemas() as $childSchema) {
                    $childSchemaKey = $childSchema->getKey();

                    if (
                        filled($childSchemaKey) &&
                        ($childSchemaKey !== $schemaKey) &&
                        (! str_starts_with($schemaKey, "{$childSchemaKey}."))
                    ) {
                        continue;
                    }

                    if ($foundSchema = $findSchema($childSchema)) {
                        return $foundSchema;
                    }
                }
            }

            return null;
        };

        $schema = $findSchema($rootSchema);

        if (! $schema) {
            app(PartialsComponentHook::class)->skipPartialRender($this);

            return;
        }

        $this->loadedLazySchemas[$schemaKey] = true;

        app(PartialsComponentHook::class)->renderPartial($this, function () use ($schema, $schemaKey): array {
            for ($ancestorSchema = $schema; $ancestorSchema !== null; $ancestorSchema = $ancestorSchema->getParentComponent()?->getContainer()) {
                if ($ancestorSchema->isHidden()) {
                    return [];
                }
            }

            return [
                "schema.{$schemaKey}" => function () use ($schema, $schemaKey): string {
                    $html = $schema->toHtml();

                    if (filled($html)) {
                        return $html;
                    }

                    return '<div wire:partial="' . e("schema.{$schemaKey}") . '" hidden></div>';
                },
            ];
        });
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    #[Unexposed]
    public function isLazySchemaLoaded(Schema $schema): bool
    {
        $schemaKey = $schema->getKey();

        if (blank($schemaKey) || ($schemaKey === $schema->getParentComponent()?->getContainer()->getKey())) {
            throw new LogicException('A lazy-loaded schema must have a unique key. Set a key on its parent component or on the schema itself.');
        }

        if (isset($this->renderedLazySchemas[$schemaKey])) {
            throw new LogicException("Multiple lazy-loaded schemas are using the key [{$schemaKey}]. Set a unique key on each lazy-loaded schema.");
        }

        $this->renderedLazySchemas[$schemaKey] = $schema;

        if ($this->loadedLazySchemas[$schemaKey] ?? false) {
            return true;
        }

        $errorKeys = array_keys($this->getErrorBag()->getMessages());

        if ($errorKeys === []) {
            return false;
        }

        foreach ($schema->getFlatComponents(withActions: false, withHidden: true) as $component) {
            $componentStatePath = $component->getStatePath();

            if (blank($componentStatePath)) {
                continue;
            }

            foreach ($errorKeys as $errorKey) {
                if (($errorKey !== $componentStatePath) && (! str_starts_with($errorKey, "{$componentStatePath}."))) {
                    continue;
                }

                $this->loadedLazySchemas[$schemaKey] = true;

                return true;
            }
        }

        return false;
    }

    /**
     * @return class-string<TranslatableContentDriver> | null
     */
    #[Unexposed]
    public function getFilamentTranslatableContentDriver(): ?string
    {
        return null;
    }

    #[Unexposed]
    public function makeFilamentTranslatableContentDriver(): ?TranslatableContentDriver
    {
        $driver = $this->getFilamentTranslatableContentDriver();

        if (! $driver) {
            return null;
        }

        return app($driver, ['activeLocale' => $this->getActiveSchemaLocale() ?? app()->getLocale()]);
    }

    #[Unexposed]
    public function getActiveSchemaLocale(): ?string
    {
        return null;
    }

    #[Unexposed]
    public function getOldSchemaState(string $statePath): mixed
    {
        return data_get($this->oldSchemaState, $statePath);
    }

    #[Unexposed]
    public function updatingInteractsWithSchemas(string $statePath): void
    {
        $this->hasStateChangedSinceMountedActionsCheck = true;

        $statePath = (string) str($statePath)->before('.');

        // Livewire leaves typed properties uninitialized when hydrating a null value.
        if (property_exists($this, $statePath) && (! (new ReflectionProperty($this, $statePath))->isInitialized($this))) {
            return;
        }

        try {
            $this->oldSchemaState[$statePath] ??= $this->getPropertyValue($statePath);
        } catch (PropertyNotFoundException) {
            // Pagination hooks may pass a page value rather than a state path.
        }
    }

    #[Unexposed]
    public function updatedInteractsWithSchemas(string $statePath): void
    {
        if (app()->runningUnitTests() && $this->areSchemaStateUpdateHooksDisabledForTesting) {
            return;
        }

        // Updates to an action modal's fields run that modal's hooks, so check its action first. Livewire applies all
        // of a request's property updates before it runs their `updated` hooks, so one check covers all of them. The
        // `updated` hooks of other properties and fields' `afterStateUpdated()` hooks can change state too, so the next
        // modal field checks again after them.
        if (
            $this->hasStateChangedSinceMountedActionsCheck &&
            str_starts_with($statePath, 'mountedActions.') &&
            method_exists($this, 'unmountUnavailableActions')
        ) {
            $this->hasStateChangedSinceMountedActionsCheck = false;

            $this->unmountUnavailableActions();
        }

        foreach ($this->getCachedSchemas() as $schema) {
            $schema->callAfterStateUpdated($statePath);
        }

        // Livewire runs the component's own `updated{Property}()` hooks after this one, and its `updated()` hook
        // before the next update's.
        if (
            (! str_starts_with($statePath, 'mountedActions.')) ||
            store($this)->get('hasRunAfterStateUpdatedHooks') ||
            method_exists($this, 'updated') ||
            method_exists($this, 'updatedMountedActions') ||
            method_exists($this, 'updated' . str($statePath)->replace('.', '_')->studly())
        ) {
            store($this)->set('hasRunAfterStateUpdatedHooks', false);

            $this->hasStateChangedSinceMountedActionsCheck = true;
        }
    }

    #[Exposed]
    public function disableSchemaStateUpdateHooksForTesting(): void
    {
        if (! app()->runningUnitTests()) {
            return;
        }

        $this->areSchemaStateUpdateHooksDisabledForTesting = true;

        $this->skipRender();
    }

    #[Exposed]
    public function enableSchemaStateUpdateHooksForTesting(): void
    {
        if (! app()->runningUnitTests()) {
            return;
        }

        $this->areSchemaStateUpdateHooksDisabledForTesting = false;

        $this->skipRender();
    }

    /**
     * @param  array<Component>  $skipComponentsChildSchemasWhileSearching
     */
    #[Unexposed]
    public function getSchemaComponent(string $key, bool $withHidden = false, array $skipComponentsChildSchemasWhileSearching = []): Component | Action | ActionGroup | null
    {
        if (! str($key)->contains('.')) {
            return null;
        }

        $schemaName = (string) str($key)->before('.');

        $schema = $this->getCachedSchema($schemaName);

        return $schema?->getComponent($key, withHidden: $withHidden, isAbsoluteKey: true, skipComponentsChildSchemasWhileSearching: $skipComponentsChildSchemasWhileSearching);
    }

    protected function cacheSchema(string $name, Schema | Closure | null $schema = null): ?Schema
    {
        $this->isCachingSchemas = true;

        $schema = value($schema);

        try {
            if ($schema) {
                return $this->cachedSchemas[$name] = $schema->key($name);
            }

            // If null was explicitly passed as the schema,
            // unset the cached schema.
            if (func_num_args() === 2) {
                unset($this->cachedSchemas[$name]);

                return null;
            }

            if (method_exists($this, $name)) {
                $methodName = $name;
            } elseif (method_exists($this, "{$name}Schema")) {
                $methodName = "{$name}Schema";
            } else {
                unset($this->cachedSchemas[$name]);

                return null;
            }

            $methodReflection = new ReflectionMethod($this, $methodName);
            $parameterReflection = $methodReflection->getParameters()[0] ?? null;

            if (! $parameterReflection) {
                $returnTypeReflection = $methodReflection->getReturnType();

                if (! $returnTypeReflection) {
                    unset($this->cachedSchemas[$name]);

                    return null;
                }

                if (! $returnTypeReflection instanceof ReflectionNamedType) {
                    unset($this->cachedSchemas[$name]);

                    return null;
                }

                $type = $returnTypeReflection->getName();

                if (! is_a($type, Schema::class, allow_string: true)) {
                    unset($this->cachedSchemas[$name]);

                    return null;
                }

                if (! in_array($name, $this->discoveredSchemaNames)) {
                    $this->discoveredSchemaNames[] = $name;
                }

                $schema = $this->{$methodName}();

                if (method_exists($this, 'default' . ucfirst($name))) {
                    $schema = $this->{'default' . ucfirst($name)}($schema);
                }

                return $this->cachedSchemas[$name] = $schema->key($name);
            }

            $typeReflection = $parameterReflection->getType();

            if (! $typeReflection) {
                unset($this->cachedSchemas[$name]);

                return null;
            }

            if (! $typeReflection instanceof ReflectionNamedType) {
                unset($this->cachedSchemas[$name]);

                return null;
            }

            $type = $typeReflection->getName();

            if (! class_exists($type)) {
                unset($this->cachedSchemas[$name]);

                return null;
            }

            if (! is_a($type, Schema::class, allow_string: true)) {
                unset($this->cachedSchemas[$name]);

                return null;
            }

            if (! in_array($name, $this->discoveredSchemaNames)) {
                $this->discoveredSchemaNames[] = $name;
            }

            $schema = $this->makeSchema();

            if (method_exists($this, 'default' . ucfirst($name))) {
                $schema = $this->{'default' . ucfirst($name)}($schema);
            }

            return $this->cachedSchemas[$name] = $this->{$methodName}($schema)->key($name);
        } finally {
            $this->isCachingSchemas = false;
        }
    }

    protected function makeSchema(): Schema
    {
        return Schema::make($this);
    }

    protected function hasCachedSchema(string $name): bool
    {
        return array_key_exists($name, $this->getCachedSchemas());
    }

    protected function getCachedSchema(string $name): ?Schema
    {
        return $this->getCachedSchemas()[$name] ?? null;
    }

    #[Unexposed]
    public function getSchema(string $name): ?Schema
    {
        if ($this->hasCachedSchema($name)) {
            return $this->getCachedSchemas()[$name];
        }

        return $this->cacheSchema($name);
    }

    /**
     * @return array<string, ?Schema>
     */
    #[Unexposed]
    public function getCachedSchemas(): array
    {
        if (! $this->isCachingSchemas) {
            foreach ($this->discoveredSchemaNames as $schemaName) {
                if (array_key_exists($schemaName, $this->cachedSchemas)) {
                    continue;
                }

                $this->cacheSchema($schemaName);
            }
        }

        return $this->cachedSchemas;
    }

    /**
     * @param  array<string, array<mixed>> | null  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return array<string, mixed>
     */
    #[Unexposed]
    public function validate($rules = null, $messages = [], $attributes = []): array
    {
        try {
            return parent::validate($rules, $messages, $attributes);
        } catch (ValidationException $exception) {
            $this->onValidationError($exception);

            $this->dispatch('form-validation-error', livewireId: $this->getId());

            throw $exception;
        }
    }

    /**
     * @param  string  $field
     * @param  array<string, array<mixed>>  $rules
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, string>  $dataOverrides
     * @return array<string, mixed>
     */
    #[Unexposed]
    public function validateOnly($field, $rules = null, $messages = [], $attributes = [], $dataOverrides = [])
    {
        try {
            return parent::validateOnly($field, $rules, $messages, $attributes, $dataOverrides);
        } catch (ValidationException $exception) {
            $this->onValidationError($exception);

            $this->dispatch('form-validation-error', livewireId: $this->getId());

            throw $exception;
        }
    }

    protected function onValidationError(ValidationException $exception): void {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function prepareForValidation($attributes): array
    {
        if ($this->currentlyValidatingSchema) {
            $attributes = $this->currentlyValidatingSchema->mutateStateForValidation($attributes);
        } else {
            foreach ($this->getCachedSchemas() as $schema) {
                $attributes = $schema->mutateStateForValidation($attributes);
            }
        }

        return $attributes;
    }

    /**
     * @return array<string, array<mixed>>
     */
    #[Unexposed]
    public function getRules(): array
    {
        $rules = parent::getRules();

        foreach ($this->getCachedSchemas() as $schema) {
            $rules = [
                ...$rules,
                ...$schema->getValidationRules(),
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function getValidationAttributes(): array
    {
        $attributes = parent::getValidationAttributes();

        foreach ($this->getCachedSchemas() as $schema) {
            $attributes = [
                ...$attributes,
                ...$schema->getValidationAttributes(),
            ];
        }

        return $attributes;
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     *
     * @param  array<mixed>  $state
     */
    #[Exposed]
    public function fillFormDataForTesting(array $state = [], ?string $schemaStatePath = null): void
    {
        if (! app()->runningUnitTests()) {
            return;
        }

        $filledStatePaths = [];

        foreach (Arr::dot($state) as $statePath => $value) {
            if (array_key_exists($statePath, $filledStatePaths)) {
                continue;
            }

            // Apply an array-valued field's supplied updates together so normalization
            // does not process intermediate incomplete state.
            if (filled($fieldStatePath = $this->getFieldStatePathHoldingNestedStatePathForTesting($statePath))) {
                $value = data_get($this, $fieldStatePath);
                $value = is_array($value) ? $value : [];

                foreach (Arr::dot(Arr::wrap(data_get($state, $fieldStatePath))) as $nestedStatePath => $nestedValue) {
                    if ($this->getFieldStatePathHoldingNestedStatePathForTesting("{$fieldStatePath}.{$nestedStatePath}") !== $fieldStatePath) {
                        continue;
                    }

                    data_set($value, $nestedStatePath, $nestedValue);

                    $filledStatePaths["{$fieldStatePath}.{$nestedStatePath}"] = true;
                }

                $statePath = $fieldStatePath;
            }

            $this->updatingInteractsWithSchemas($statePath);

            data_set($this, $statePath, $value);

            $this->updatedInteractsWithSchemas($statePath);
        }

        foreach (Arr::undot($state) as $statePath => $value) {
            if (! is_array($value)) {
                continue;
            }

            $this->unsetMissingNumericArrayKeys($this->{$statePath}, $value, $statePath, $schemaStatePath);
        }

        $this->skipRender();
    }

    /**
     * @internal Do not use this method outside the internals of Filament. It is subject to breaking changes in minor and patch releases.
     */
    protected function getFieldStatePathHoldingNestedStatePathForTesting(string $statePath): ?string
    {
        $statePathSegments = explode('.', $statePath);

        while (count($statePathSegments)) {
            $ancestorStatePath = implode('.', $statePathSegments);

            foreach ($this->getCachedSchemas() as $schema) {
                $component = $schema->getComponentByStatePath($ancestorStatePath, withHidden: true, withAbsoluteStatePath: true);

                if (! ($component instanceof Field)) {
                    continue;
                }

                if (($ancestorStatePath === $statePath) || filled($component->getDefaultChildComponents())) {
                    return null;
                }

                return $ancestorStatePath;
            }

            array_pop($statePathSegments);
        }

        return null;
    }

    /**
     * @param  array<mixed>  $target
     * @param  array<mixed>  $state
     */
    protected function unsetMissingNumericArrayKeys(array &$target, array $state, string $currentStatePath, ?string $schemaStatePath = null): void
    {
        foreach ($target as $key => $value) {
            $keyStatePath = "{$currentStatePath}.{$key}";

            if (
                (is_numeric($key) || array_is_list($state)) &&
                (! array_key_exists($key, $state)) &&
                str($keyStatePath)->startsWith($schemaStatePath)
            ) {
                unset($target[$key]);

                continue;
            }

            if (is_array($value) && is_array($state[$key] ?? null)) {
                $this->unsetMissingNumericArrayKeys($target[$key], $state[$key], $keyStatePath, $schemaStatePath);
            }
        }
    }

    #[Unexposed]
    public function currentlyValidatingSchema(?Schema $schema): void
    {
        $this->currentlyValidatingSchema = $schema;
    }

    #[Unexposed]
    public function getDefaultTestingSchemaName(): ?string
    {
        return array_key_first($this->getCachedSchemas());
    }

    #[Unexposed]
    public function shouldRestrictFileUploadsToSchemaComponents(): bool
    {
        // Security: Livewire's `_startUpload`/`_finishUpload` RPC methods accept
        // uploads to any property name by default. Restricting them to properties
        // that map to a real upload field in this component's schemas prevents
        // uploads to arbitrary property paths (CWE-434 / CWE-639). Override this
        // to return `false` to opt out for a specific component.
        return true;
    }

    #[Unexposed]
    public function handleFileUploadValidationError(string $name): void
    {
        $statePath = str_starts_with($name, 'componentFileAttachments.')
            ? substr($name, strlen('componentFileAttachments.'))
            : $name;

        $component = $this->getSchemaComponentForFileUpload($statePath)
            ?? $this->getSchemaComponentForFileUpload((string) str($statePath)->beforeLast('.'));

        if (! $component instanceof Field) {
            return;
        }

        $validationAttribute = $component->getValidationAttribute();
        $errorBag = $this->getErrorBag();

        foreach ($errorBag->messages() as $attribute => $attributeMessages) {
            if (($attribute !== $name) && ! str_starts_with($attribute, "{$name}.")) {
                continue;
            }

            $errorBag->forget($attribute);

            foreach ($attributeMessages as $message) {
                $errorBag->add($attribute, strtr($message, [
                    Str::upper($attribute) => Str::upper($validationAttribute),
                    Str::ucfirst($attribute) => Str::ucfirst($validationAttribute),
                    $attribute => $validationAttribute,
                ]));
            }
        }
    }

    #[Unexposed]
    public function isFileUploadForSchemaComponent(string $name): bool
    {
        if (str_starts_with($name, 'componentFileAttachments.')) {
            $name = substr($name, strlen('componentFileAttachments.'));
        }

        if ($this->getSchemaComponentForFileUpload($name) !== null) {
            return true;
        }

        $lastDotPosition = strrpos($name, '.');

        if ($lastDotPosition === false) {
            return false;
        }

        return $this->getSchemaComponentForFileUpload(substr($name, 0, $lastDotPosition)) !== null;
    }

    protected function getSchemaComponentForFileUpload(string $statePath): ?Component
    {
        foreach ($this->getCachedSchemas() as $schema) {
            if (! $schema instanceof Schema) {
                continue;
            }

            foreach ($schema->getFlatComponents() as $component) {
                if (! $component instanceof Field) {
                    continue;
                }

                if ($component->getStatePath() !== $statePath) {
                    continue;
                }

                if ($component->isDisabled()) {
                    continue;
                }

                if ($component instanceof BaseFileUpload) {
                    return $component;
                }

                if (
                    in_array(HasFileAttachments::class, class_uses_recursive($component), strict: true) &&
                    method_exists($component, 'hasFileAttachments') &&
                    $component->hasFileAttachments()
                ) {
                    return $component;
                }
            }
        }

        return null;
    }
}
