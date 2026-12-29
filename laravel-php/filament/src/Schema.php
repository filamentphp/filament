<?php

namespace Filament;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionTrigger;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Item;
use Filament\Infolists\Components\Entry;
use Filament\Schemas\Columns;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Concerns\CanBeLazyLoaded;
use Filament\Schemas\Concerns\HasSubject;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\DisplayItems;
use Filament\Schemas\FormTargets;
use Filament\Schemas\Slot;
use Filament\Schemas\Tree;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use LogicException;

class Schema
{
    use CanBeLazyLoaded;
    use HasSubject;

    /** @internal */
    public bool $protectsEditorsByDefault = false;

    /** @var list<Component> */
    protected array $components = [];

    /** @var array<string, int> */
    protected array $columns = [];

    protected bool $hasGap = true;

    protected bool $isDense = false;

    protected ?Alignment $alignment = null;

    protected ?bool $isFromState = null;

    protected ?bool $isLabelInline = null;

    protected ?string $name = null;

    /** @var array<string, mixed> */
    protected array $inputs = [];

    /** @var View | Htmlable | Closure(mixed ...): (View | Htmlable | null) | null */
    protected View | Htmlable | Closure | null $loadingPlaceholder = null;

    /** @param View | Htmlable | Closure(mixed ...): (View | Htmlable | null) | null $loadingPlaceholder */
    public function loadingPlaceholder(View | Htmlable | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): View | Htmlable | null
    {
        return $context->evaluate($this->loadingPlaceholder, parameters: ['schema' => $this]);
    }

    public static function make(?string $name = null): static
    {
        $schema = app(static::class);
        $schema->name = $name;

        return $schema;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /** @param array<string, mixed> $rules */
    public function inputs(array $rules): static
    {
        $this->inputs = $rules;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getInputs(): array
    {
        return $this->inputs;
    }

    public function register(): void
    {
        Http\SchemaController::register($this);
    }

    /** @param list<Component | string | Htmlable> | self | Component | string | Htmlable $components */
    public static function start(array | self | Component | string | Htmlable $components): self
    {
        return static::aligned($components, Alignment::Start);
    }

    /** @param list<Component | string | Htmlable> | self | Component | string | Htmlable $components */
    public static function center(array | self | Component | string | Htmlable $components): self
    {
        return static::aligned($components, Alignment::Center);
    }

    /** @param list<Component | string | Htmlable> | self | Component | string | Htmlable $components */
    public static function end(array | self | Component | string | Htmlable $components): self
    {
        return static::aligned($components, Alignment::End);
    }

    /** @param list<Component | string | Htmlable> | self | Component | string | Htmlable $components */
    public static function between(array | self | Component | string | Htmlable $components): self
    {
        return static::aligned($components, Alignment::Between);
    }

    /** @param list<Component | string | Htmlable> | self | Component | string | Htmlable $components */
    protected static function aligned(array | self | Component | string | Htmlable $components, Alignment $alignment): self
    {
        $schema = $components instanceof self ? clone $components : static::make()->components(Slot::toContentComponents($components));
        $schema->alignment = $alignment;

        return $schema;
    }

    /** @param list<Component | string | Htmlable> $components */
    public function components(array $components): static
    {
        $this->components = array_map(
            static fn (Component | string | Htmlable $component): Component => $component instanceof Component ? $component : Text::make($component),
            $components,
        );

        return $this;
    }

    /** @return list<Component> */
    public function getComponents(): array
    {
        return $this->components;
    }

    /** @param array<string, int> | int $columns */
    public function columns(array | int $columns = 2): static
    {
        $this->columns = Columns::merge($this->columns, $columns);

        return $this;
    }

    /** @return array<string, int> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function fromState(?bool $condition = true): static
    {
        $this->isFromState = $condition;

        return $this;
    }

    /** @internal */
    public function supportsLocalItems(): bool
    {
        return static::class === self::class && $this->subjectBinding === null && ! $this->hasLazyLoadingConfiguration();
    }

    public function inlineLabel(?bool $condition = true): static
    {
        $this->isLabelInline = $condition;

        return $this;
    }

    /** @internal */
    public function scopeContext(Context $context, string $address, string $container, ?Item $item = null): Context
    {
        if ($this->subjectBinding !== null) {
            $source = $context->at(clone $context->state, $container);

            if ($item !== null) {
                $source = $source->withItem((string) $item->getKey(), $item->index);
            }

            $bound = $this->subjectBinding->resolve($source, 'schema:' . $address);
            $context = $context->withSubjectScope($bound->getSubjectScope());
        } elseif ($this->isFromState === null && $this->isLabelInline === null) {
            return $context;
        }

        $parent = $context->getEntryScope();
        $inherited = $this->subjectBinding === null ? $parent : null;

        return $context->withEntryScope([
            'fromState' => $this->isFromState ?? $inherited['fromState'] ?? false,
            'path' => $inherited['path'] ?? '',
            'inlineLabel' => $this->isLabelInline ?? $parent['inlineLabel'] ?? false,
        ]);
    }

    public function gap(bool $condition = true): static
    {
        $this->hasGap = $condition;

        return $this;
    }

    public function hasGap(): bool
    {
        return $this->hasGap;
    }

    public function dense(bool $condition = true): static
    {
        $this->isDense = $condition;

        return $this;
    }

    public function isDense(): bool
    {
        return $this->isDense;
    }

    /**
     * @internal
     *
     * @return array{schemaLayout?: array{columns?: array<string, int>, gap?: string, alignment?: string}}
     */
    public function getLayoutProps(): array
    {
        $layout = [];

        if ($this->alignment !== null) {
            $layout['alignment'] = $this->alignment->value;
        }

        if (($columns = $this->getColumns()) !== []) {
            $layout['columns'] = $columns;
        }

        if (! $this->hasGap()) {
            $layout['gap'] = 'none';
        } elseif ($this->isDense()) {
            $layout['gap'] = 'compact';
        }

        return $layout === [] ? [] : ['schemaLayout' => $layout];
    }

    /**
     * @internal
     *
     * @param  list<Component | string | Htmlable> | self  $schema
     * @param  array<string, int> | null  $columns  Normalized column overrides.
     */
    public static function from(array | self $schema, ?array $columns = null, ?bool $hasGap = null, ?bool $isDense = null): self
    {
        $schema = $schema instanceof self ? clone $schema : static::make()->components($schema);
        $schema->columns = $columns ?? $schema->columns;
        $schema->hasGap = $hasGap ?? $schema->hasGap;
        $schema->isDense = $isDense ?? $schema->isDense;

        return $schema;
    }

    /**
     * @internal
     *
     * @param  list<Component | string | Htmlable> | self  $schema
     */
    public static function forConfiguration(array | self $schema): self
    {
        $schema = static::from($schema);
        $schema->components = array_map(static fn (Component $component): Component => $component->copyForConfiguration(), $schema->components);

        return $schema;
    }

    /**
     * @param  list<Component | string | Htmlable> | self  $components
     * @return list<array<string, mixed>>
     */
    public static function render(array | self $components, Context $context): array
    {
        return new Tree($components, $context, $context->state)->render($context, $context->state);
    }

    /**
     * Checks static schemas without evaluating request callbacks.
     *
     * @param  list<Component | string | Htmlable> | self  $components
     */
    public static function validate(array | self $components, bool $isPage = true, ?FormTargets $targets = null): void
    {
        $keys = [];
        $schema = static::from($components);
        $targets ??= new FormTargets(protectsEditorsByDefault: $schema->protectsEditorsByDefault);
        static::validateComponents($schema->getRootComponents(), '', $keys, $targets, allowsUpdates: $isPage);
        $targets->validate();
    }

    /** @return list<Component> */
    private function getRootComponents(): array
    {
        if ($this->hasLazyLoadingConfiguration()) {
            throw new LogicException('A lazy child schema requires a keyed owner in an ordinary page or form.');
        }

        return $this->getComponents();
    }

    /**
     * @param  list<Component>  $components
     * @param  array<string, true>  $keys
     */
    protected static function validateComponents(array $components, string $parentKey, array &$keys, FormTargets $targets, ?string $enclosingForm = null, bool $displayOnly = false, bool $direct = false, bool $allowsUpdates = true, bool $requiresReadOnly = false, bool $allowsFields = true, bool $requiresPollingReadOnly = false): void
    {
        foreach ($components as $component) {
            if (! $allowsFields && $component instanceof Field) {
                throw new LogicException('This slot cannot contain fields bound to the surrounding form.');
            }

            if (! $allowsFields && ($enclosingForm !== null) && $component instanceof Form) {
                throw new LogicException('This slot cannot nest a form inside another form.');
            }

            if ($targets->protectsEditorsByDefault && $component instanceof Form) {
                $component = $component->withDefaultConflictProtection();
            }

            DisplayItems::validateComponent($component, $displayOnly);
            $component->validate();
            $component->getUpload()?->validate();
            $component->validateFixedSchema();

            $receivesUpdates = ! $component instanceof Form && $component->hasRealtimeConfiguration();
            $allowed = $allowsUpdates && $component->allowsAutomaticRefresh();
            $readOnly = $requiresReadOnly || $receivesUpdates;

            if (($readOnly && ! $allowed) || ($receivesUpdates && ! filled($component->getKey()))) {
                throw new LogicException('Real-time updates require a keyed, read-only page component.');
            }

            $polls = $component->hasPollingConfiguration();
            $lazy = $component->hasLazyLoadingConfiguration();
            $pollingReadOnly = $requiresPollingReadOnly || $polls || $lazy;

            if ($direct && $component instanceof Entry && $component->hasLazyLoadedStateConfiguration()) {
                throw new LogicException('Lazy loading requires an ordinary form.');
            }

            if (($pollingReadOnly && ! $component->allowsAutomaticRefresh()) || (($polls || $lazy) && (! filled($component->getKey()) || $direct))) {
                throw new LogicException('Polling and lazy loading require a keyed, read-only component in an ordinary page or form.');
            }

            $component->getPollingMilliseconds();

            foreach ($component->getSurfaces() as $surface) {
                $surface->validate($component, $targets->protectsEditorsByDefault);
            }

            $key = static::absoluteKey($parentKey, $component->getKey());
            static::checkKey($component->getKey() !== null && $component->getKey() !== '' ? $key : '', $keys);

            if ($direct) {
                Form::validateDirectComponent($component, $key);
            }

            $form = $enclosingForm;

            if ($parentKey === $targets->footerKey && $component instanceof ActionTrigger) {
                $form = $component->getParentForm($targets->primary);
            }

            if ($component instanceof Action) {
                $targets->collect($component, $form);
            } elseif ($form === null && $component->hasDynamicSchema()) {
                $targets->deferChildren($key);
            }

            if ($component instanceof Form) {
                // The header and footer belong to the form's own state and submission scope.
                $targets->register($key, $component);
                static::validateComponents($component->getSchemaWithActions()->getRootComponents(), $key, $keys, $targets, $key, $displayOnly, $component->shouldSubmitDirectly(), allowsUpdates: false);

                continue;
            }

            $childFields = $allowsFields && (! $component instanceof Slot || $component->allowsFields);
            static::validateComponents($component->getSlots(), $key, $keys, $targets, $form, $displayOnly, $direct, $allowed, $readOnly, $childFields, $pollingReadOnly);

            if ($component instanceof Table) {
                $rowKeys = [];
                static::validateComponents($component->getRecordActions(), $key . '.recordActions-*', $rowKeys, $targets, $form, $displayOnly, $direct, allowsUpdates: false);
            }

            if ($component instanceof HasDisplayItems) {
                // Each item gets its own key namespace, even when its owner has no key.
                $itemKeys = [];
                static::validateComponents($component->getSchema()->getRootComponents(), '', $itemKeys, $targets, displayOnly: true, direct: $direct, allowsUpdates: false, requiresPollingReadOnly: $pollingReadOnly);
            } elseif ($component instanceof Field && ($schema = $component->getItemSchema()) !== null) {
                static::validateComponents($schema->getComponents(), $key . '.*', $keys, $targets, $form, allowsUpdates: false);
            } else {
                $schema = $component->getSchema();

                if ($schema->hasLazyLoadingConfiguration() && (! filled($component->getKey()) || $direct || $displayOnly)) {
                    throw new LogicException('A lazy child schema requires a keyed owner in an ordinary page or form.');
                }

                static::validateComponents($schema->getComponents(), $key, $keys, $targets, $form, $displayOnly, $direct, $allowed, $readOnly, $childFields, $pollingReadOnly);
            }
        }
    }

    protected static function absoluteKey(string $parent, ?string $key): string
    {
        return implode('.', array_filter([$parent, $key], static fn (?string $part): bool => $part !== null && $part !== ''));
    }

    /** @param array<string, true> $keys */
    protected static function checkKey(string $key, array &$keys): void
    {
        if ($key === '') {
            return;
        }

        if (isset($keys[$key])) {
            throw new LogicException("More than one component has the key [{$key}]. Give one of them another key.");
        }

        $keys[$key] = true;
    }
}
