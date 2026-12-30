<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Actions\ActionTrigger;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Submission;
use Filament\Persistence\ModelPersistence;
use Filament\Resources;
use Filament\Schema;
use Filament\Schemas\Columns;
use Filament\Schemas\Concerns\CanBeLazyLoaded;
use Filament\Schemas\Concerns\HasSubject;
use Filament\Schemas\Contracts\HasDefaultActions;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use Filament\Schemas\Surface;
use Filament\Subject;
use Filament\Tables\Table;
use Filament\Upload;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * @phpstan-import-type Declarations from Columns
 * @phpstan-import-type Responsive from Columns
 */
abstract class Component
{
    use CanBeLazyLoaded;
    use HasSubject;

    protected const bool CAN_CONTAIN_CHILDREN = true;

    /** @var View | Htmlable | Closure(mixed ...): (View | Htmlable | null) | null */
    protected View | Htmlable | Closure | null $lazyLoadingPlaceholder = null;

    /** @param View | Htmlable | Closure(mixed ...): (View | Htmlable | null) | null $placeholder */
    public function lazyLoadingPlaceholder(View | Htmlable | Closure | null $placeholder): static
    {
        $this->lazyLoadingPlaceholder = $placeholder;

        return $this;
    }

    public function getLazyLoadingPlaceholder(Context $context): View | Htmlable | null
    {
        return $context->evaluate($this->lazyLoadingPlaceholder, $this);
    }

    /** @var array{name: string, mapping: ModelPersistence | null} | null */
    protected ?array $relationship = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $relationshipCondition = true;

    protected string | Closure | null $relatedModel = null;

    /**
     * `$persistence` customizes how the related records load and save, as a `ModelPersistence` or a callback that
     * receives a new one to configure, returning it or nothing.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     * @param  ModelPersistence | Closure(ModelPersistence): (ModelPersistence | null) | null  $persistence
     */
    public function relationship(string $name, bool | Expression | Closure $condition = true, ModelPersistence | Closure | null $persistence = null, string | Closure | null $relatedModel = null): static
    {
        if ($this instanceof Field && $relatedModel !== null) {
            throw new LogicException('Only singular relationship layouts support a related model.');
        }

        if (is_string($relatedModel) && ! is_subclass_of($relatedModel, Model::class)) {
            throw new LogicException('The related model must be an Eloquent model class.');
        }

        if ($this instanceof Field && $condition !== true) {
            throw new LogicException('Only singular relationship layouts support a relationship condition.');
        }

        if ($persistence instanceof Closure) {
            // Each callback configures its own object, which also identifies this relationship.
            $configured = ModelPersistence::make();
            $persistence = $persistence($configured) ?? $configured;
        }

        $this->relationship = ['name' => $name, 'mapping' => $persistence];
        $this->relationshipCondition = $condition;
        $this->relatedModel = $relatedModel;

        return $this;
    }

    public function getRelatedModel(Context $context): ?string
    {
        $model = $this->evaluate($this->relatedModel, $context, ['state' => $context->get($this->getStatePath())]);

        if ($model !== null && (! is_string($model) || ! is_subclass_of($model, Model::class))) {
            throw new LogicException('The related model must be an Eloquent model class or null.');
        }

        return $model;
    }

    /**
     * @param  class-string | Model | null  $parentModel
     * @return ($parentModel is null ? array{name: string, mapping: ModelPersistence | null} | null : array{name: string, mapping: ModelPersistence} | null)
     */
    public function getRelationship(string | Model | null $parentModel = null): ?array
    {
        $relationship = $this->relationship;

        if ($relationship !== null && $parentModel !== null) {
            $relationship['mapping'] = ModelPersistence::related($parentModel, $relationship['name'], $relationship['mapping'], $this, $this->relatedModel !== null);
        }

        return $relationship;
    }

    public function getRelationshipCondition(Context $context): bool
    {
        return $this->evaluateBoolean($this->relationshipCondition, $context, parameters: ['state' => $context->get($this->getStatePath())]);
    }

    protected ?string $key = null;

    protected string | Closure | null $subjectKey = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isRealtime = false;

    protected ?string $realtimeList = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $pollingInterval = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $id = null;

    /** @var Declarations */
    protected array $columnSpan = [];

    /** @var Declarations */
    protected array $columnStart = [];

    /** @var Declarations */
    protected array $columnOrder = [];

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isGridContainer = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): (bool | null) | null */
    protected bool | Expression | Closure | null $canGrow = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isHidden = false;

    /** @var list<Component | string | Htmlable> | Schema | Closure(mixed ...): (list<Component | string | Htmlable> | Schema) */
    protected array | Schema | Closure $schema = [];

    /** @var Declarations | null */
    protected ?array $columns = null;

    protected bool | Closure | null $hasGap = null;

    protected bool | Closure | null $isDense = null;

    /** @var array<string, Slot> */
    protected array $slots = [];

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraAttributes = [];

    protected ?string $statePath = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDisabled = false;

    /** @var list<Closure(mixed ...): void> */
    protected array $afterStateUpdated = [];

    /** @var array<string, Method> */
    protected array $methods = [];

    protected ?Upload $upload = null;

    /** @var array<string, Surface> */
    protected array $surfaces = [];

    public function __clone(): void
    {
        foreach ($this->slots as $name => $slot) {
            $this->slots[$name] = clone $slot;
            $this->slots[$name]->owner = $this;
        }
    }

    /** @internal */
    public function copyForConfiguration(): static
    {
        $copy = clone $this;

        if (($this->schema !== []) && (! $this->schema instanceof Closure)) {
            $copy->schema = Schema::forConfiguration($this->schema);
        }

        if ($this->upload !== null) {
            $copy->upload = clone $this->upload;
        }

        foreach ($copy->slots as $name => $slot) {
            $copy->slots[$name] = $slot->copyForConfiguration();
        }

        foreach ($this->surfaces as $name => $surface) {
            $copy->surfaces[$name] = clone $surface;
        }

        return $copy;
    }

    protected function validateSurfaceName(string $name): void
    {
        if (! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $name)) {
            throw new LogicException('A surface name must start with a letter and contain only letters, digits, underscores or hyphens.');
        }
    }

    public function surface(string $name, ?Surface $surface): static
    {
        $this->validateSurfaceName($name);

        if ($surface === null) {
            unset($this->surfaces[$name]);
        } else {
            $this->surfaces[$name] = $surface;
        }

        return $this;
    }

    /** @return array<string, Surface> */
    public function getSurfaces(?Context $context = null): array
    {
        $surfaces = $this->resolveSurfaces();

        if ($this instanceof HasDefaultActions) {
            foreach ($this->getDefaultActions($context?->inside('')) as $name => $action) {
                $this->validateSurfaceName($name);
                $surfaces[$name] ??= $action;
            }
        }

        if (($surfaces !== [] || $this instanceof HasDefaultActions) && $this->methods !== [] && array_intersect(['prepareSurface', 'surface', 'readSurface', 'applySurface'], array_keys($this->methods)) !== []) {
            throw new LogicException('A surface owner cannot override the surface transport methods.');
        }

        return $surfaces;
    }

    /** @return array<string, Surface> */
    protected function resolveSurfaces(): array
    {
        return $this->surfaces;
    }

    /** @return array<string, array<string, mixed>> */
    public function renderSurfaces(Context $context): array
    {
        $surfaces = $this->getSurfaces($context);

        if ($surfaces !== [] && blank($this->getKey())) {
            throw new LogicException('A surface owner needs a key.');
        }

        $definitions = [];

        foreach ($surfaces as $name => $surface) {
            if ($this instanceof HasDefaultActions) {
                $surface->validate($this);
            }

            $definitions[$name] = $surface->definition($context, $name, $this);
        }

        return $definitions;
    }

    /** @internal */
    public function subjectBinding(Subject $subject): static
    {
        $this->subjectBinding = $subject;

        return $this;
    }

    /** @internal */
    public function bindSubjectContext(Context $context, string $address): Context
    {
        // A reused action or group must not replace the row selected by the table.
        $entry = $context->getResolvedComponent();

        if ($entry?->component === $this && $entry->isRecordAction()) {
            return $context;
        }

        $parent = $context->getSubject();

        if (($relationship = $this->getRelationship($parent instanceof Model ? $parent : $context->getSubjectType())) !== null) {
            if ($this->subjectBinding !== null) {
                throw new LogicException('A relationship component cannot also configure a subject.');
            }

            if (! $this instanceof Field || $this->getItemSchema() === null) {
                if ($relationship['mapping'] === null) {
                    throw new LogicException('A relationship requires a parent model.');
                }

                return $relationship['mapping']->relatedSubject($relationship['name'])->resolve($context, $address)->withSubjectPath('');
            }
        }

        return $this->subjectBinding?->resolve($context, $address)->withSubjectPath('') ?? $context;
    }

    /** @internal */
    public function scopeChildren(Context $context): Context
    {
        if ($this->subjectBinding !== null || $this->getRelationship() !== null || $this->getStatePath() === '') {
            return $context;
        }

        return $context->withSubjectPath(trim(($context->getEntryScope()['path'] ?? '') . '.' . $this->getStatePath(), '.'));
    }

    public function statePath(?string $path): static
    {
        $this->statePath = $path;

        return $this;
    }

    public function getStatePath(): string
    {
        return $this->statePath ?? ($this instanceof Field ? '' : ($this->getRelationship()['name'] ?? ''));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function disabled(bool | Expression | Closure $condition = true): static
    {
        $this->isDisabled = $condition;

        return $this;
    }

    public function isDisabled(Context $context): bool
    {
        return $this->evaluateBoolean($this->isDisabled, $context);
    }

    /** @return Expression<bool> | null */
    public function getDisabledExpression(): ?Expression
    {
        if (! $this->isDisabled instanceof Expression) {
            return null;
        }

        $this->isDisabled->assertBooleanResult();

        return $this->isDisabled;
    }

    public function clearAfterStateUpdatedHooks(): static
    {
        return $this->afterStateUpdated(null);
    }

    public function afterStateUpdated(?Closure $callback): static
    {
        if ($callback === null) {
            $this->afterStateUpdated = [];

            return $this;
        }

        $this->afterStateUpdated[] = $callback;

        return $this;
    }

    /** @return list<Closure(mixed ...): void> */
    public function getAfterStateUpdated(): array
    {
        return $this->afterStateUpdated;
    }

    public function callAfterStateUpdated(Context $context): void
    {
        foreach ($this->afterStateUpdated as $callback) {
            $this->evaluate($callback, $context);
        }
    }

    /** @param array<string, Method> $methods */
    public function methods(array $methods): static
    {
        $this->methods = $methods;

        return $this;
    }

    /** @return array<string, Method> */
    public function getMethods(): array
    {
        $surfaces = $this instanceof HasDefaultActions ? null : $this->getSurfaces();

        if ($surfaces === []) {
            return $this->methods;
        }

        $resolve = function (Context $context, array $arguments) use ($surfaces): array {
            $surfaces ??= $this->getSurfaces($context);
            $name = $arguments['surface'] ?? null;

            if (! is_string($name) || ! isset($surfaces[$name])) {
                abort(404);
            }
            $surfaces[$name]->validate($this, $context->formTargets->protectsEditorsByDefault ?? false);

            return [$name, $surfaces[$name]];
        };
        $call = function (Context $context, array $arguments, bool $reading = false, bool $applying = false) use ($resolve): array {
            [$name, $surface] = $resolve($context, $arguments);

            return $surface->call($context, $arguments, $this, $name, $reading, $applying);
        };

        return [...$this->methods,
            'prepareSurface' => Method::make(function (Context $context, array $arguments) use ($resolve): array {
                [$name, $surface] = $resolve($context, $arguments);
                abort_if(isset($arguments['key']) && $arguments['key'] !== ($surface->getKey() ?? $name), 404);

                return $surface->prepare($context, $surface->mountArguments($arguments), $this, $name);
            }),
            'surface' => Method::isolated($call),
            'readSurface' => Method::make(static fn (Context $context, array $arguments): array => $call($context, $arguments, true)),
            'applySurface' => Method::write(static fn (Context $context, array $arguments): Submission => new Submission($call($context, $arguments, applying: true))),
        ];
    }

    public function key(?string $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    protected function inferKeyFromHeading(mixed $heading, string $type): ?string
    {
        if (! is_string($heading) || ! $this->needsKey()) {
            return null;
        }

        $slug = Str::slug(Str::transliterate($heading, strict: true));
        $statePath = $this->getStatePath();

        return $slug === '' ? null : $slug . '::' . (filled($statePath) ? "{$statePath}::{$type}" : $type);
    }

    protected function needsKey(): bool
    {
        return ($this->slots !== [])
            || ($this->methods !== [])
            || $this instanceof HasDefaultActions
            || ($this->resolveSurfaces() !== [])
            || $this->hasLazyLoadingConfiguration()
            || $this->hasPollingConfiguration()
            || $this->hasRealtimeConfiguration()
            || (($this->schema instanceof Schema) && $this->schema->hasLazyLoadingConfiguration());
    }

    public function subjectKey(string | Closure | null $key): static
    {
        $this->subjectKey = $key;

        return $this;
    }

    public function getSubjectKey(Context $context): ?string
    {
        if ($this->subjectKey === null) {
            return null;
        }

        $key = $this->evaluate($this->subjectKey, $context->inside(''));

        if (! is_string($key)) {
            throw new LogicException('A subject key must be a nonempty string.');
        }

        return $key;
    }

    public function realtime(bool | Closure $condition = true): static
    {
        $this->isRealtime = $condition;

        return $this;
    }

    /** @internal */
    public function hasRealtimeConfiguration(): bool
    {
        return $this->isRealtime !== false || $this->realtimeList !== null;
    }

    public function isRealtime(Context $context): bool
    {
        return $this->realtimeList !== null || $this->evaluateBoolean($this->isRealtime, $context->inside(''));
    }

    /**
     * Refreshes the component after committed changes to a resource's records, by class or slug.
     *
     * @param  class-string<Resources\Resource> | string | null  $resource
     */
    public function realtimeList(?string $resource): static
    {
        $this->realtimeList = $resource;

        return $this;
    }

    public function getRealtimeList(): ?string
    {
        return $this->realtimeList;
    }

    /** @internal */
    public function validateRealtimeList(): void
    {
        if ($this->realtimeList !== null && ($this instanceof Table || $this instanceof Form || $this->subjectKey !== null)) {
            throw new LogicException('Use `realtimeList()` on a read-only component without `subjectKey()`. Tables follow their own resource list.');
        }
    }

    /** @param string | Closure(mixed ...): (string | null) | null $interval */
    public function poll(string | Closure | null $interval): static
    {
        $this->pollingInterval = $interval;

        return $this;
    }

    public function getPollingInterval(Context $context): ?string
    {
        return $this->evaluate($this->pollingInterval, $context->inside(''));
    }

    /** @internal */
    public function hasPollingConfiguration(): bool
    {
        return $this->pollingInterval !== null;
    }

    /** @internal */
    public function getPollingMilliseconds(?Context $context = null): ?int
    {
        $interval = $context === null
            ? ($this->pollingInterval instanceof Closure ? null : $this->pollingInterval)
            : $this->getPollingInterval($context);

        if ($interval === null) {
            return null;
        }

        if (! preg_match('/^([0-9]+)(ms|s|m)$/D', $interval, $matches)) {
            throw new LogicException('A polling interval must use milliseconds, seconds or minutes, such as 500ms, 10s or 1m.');
        }

        $milliseconds = (float) $matches[1] * match ($matches[2]) {
            'ms' => 1,
            's' => 1000,
            'm' => 60000,
        };

        if ($milliseconds < 1 || $milliseconds > 2147483647) {
            throw new LogicException('A polling interval must be between 1 and 2147483647 milliseconds.');
        }

        return (int) $milliseconds;
    }

    /** @internal */
    public function allowsAutomaticRefresh(): bool
    {
        return ! $this instanceof Form && ! $this instanceof Field && ! $this instanceof ActionTrigger
            && $this->getUpload() === null
            && $this->getSurfaces() === []
            && array_all($this->getMethods(), static fn (Method $method): bool => $method->isReading());
    }

    /** @param array<string, int | 'full' | Closure | null> | int | 'full' | Expression<mixed> | Closure | null $span */
    public function columnSpan(array | int | string | Expression | Closure | null $span): static
    {
        $this->columnSpan = Columns::add($this->columnSpan, $span, 'columnSpan');

        return $this;
    }

    public function columnSpanFull(): static
    {
        return $this->columnSpan(['default' => 'full']);
    }

    /** @return Responsive */
    public function getColumnSpan(?Context $context = null): array
    {
        return Columns::resolve($this->columnSpan, 'columnSpan', $context, $this);
    }

    /** @param array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $start */
    public function columnStart(array | int | Expression | Closure | null $start): static
    {
        $this->columnStart = Columns::add($this->columnStart, $start, 'columnStart');

        return $this;
    }

    /** @return Responsive */
    public function getColumnStart(?Context $context = null): array
    {
        return Columns::resolve($this->columnStart, 'columnStart', $context, $this);
    }

    /** @param array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $order */
    public function columnOrder(array | int | Expression | Closure | null $order): static
    {
        $this->columnOrder = Columns::add($this->columnOrder, $order, 'columnOrder');

        return $this;
    }

    /** @return Responsive */
    public function getColumnOrder(?Context $context = null): array
    {
        return Columns::resolve($this->columnOrder, 'columnOrder', $context, $this);
    }

    public function gridContainer(bool | Closure $condition = true): static
    {
        $this->isGridContainer = $condition;

        return $this;
    }

    public function isGridContainer(Context $context): bool
    {
        return is_bool($this->isGridContainer) ? $this->isGridContainer : $this->evaluateBoolean($this->isGridContainer, $context->inside(''), parameters: $context->layoutParameters);
    }

    protected function hasDynamicGridPlacement(bool $includeExpressions = false): bool
    {
        if ($this->isGridContainer instanceof Closure) {
            return true;
        }

        foreach ([$this->columnSpan, $this->columnStart, $this->columnOrder] as $declarations) {
            foreach ($declarations as $value) {
                if ($value instanceof Closure || ($includeExpressions && $value instanceof Expression)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @internal
     *
     * @return array{columnSpan?: Responsive, columnStart?: Responsive, columnOrder?: Responsive, gridContainer?: true}
     */
    public function getGridProps(Context $context): array
    {
        return array_filter([
            'columnSpan' => $this->getColumnSpan($context),
            'columnStart' => $this->getColumnStart($context),
            'columnOrder' => $this->getColumnOrder($context),
            'gridContainer' => $this->isGridContainer($context),
        ]);
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function grow(bool | Expression | Closure | null $condition = true): static
    {
        $this->canGrow = $condition;

        return $this;
    }

    /** @internal
     * @return array{grow?: bool, growWhen?: array<string, mixed>}
     */
    public function getGrowthProps(Context $context): array
    {
        if ($this->canGrow === null) {
            return [];
        }

        $condition = $this->canGrow;

        if ($condition instanceof Closure) {
            $condition = $this->evaluate($condition, $context->inside('')) ?? true;
        }

        $growth = ['grow' => $context->evaluateBoolean($condition, $this)];

        if ($condition instanceof Expression) {
            $growth['growWhen'] = $condition->toArray($context->getContainer());
        }

        return $growth;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hidden(bool | Expression | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function visible(bool | Expression | Closure $condition = true): static
    {
        if ($condition instanceof Expression) {
            $condition->assertBooleanResult();
        }

        return $this->hidden(match (true) {
            $condition instanceof Expression => $condition->not(),
            $condition instanceof Closure => static fn (Context $context, Component $component): bool => ! $component->evaluate($condition, $context),
            default => ! $condition,
        });
    }

    public function isHidden(Context $context): bool
    {
        return $this->evaluateBoolean($this->isHidden, $context);
    }

    /** @return Expression<bool> | null */
    public function getHiddenExpression(): ?Expression
    {
        if (! $this->isHidden instanceof Expression) {
            return null;
        }

        $this->isHidden->assertBooleanResult();

        return $this->isHidden;
    }

    /** @param list<Component | string | Htmlable> | Schema | Closure $components */
    public function schema(array | Schema | Closure $components): static
    {
        $schema = $components instanceof Closure ? $components : Schema::from($components);
        $this->assertCanContainChildren($schema);
        $this->schema = $schema;

        return $this;
    }

    /** @param array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $columns */
    public function columns(array | int | Expression | Closure | null $columns = 2): static
    {
        $this->assertCanContainChildren();
        $this->columns = Columns::add($this->columns ?? [], $columns);

        return $this;
    }

    public function gap(bool | Closure | null $condition = true): static
    {
        $this->assertCanContainChildren();
        $this->hasGap = $condition;

        return $this;
    }

    public function dense(bool | Closure | null $condition = true): static
    {
        $this->assertCanContainChildren();
        $this->isDense = $condition;

        return $this;
    }

    protected function assertCanContainChildren(Schema | Closure | null $schema = null): void
    {
        if (static::CAN_CONTAIN_CHILDREN || ($schema instanceof Schema && $schema->getComponents() === [] && ! $schema->hasLayout())) {
            return;
        }

        throw new LogicException(class_basename($this) . ' cannot contain child components. Put them in a section.');
    }

    public function hasDynamicSchema(): bool
    {
        return $this->schema instanceof Closure;
    }

    /** Only opt in when every item can reuse the same render without calling application code. */
    public function supportsLocalItems(bool $fromState): bool
    {
        return false;
    }

    /** @internal Whether the browser can count all collections under this component. */
    public function hasVisibleItemState(): bool
    {
        return $this->isHidden === false || $this->isHidden instanceof Expression;
    }

    /** @internal Whether existing keyed rows can change position without restoring protected state. */
    public function canMoveLocalItems(): bool
    {
        return $this->hasVisibleItemState() && $this->isDisabled === false && $this->surfaces === []
            && ! $this->hasDynamicGridPlacement() && ! $this instanceof HasDefaultActions;
    }

    protected function hasFixedItemSettings(): bool
    {
        if (! $this->canMoveLocalItems() || $this->hasLazyLoadingConfiguration() || $this->subjectBinding !== null || $this->relationship !== null || $this->slots !== [] || $this->methods !== []) {
            return false;
        }

        // Reject new callback settings by default. The template never runs hooks, form
        // loads or submission. Fields check their fill and default settings separately.
        $settings = get_object_vars($this);
        unset($settings['afterStateUpdated'], $settings['fillUsing'], $settings['submitUsing']);

        if ($this instanceof Field) {
            unset(
                $settings['default'], $settings['rules'], $settings['validationMessages'], $settings['validationAttribute'], $settings['shouldShowAllValidationMessages'],
                $settings['isValidated'], $settings['isSubmitted'], $settings['isSubmittedWhenHidden'], $settings['isSubmittedWhenDisabled'],
                $settings['componentsToPartiallyRenderAfterStateUpdated'], $settings['isPartiallyRenderedAfterStateUpdated'],
                $settings['regexPattern'], $settings['inValidationRuleValues'], $settings['shouldUniqueValidationIgnoreRecordByDefault'],
            );
        }

        return ! array_any($settings, static fn (mixed $setting): bool => $setting instanceof Closure || (is_array($setting) && array_any($setting, static fn (mixed $item): bool => $item instanceof Closure)));
    }

    /** @param array<string, mixed> $parameters */
    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        $schema = $this->schema;

        if ($schema instanceof Closure) {
            // Item schemas read sibling fields from inside the item, but `$state` belongs to the collection.
            if ($context?->getItemKey() !== null && $this instanceof Field && $this->getItemSchema() !== null) {
                $parameters['state'] = $context->get('../') ?? [];
            }

            $schema = $context === null ? [] : $this->evaluate($schema, $context, $parameters);
        }

        return Schema::from($schema, $this->columns, $this->hasGap, $this->isDense);
    }

    /** @param list<Component | string | Htmlable> | Schema | Closure $components */
    public function slot(string $name, array | Schema | Closure $components): static
    {
        $this->assertCanUseSlot($name);
        $this->slots[$name] = app(Slot::class, ['name' => $name, 'owner' => $this])->schema($components);

        return $this;
    }

    protected function assertCanUseSlot(string $name): void
    {
        if ($this instanceof Field || $this instanceof Form || ! static::CAN_CONTAIN_CHILDREN) {
            throw new LogicException('Named slots are supported on layout and custom components.');
        }
    }

    /** @return list<Slot> */
    public function getSlots(): array
    {
        return array_values($this->slots);
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function evaluate(mixed $value, Context $context, array $parameters = []): mixed
    {
        return $context->evaluate($value, $this, $parameters);
    }

    /**
     * @param  bool | Expression<mixed> | Closure(mixed ...): bool  $value
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateBoolean(bool | Expression | Closure $value, Context $context, ?string $prop = null, array $parameters = []): bool
    {
        return $context->evaluateBoolean($value, $this, $prop, $parameters);
    }

    abstract public function getType(): string;

    public function validate(): void {}

    /** Only at startup, not during discovery while form values and defaults are still being filled. */
    public function validateFixedSchema(): void {}

    /** @param array<string, mixed> $props */
    public function validateItemSchema(int $componentCount, array $props): void {}

    public function upload(?Upload $upload): static
    {
        $this->upload = $upload;

        return $this;
    }

    public function getUpload(): ?Upload
    {
        return $this->upload;
    }

    /** @return array<string, mixed> */
    public function getProps(Context $context): array
    {
        return [];
    }

    /** @param string | Closure(mixed ...): (string | null) | null $id */
    public function id(string | Closure | null $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function getId(Context $context): ?string
    {
        $id = $this->evaluate($this->id, $context);

        if ($id === null) {
            return null;
        }

        $id = preg_replace('/[<>"\'`\x00-\x20\x7F]/', '', $id);

        return $id === '' ? null : $id;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraAttributes = [];
        }

        $this->extraAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, string | true> */
    public function getExtraAttributes(Context $context): array
    {
        $attributes = $this->evaluateAttributes($this->extraAttributes, $context);

        if (! $this instanceof Field && ($id = $this->getId($context)) !== null) {
            $attributes['id'] = $id;
        }

        return $attributes;
    }

    /**
     * Merges attribute arrays in order: a later value replaces an earlier one, `class` joins, and `null` or
     * `false` removes the attribute.
     *
     * @param  list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>>  $registrations
     * @param  array<string, mixed>  $parameters
     * @return array<string, string | true>
     */
    protected function evaluateAttributes(array $registrations, Context $context, array $parameters = []): array
    {
        $attributes = [];

        foreach ($registrations as $registration) {
            foreach ($this->evaluate($registration, $context, $parameters) as $name => $value) {
                if ($name === 'class' && is_string($value) && isset($attributes['class']) && is_string($attributes['class'])) {
                    $value = "{$attributes['class']} {$value}";
                }

                if ($value === null || $value === false) {
                    unset($attributes[$name]);

                    continue;
                }

                $attributes[$name] = $value === true ? true : (string) $value;
            }
        }

        return $attributes;
    }
}
