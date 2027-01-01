<?php

namespace Filament;

use ArrayObject;
use Closure;
use Filament\Actions\ActionTrigger;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Item;
use Filament\Forms\FormState;
use Filament\Forms\Get;
use Filament\Forms\Items;
use Filament\Forms\PendingUploadMoves;
use Filament\Forms\Set;
use Filament\Persistence\EditSnapshot;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Record;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\FormTargets;
use Filament\Schemas\PageStateReads;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Slot;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Layout\Component as ColumnLayout;
use Filament\Tables\Table;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Reflector;
use Illuminate\Validation\ValidationException;
use IteratorAggregate;
use LogicException;
use ReflectionAttribute;
use ReflectionFunction;
use ReflectionParameter;
use stdClass;
use WeakMap;

/** @phpstan-type EntryScope array{fromState: bool, path: string, inlineLabel: bool} */
class Context
{
    /**
     * @var ArrayObject<string, array{identity: object, type: class-string | null, passive: bool, parent: ?SubjectScope, parentRevision: int, parentResolution: int, container: string, state: array<array-key, mixed>, scope: SubjectScope}>
     *
     * @internal
     */
    public ArrayObject $subjects;

    /**
     * The form's fields with an item schema, by their state paths. Every context of the form shares them.
     *
     * @var ArrayObject<string, Field> | null
     *
     * @internal
     */
    public ?ArrayObject $collectionFields = null;

    /** @internal */
    public ?stdClass $wireRequest = null;

    /** @internal */
    public ?FormTargets $formTargets = null;

    /**
     * @var array<string, true>
     *
     * @internal
     */
    public array $laterUpdates = [];

    /**
     * @var Closure(int): void | null
     *
     * @internal
     */
    public ?Closure $checkDefaultItems = null;

    protected ?SubjectScope $subject = null;

    protected bool $isItemTemplate = false;

    protected ?ResolvedComponent $resolvedComponent = null;

    /**
     * @internal Resolved entry or collection state available to layout callbacks during this render.
     *
     * @var array{state?: mixed}
     */
    public array $layoutParameters = [];

    /** @var EntryScope | null */
    protected ?array $entryScope = null;

    /** @var array<string, SubjectScope | null> */
    protected array $itemSubjects = [];

    /** @var array<string, EntryScope> */
    protected array $itemEntryScopes = [];

    /** @var WeakMap<SubjectScope, object | array<array-key, mixed>> | null */
    protected ?WeakMap $subjectReplacements = null;

    /** @var WeakMap<Closure, list<ReflectionParameter>> | null */
    protected static ?WeakMap $callbackParameters = null;

    /** @var Closure(string): mixed | null */
    protected ?Closure $expressionValues = null;

    protected ?Tree $entryFields = null;

    /** @internal */
    public ?PendingUploadMoves $pendingUploadMoves = null;

    /** @internal */
    public ?EditSnapshot $editSnapshot = null;

    /**
     * The names of the pivot attributes that a related record action allows its form's fields to show.
     *
     * @internal
     *
     * @var list<string>
     */
    public array $pivotAttributes = [];

    /**
     * @internal
     *
     * @var array{schema: Schema, save: Closure(ModelPersistence, Context): void, inputPaths: list<string>} | null
     */
    public ?array $actionForm = null;

    /**
     * @internal
     *
     * @var (Closure(string, mixed): mixed) | null
     */
    public ?Closure $resolveDistinctSibling = null;

    /**
     * @internal
     *
     * @var (Closure(): mixed) | null
     */
    public ?Closure $resolveInitialValue = null;

    /** @var Closure(string): Upload | null */
    protected ?Closure $resolveUpload = null;

    /** @var Closure(): FormState | null */
    protected ?Closure $filledState = null;

    /** @var array<string, array<string, mixed>> */
    protected array $expressions = [];

    /** @var array<string, mixed> */
    protected array $arguments = [];

    /** @var array<array-key, mixed> | null */
    protected ?array $parentData = null;

    /** @var Closure(string, bool): array<array-key, mixed> | null */
    protected ?Closure $itemStateResolver = null;

    /**
     * @internal
     *
     * @var Closure(string): void | null
     */
    public ?Closure $schemaValidator = null;

    /**
     * @internal
     *
     * @var Closure(string): void | null
     */
    public ?Closure $formComponentSaver = null;

    /** @var list<array<array-key, mixed>> */
    protected array $ancestorDrafts = [];

    protected string $surfaceOwnerContainer = '';

    /** @internal */
    public bool $isReadOnlyRelationship = false;

    /** @internal Null outside a mounted form. */
    public ?bool $hasDynamicSurfaceSchema = null;

    /** @var list<string> */
    protected array $surfacePath = [];

    /** @internal */
    public static function currentUser(): ?Authenticatable
    {
        // Console requests don't have a user resolver. A routed request may have its own, even for guests.
        /** @var Authenticatable | null $user */
        $user = app()->bound('request') && request()->route() !== null
            ? request()->user()
            : Auth::userResolver()(null);

        return $user;
    }

    /**
     * @internal
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function asUser(Authenticatable $user, Closure $callback): mixed
    {
        // Policies and callbacks read the caller from both the guard and the request.
        $guard = Auth::guard();
        $previous = $guard->hasUser() ? $guard->user() : null;
        $request = request();
        $resolver = $request->getUserResolver();
        // Signing the caller in mustn't run `Authenticated` listeners, which could write.
        $events = ($guard instanceof SessionGuard) ? $guard->getDispatcher() : null;

        if ($guard instanceof SessionGuard && $events instanceof Dispatcher) {
            $guard->setDispatcher(new NullDispatcher($events));
        }

        try {
            $guard->setUser($user);
            $request->setUserResolver(static fn (): Authenticatable => $user);

            return $callback();
        } finally {
            $request->setUserResolver($resolver);

            if ($previous === null) {
                Auth::forgetUser();
            } else {
                $guard->setUser($previous);
            }

            if ($guard instanceof SessionGuard && $events instanceof Dispatcher) {
                $guard->setDispatcher($events);
            }
        }
    }

    /**
     * @internal
     *
     * @return array{string, class-string<Model>, mixed} | null
     */
    public function getTenantIdentity(): ?array
    {
        $tenant = $this->request->attributes->get('filament.tenant');

        return $tenant instanceof Model ? [Panel::fromRequest($this->request)->getId(), $tenant::class, $tenant->getKey()] : null;
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel> | TModel  $model
     * @return Builder<TModel>
     */
    public function newQuery(string | Model $model): Builder
    {
        // Start from the resolved instance, so a custom table or connection is kept.
        $instance = $model instanceof Model ? $model : new $model;
        // @phpstan-ignore filament.directQuery (This is the query factory that binds the request's tenant below.)
        $query = $instance->newQuery();

        return $this->scopeToTenant($query);
    }

    /**
     * @internal
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function scopeToTenant(Builder $query): Builder
    {
        if ($this->request->attributes->has('filament.tenant')) {
            $panel = Panel::fromRequest($this->request);
            $ownership = $panel->getTenantOwnershipForModel($query->getModel()::class, $this->request);

            if ($ownership !== null) {
                // Bind the tenant now, even if the caller runs the query after the request ends.
                $query->withGlobalScope($panel->getTenancyScopeName(), $ownership->scope(...));
            }
        }

        return $query;
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     */
    public function withParentData(array $data): static
    {
        $context = clone $this;
        $context->parentData = $data;

        return $context;
    }

    /** @return array<array-key, mixed> | null */
    public function getParentData(): ?array
    {
        return $this->parentData;
    }

    /** @return list<array<array-key, mixed>> Outermost first, excluding the current draft. */
    public function getAncestorDrafts(): array
    {
        return $this->ancestorDrafts;
    }

    /** @internal */
    public function withSurfaceOwnerState(): static
    {
        return $this->ancestorDrafts === []
            ? $this
            : $this->at(new FormState($this->ancestorDrafts[array_key_last($this->ancestorDrafts)]), $this->surfaceOwnerContainer);
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @internal
     */
    public function withArguments(array $arguments, bool $merge = false): static
    {
        $context = clone $this;
        $context->arguments = $merge ? array_replace($this->arguments, $arguments) : $arguments;

        return $context;
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getArguments(): array
    {
        return $this->arguments;
    }

    /** @internal */
    public function forSurface(?string $name = null): static
    {
        $context = app(static::class, ['request' => $this->request])->withArguments($this->arguments);
        $context->ancestorDrafts = [...$this->ancestorDrafts, $this->state->all()];
        $context->surfaceOwnerContainer = $this->container;
        $context->isReadOnlyRelationship = $this->isReadOnlyRelationship || ($this->resolvedComponent?->isInReadOnlyRelationship() ?? false);

        if ($name !== null) {
            $context->surfacePath = [...$this->getComponentDefinitionPath(), $name];
        }

        $arguments = $this->wireRequest->arguments ?? null;

        if ($arguments instanceof stdClass && ($arguments->request ?? null) instanceof stdClass) {
            $context->wireRequest = $arguments->request;
        }

        return $context;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function getComponentDefinitionPath(): array
    {
        $entry = $this->resolvedComponent;

        if ($entry === null) {
            return $this->surfacePath;
        }

        // Keep the form root and named owners, but never partition a definition by browser item keys.
        $key = ($entry->ancestors[0] ?? $entry)->parentKey;

        foreach ([...$entry->ancestors, $entry] as $part) {
            $key = trim($key . '.' . ($part->component instanceof Item ? '*' : $part->component->getKey()), '.');
        }

        return [...$this->surfacePath, $key];
    }

    public function __construct(
        public Request $request,
        public FormState $state = new FormState,
        protected string $container = '',
        protected mixed $previous = null,
    ) {
        $this->subjects = new ArrayObject;
    }

    public function getContainer(): string
    {
        return $this->container;
    }

    /** @internal */
    public function getResourcePage(): ?ResourcePage
    {
        $slug = $this->request->route('filamentPage');
        $page = is_string($slug) ? Panel::fromRequest($this->request)->getRegisteredPage($slug) : null;

        return $page instanceof ResourcePage ? $page : null;
    }

    /** @internal */
    public function getTable(): Table
    {
        $table = $this->wireRequest->table ?? null;
        [$component, $key, $inSlot] = $this->closestTable() ?? throw new LogicException('This action needs a table.');
        abort_unless($inSlot && $table instanceof stdClass && $key === ($table->component ?? null), 404);

        return $component;
    }

    /**
     * The table whose header, toolbar or layout slot holds the current component, while rendering it.
     *
     * @internal
     */
    public function getSlotTable(): ?Table
    {
        [$component, , $inSlot] = $this->closestTable() ?? [null, null, false];

        return $inSlot ? $component : null;
    }

    /**
     * The closest table around the current component, and whether the component is in its header, toolbar or layout slots.
     *
     * @return array{Table, string, bool} | null
     */
    private function closestTable(): ?array
    {
        $child = null;

        foreach (array_reverse($this->resolvedComponent->ancestors ?? []) as $ancestor) {
            if ($ancestor->component instanceof Table) {
                return [$ancestor->component, $ancestor->key, $child instanceof Slot && in_array($child->getKey(), ['headerActions', 'toolbarActions', 'header', 'footer'], true)];
            }

            $child = $ancestor->component;
        }

        return null;
    }

    /**
     * The authorized query of the page's table with its active tab, filters and searches, covering every matching record on every page.
     *
     * @return Builder<Model>
     */
    public function getPageTableQuery(?string $table = null): Builder
    {
        $entry = $this->resolvedComponent ?? throw new LogicException('Reading the page table requires a component on the page.');

        if ($this->entryFields === null) {
            throw new LogicException('Read the page table in a component setting, such as a stat value, rather than a schema or visibility callback.');
        }

        $root = $entry->ancestors[0] ?? $entry;

        // Without a key, the page state read refreshes an ancestor, which may contain the table.
        if (blank($entry->component->getKey())) {
            throw new LogicException('A component that reads the page table needs a `key()`.');
        }

        if ($root->parentKey !== '' || $this->surfacePath !== []) {
            throw new LogicException('Only components outside forms and modals can read the page table.');
        }

        $tables = [];

        foreach ($root->tree->entries as $candidate) {
            if ($candidate->component instanceof Table && ($table === null || $candidate->key === $table) && ! array_any($candidate->ancestors, static fn (ResolvedComponent $ancestor): bool => $ancestor->component instanceof Table)) {
                $tables[] = $candidate;
            }
        }

        if (count($tables) !== 1) {
            throw new LogicException($table === null
                ? ($tables === [] ? 'The page has no table to read.' : 'The page has several tables. Pass the key of the table to read.')
                : "The page has no table with the key [{$table}].");
        }

        $owner = $tables[0];

        // Each refresh of the reader would render the table again with its initial state.
        if ($owner === $entry || in_array($entry, $owner->ancestors, true)) {
            throw new LogicException('The page table can\'t be read by the table or a component that contains it.');
        }

        $component = $owner->component;
        $field = 'pageTables.' . $owner->key;
        assert($component instanceof Table);
        $formState = clone $this->state;
        abort_if($owner->isHidden($this, $formState), 404);
        $here = $owner->context($this, $formState);
        // Query builder rules need the original JSON objects, which `readPageState()` decodes.
        $body = $this->request->attributes->get('filament.wireRequest');
        $sent = $this->readPageState($field) === null ? null : ($body instanceof stdClass ? $body->pageTables->{$owner->key} : null);

        if ($sent !== null && ! $sent instanceof stdClass) {
            throw ValidationException::withMessages([$field => Localization::get('filament-tables::validation.invalid_selection')]);
        }

        return $component->getPageQuery($here, $sent, $field);
    }

    /**
     * The applied values of the page's filters form, validated on the server. A component that reads them refreshes when they change.
     *
     * @return array<array-key, mixed>
     */
    public function getPageFilters(): array
    {
        $slug = $this->request->route('filamentPage');
        $page = is_string($slug) ? Panel::fromRequest($this->request)->getRegisteredPage($slug) : null;

        return $page?->getAppliedFilters($this) ?? [];
    }

    /**
     * Reads one page-state field from the request, such as `pageFilters` or `pageTables.orders`, and records the read on the component being rendered unless `$track` is false. It isn't validated.
     *
     * @internal
     */
    public function readPageState(string $path, bool $track = true): mixed
    {
        if ($track) {
            PageStateReads::of($this->request)->record($path);
        }

        [$field, $key] = explode('.', $path, 2) + [1 => null];
        $body = $this->request->attributes->get('filament.wireRequest');
        $value = $body instanceof stdClass ? ($body->{$field} ?? null) : null;

        if ($key !== null) {
            $value = $value instanceof stdClass ? ($value->{$key} ?? null) : null;
        }

        return $value === null ? null : json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    public function validateSchema(string $key): void
    {
        if ($this->schemaValidator === null) {
            throw new LogicException('Validating a schema requires a writing method inside a form.');
        }

        ($this->schemaValidator)($key);
    }

    public function canResolveInitialValue(): bool
    {
        return $this->resolveInitialValue !== null;
    }

    public function getInitialValue(): mixed
    {
        if ($this->resolveInitialValue === null) {
            throw new LogicException('Reading the initial value requires field validation outside a draft dialog.');
        }

        return ($this->resolveInitialValue)();
    }

    /**
     * @internal
     *
     * @return list<ResolvedComponent>
     */
    public function getChildComponents(): array
    {
        if ($this->entryFields === null || $this->resolvedComponent === null) {
            throw new LogicException('Reading children requires a resolved component.');
        }

        return $this->entryFields->childrenOf($this->resolvedComponent);
    }

    /**
     * @internal
     *
     * @return list<array<string, mixed>>
     */
    public function renderChildren(): array
    {
        if (($this->entryFields === null) || ($this->resolvedComponent === null)) {
            throw new LogicException('Rendering children requires a resolved component.');
        }

        return $this->entryFields->render($this, $this->state, $this->resolvedComponent);
    }

    /** @internal */
    public function getResolvedComponent(): ?ResolvedComponent
    {
        return $this->resolvedComponent;
    }

    /** @internal */
    public function withResolvedComponent(ResolvedComponent $component): static
    {
        $context = clone $this;
        $context->resolvedComponent = $component;

        return $context;
    }

    /** @internal */
    public function withFormUploads(Tree $tree, FormState $state): static
    {
        $context = clone $this;
        $context->resolveUpload = function (string $key) use ($tree, $state): Upload {
            $entry = $tree->find($key) ?? abort(404);

            return $entry->context($this, $state)->upload();
        };

        return $context;
    }

    /**
     * @internal
     *
     * @param  Closure(): FormState  $state
     */
    public function withFilledState(Closure $state): static
    {
        $context = clone $this;
        $context->filledState = $state;

        return $context;
    }

    /** @internal The form's state as the server fills it, without the browser's input. */
    public function getFilledState(): ?FormState
    {
        return $this->filledState === null ? null : ($this->filledState)();
    }

    /** @internal The same context reading the form's server-filled state instead of the browser's, or `null` outside a filled form. */
    public function filled(): ?static
    {
        $state = $this->getFilledState();

        if ($state === null) {
            return null;
        }

        $context = $this->at($state, $this->container);
        $context->expressionValues = null;

        return $context;
    }

    public function upload(?string $key = null): Upload
    {
        if ($key !== null && $this->resolveUpload !== null) {
            return ($this->resolveUpload)($key);
        }

        $entry = $this->resolvedComponent;

        if ($key !== null || $entry === null || ($upload = $entry->component->getUpload()) === null) {
            abort(404);
        }

        return $upload->bind($this, $entry);
    }

    /**
     * @internal
     *
     * @return EntryScope | null
     */
    public function getEntryScope(): ?array
    {
        return $this->entryScope;
    }

    /**
     * @internal
     *
     * @param  EntryScope | null  $scope
     */
    public function withEntryScope(?array $scope): static
    {
        if ($scope === null && $this->entryScope === null) {
            return $this;
        }

        $context = clone $this;
        $context->entryScope = $scope;

        return $context;
    }

    /** @internal */
    public function forComponent(Component $component): self
    {
        $entries = $this->resolvedComponent === null ? [] : [...$this->resolvedComponent->ancestors, $this->resolvedComponent];
        $entry = array_find(array_reverse($entries), static fn (ResolvedComponent $entry): bool => $entry->component === $component);

        if ($entry === null) {
            throw new LogicException('The component does not own this context.');
        }

        return $entry->context($this, $this->state, writing: true);
    }

    /** @internal */
    public function withSubjectPath(string $path): static
    {
        if (($this->entryScope['path'] ?? '') === $path) {
            return $this;
        }

        return $this->withEntryScope([
            'path' => $path,
            'fromState' => $this->entryScope['fromState'] ?? false,
            'inlineLabel' => $this->entryScope['inlineLabel'] ?? false,
        ]);
    }

    protected ?string $itemKey = null;

    protected ?int $itemIndex = null;

    /** @internal */
    public function withItem(string $key, int $index): static
    {
        $context = clone $this;
        $context->itemKey = $key;
        $context->itemIndex = $index;

        return $context;
    }

    /** @internal */
    public function withoutItem(): static
    {
        if ($this->itemKey === null) {
            return $this;
        }

        $context = clone $this;
        $context->itemKey = null;
        $context->itemIndex = null;

        return $context;
    }

    public function getItemKey(): ?string
    {
        return $this->itemKey;
    }

    public function getItemIndex(): ?int
    {
        return $this->itemIndex;
    }

    /** The nearest repeater, or other field with items, whose item holds the current component. */
    public function getParentRepeater(): ?Field
    {
        $field = $this->getParentRepeaterEntries()[0] ?? null;

        return $field?->component instanceof Field ? $field->component : null;
    }

    /** The absolute state path of the parent repeater, such as `members`. */
    public function getParentRepeaterStatePath(): ?string
    {
        return ($this->getParentRepeaterEntries()[0] ?? null)?->path;
    }

    /** The key of the parent repeater's item that holds the current component. */
    public function getParentRepeaterItemKey(): ?string
    {
        $item = ($this->getParentRepeaterEntries()[1] ?? null)?->component;

        return $item instanceof Item ? (string) $item->getKey() : null;
    }

    /**
     * Validates the parent repeater's item that holds the current component, and returns its submitted data. While an action
     * runs, validation errors stop it and show on the item's fields.
     *
     * @return array<array-key, mixed>
     */
    public function getParentRepeaterItemState(): array
    {
        return $this->resolveParentRepeaterItemState(validate: true);
    }

    /**
     * Returns the submitted data of the parent repeater's item that holds the current component, without validating it.
     *
     * @return array<array-key, mixed>
     */
    public function getParentRepeaterItemStateSnapshot(): array
    {
        return $this->resolveParentRepeaterItemState(validate: false);
    }

    /**
     * @internal
     *
     * @param  Closure(string, bool): array<array-key, mixed>  $resolver
     */
    public function withItemStateResolver(Closure $resolver): static
    {
        $context = clone $this;
        $context->itemStateResolver = $resolver;

        return $context;
    }

    /** @return array<array-key, mixed> */
    protected function resolveParentRepeaterItemState(bool $validate): array
    {
        $path = $this->getParentRepeaterStatePath();
        $item = $this->getParentRepeaterItemKey();

        if ($path === null || $item === null || $this->itemStateResolver === null) {
            throw new LogicException("A repeater item's state is only available while an action inside the item runs.");
        }

        $dataPath = $this->getParentRepeater()?->getItemDataPath() ?? '';

        return ($this->itemStateResolver)(rtrim($path . '.' . $item . '.' . $dataPath, '.'), $validate);
    }

    /** The zero-based position of the parent repeater's item that holds the current component. */
    public function getParentRepeaterItemIndex(): ?int
    {
        $item = ($this->getParentRepeaterEntries()[1] ?? null)?->component;

        return $item instanceof Item ? $item->getIndex() : null;
    }

    /** @return array{ResolvedComponent, ResolvedComponent} | array{} The repeater and its item. */
    protected function getParentRepeaterEntries(): array
    {
        $ancestors = $this->resolvedComponent->ancestors ?? [];

        for ($index = count($ancestors) - 1; $index > 0; $index--) {
            if ($ancestors[$index]->component instanceof Item && $ancestors[$index - 1]->component instanceof Field) {
                return [$ancestors[$index - 1], $ancestors[$index]];
            }
        }

        return [];
    }

    /** @return class-string | null */
    public function getSubjectType(): ?string
    {
        return $this->subject?->type;
    }

    /**
     * @template TSubject of object
     *
     * @param  class-string<TSubject> | null  $subjectType
     * @return ($subjectType is null ? object | array<array-key, mixed> : TSubject) | null
     */
    public function getSubject(?string $subjectType = null): object | array | null
    {
        if ($this->subject === null) {
            return null;
        }

        if ($subjectType !== null && $subjectType !== $this->subject->type) {
            throw new LogicException('The requested subject type does not match the configured subject.');
        }

        return $this->subjectReplacements[$this->subject] ?? $this->subject->instance;
    }

    /**
     * @template TSubject of object
     *
     * @param  class-string<TSubject> | null  $subjectType
     * @return ($subjectType is null ? object | array<array-key, mixed> : TSubject) | null
     */
    public function getParentSubject(?string $subjectType = null): object | array | null
    {
        return $this->withSubjectScope($this->subject?->parent)->getSubject($subjectType);
    }

    /** @param array<array-key, mixed> | object $subject */
    public function replaceSubject(object | array $subject): void
    {
        if ($this->subjectReplacements === null || $this->subject === null) {
            throw new LogicException('Subjects may only be replaced by submit handlers and writing methods with a subject.');
        }

        if ($this->subject->type === null ? ! is_array($subject) : ! $subject instanceof $this->subject->type) {
            throw new LogicException('A replacement subject must match the configured subject type.');
        }
        $this->subjectReplacements[$this->subject] = $subject;
    }

    /** @internal */
    public function getSubjectScope(): ?SubjectScope
    {
        return $this->subject;
    }

    /** @internal */
    public function withSubjectScope(?SubjectScope $scope): static
    {
        $context = clone $this;
        $context->subject = $scope;

        return $context;
    }

    /** @internal */
    public function forItemTemplate(): static
    {
        $context = $this->withSubjectScope(null);
        $context->isItemTemplate = true;

        return $context;
    }

    /** @internal */
    public function writingSubjects(): static
    {
        $context = clone $this;
        $context->subjectReplacements = new WeakMap;

        return $context;
    }

    /** @internal */
    public function publishSubjects(bool &$published = false): Closure
    {
        $before = [];

        foreach ($this->subjectReplacements ?? [] as $scope => $subject) {
            $before[] = [$scope, $scope->instance, $scope->revision];
            $scope->instance = $subject;
            $scope->revision++;
        }
        $published = $before !== [];

        return static function () use ($before): void {
            foreach ($before as [$scope, $subject, $revision]) {
                $scope->instance = $subject;
                $scope->revision = $revision;
            }
        };
    }

    public function get(string $path): mixed
    {
        return $this->getAt(FormState::relative($this->container, $path));
    }

    protected function getAt(string $path): mixed
    {
        $value = $this->state->get($path);
        $field = $this->collectionFields[$path] ?? null;

        return $field === null ? $value : $field->getCallbackState($value);
    }

    /**
     * The value as the form stores it, such as a collection's items by their keys.
     *
     * @internal
     */
    public function getRaw(string $path): mixed
    {
        return $this->state->get(FormState::relative($this->container, $path));
    }

    /**
     * @internal
     *
     * @param  ArrayObject<string, Field> | null  $fields
     */
    public function withCollectionFields(?ArrayObject $fields): static
    {
        $context = clone $this;
        $context->collectionFields = $fields;

        return $context;
    }

    public function getString(string $path): string
    {
        $value = $this->get($path);

        return is_string($value) ? $value : '';
    }

    public function set(string $path, mixed $value): void
    {
        $path = FormState::relative($this->container, $path);
        $field = $this->collectionFields[$path] ?? null;

        $list = $value instanceof IteratorAggregate ? iterator_to_array($value) : $value;

        // A list of text would otherwise be read as item keys.
        if ($field !== null && $list !== [] && Items::isKeyList($list)) {
            $value = $field->getFilledItems($list);
        }

        $this->state->set($path, $value);
    }

    public function old(): mixed
    {
        return $this->previous;
    }

    /**
     * Reads a boolean setting, rejecting an expression with a non-boolean branch before it
     * reaches the browser. With `$prop`, also sends an expression to the browser as that prop.
     *
     * @param  bool | Expression<mixed> | Closure(mixed ...): bool  $value
     * @param  array<string, mixed>  $parameters
     */
    public function evaluateBoolean(bool | Expression | Closure $value, ?Component $component = null, ?string $prop = null, array $parameters = []): bool
    {
        if ($value instanceof Expression) {
            $value->assertBooleanResult();
        }

        $result = $prop === null ? $this->evaluate($value, $component, $parameters) : $this->prop($prop, $value, $component, $parameters);

        if (($value instanceof Expression) && (! is_bool($result))) {
            throw new LogicException('A boolean setting expression must return a boolean.');
        }

        return (bool) $result;
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function evaluate(mixed $value, ?Component $component = null, array $parameters = []): mixed
    {
        if ($value instanceof Expression) {
            return $value->evaluate($this);
        }

        if (! $value instanceof Closure) {
            return $value;
        }

        if ($this->isItemTemplate) {
            throw new LogicException('Item templates cannot evaluate callbacks.');
        }

        static::$callbackParameters ??= new WeakMap;
        $reflectedParameters = static::$callbackParameters[$value] ??= new ReflectionFunction($value)->getParameters();

        if ($reflectedParameters === []) {
            return $value();
        }

        $get = null;
        $set = null;
        $named = [
            'context' => $this,
            'request' => $this->request,
            'formState' => $this->state,
            'old' => $this->old(),
            'subjectType' => $this->getSubjectType(),
            'subject' => $this->getSubject(),
            'parentSubject' => $this->getParentSubject(),
            'arguments' => $this->arguments,
        ];
        $objects = [$this, $this->request, $this->state];

        foreach ($parameters as $object) {
            if (($object instanceof Record) || ($object instanceof Column) || ($object instanceof ColumnLayout) || ($object instanceof ExportColumn) || ($object instanceof Exporter) || ($object instanceof ImportColumn) || ($object instanceof Importer) || ($object instanceof EmptyState) || ($object instanceof ListTab) || ($object instanceof Schema) || ($object instanceof ActionTrigger)) {
                $objects[] = $object;
            }
        }

        if (is_object($subject = $this->getSubject())) {
            $objects[] = $subject;

            if ($subject instanceof Model || $subject instanceof Record) {
                $named['record'] = $subject;
            }
        }

        if ($component !== null) {
            $named['component'] = $component;
            $objects[] = $component;

            if ($component instanceof Field) {
                $named['rawState'] = $this->getRaw($component->getName());
                $named['state'] = $component->getCallbackState($named['rawState']);

                // An attribute case sees the same source row in its rules, options and access checks.
                if ($component->getAttributeCase() !== null && ($subject instanceof Record || $this->getSubjectType() === Record::class)) {
                    $named['record'] = $subject instanceof Record ? $subject->attributes : null;
                }
            }
        }

        $named = array_replace($named, $parameters);
        $arguments = [];

        foreach ($reflectedParameters as $parameter) {
            $name = $parameter->getName();

            if ($name === 'get' && ! array_key_exists($name, $named)) {
                $named[$name] = $get ??= app(Get::class, ['context' => $this]);
            } elseif ($name === 'set' && ! array_key_exists($name, $named)) {
                $named[$name] = $set ??= app(Set::class, ['context' => $this]);
            } elseif ($name === 'ownerRecord' && ! array_key_exists($name, $named)) {
                $table = $component instanceof Table ? $component : $this->resolvedComponent?->component;

                if (! $table instanceof Table) {
                    $table = array_find(array_reverse($this->resolvedComponent->ancestors ?? []), static fn (ResolvedComponent $ancestor): bool => $ancestor->component instanceof Table)?->component;
                }

                if ($table instanceof Table) {
                    $named[$name] = $table->getOwnerRecord();
                }
            } elseif ($name === 'state' && $component instanceof ActionTrigger && ! array_key_exists($name, $named)) {
                $ancestors = $this->resolvedComponent->ancestors ?? [];

                for ($index = count($ancestors) - 1; $index >= 0; $index--) {
                    $owner = $ancestors[$index];

                    if (! $owner->component instanceof Field) {
                        continue;
                    }

                    // Only wrapper slots inherit the field's value, not repeater items or their controls.
                    $child = $ancestors[$index + 1]->component ?? null;

                    if ($child instanceof Slot && $child->getStatePath() === '') {
                        $named[$name] = $this->getAt($owner->path);
                    }

                    break;
                }
            }

            if (array_key_exists($name, $named)) {
                $arguments[] = $named[$name];

                continue;
            }

            $attribute = $parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;

            if ($attribute !== null) {
                $dependency = app()->resolveFromAttribute($attribute, $parameter);
                app()->fireAfterResolvingAttributeCallbacks($parameter->getAttributes(), $dependency);
                $arguments[] = $dependency;

                continue;
            }

            if (($class = Reflector::getParameterClassName($parameter)) !== null) {
                if (is_a(Get::class, $class, true)) {
                    $arguments[] = $get ??= app(Get::class, ['context' => $this]);

                    continue;
                }

                if (is_a(Set::class, $class, true)) {
                    $arguments[] = $set ??= app(Set::class, ['context' => $this]);

                    continue;
                }

                foreach ($objects as $object) {
                    if ($object instanceof $class) {
                        $arguments[] = $object;

                        continue 2;
                    }
                }

                if ($this->getSubjectType() !== null && is_a($this->getSubjectType(), $class, true)) {
                    $arguments[] = $this->getSubject();

                    continue;
                }

                if (! $parameter->isDefaultValueAvailable() || app()->bound($class)) {
                    $arguments[] = app()->make($class);

                    continue;
                }
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
            } elseif ($parameter->isVariadic()) {
                continue;
            } else {
                throw new BindingResolutionException("Unable to resolve callback parameter [\${$name}].");
            }
        }

        return $value(...$arguments);
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @param  array<string, mixed>  $parameters
     * @return ($value is Closure ? TResult : TValue)
     */
    public function prop(string $name, mixed $value, ?Component $component = null, array $parameters = []): mixed
    {
        if ($value instanceof Expression) {
            $this->expressions[$name] = $value->toArray($this->container);
        } else {
            unset($this->expressions[$name]);
        }

        return ($value instanceof Closure ? $this->inside('') : $this)->evaluate($value, $component, $parameters);
    }

    /** @return array<string, array<string, mixed>> */
    public function getExpressions(): array
    {
        return $this->expressions;
    }

    /** @internal */
    public function hasEntryField(string $path): bool
    {
        return $this->entryFields?->hasEntryField(FormState::relative($this->container, $path)) ?? false;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function getEntryItemKeys(string $path): array
    {
        return $this->entryFields?->getEntryItemKeys($this->withoutItem(), FormState::relative($this->container, $path)) ?? [];
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function copyItem(Field $field, string $key, array $data): array
    {
        $path = FormState::relative($this->container, $field->getName());
        $prefix = $path . '.' . $key . '.';
        $copy = new FormState($data);
        $identity = $field->getItemIdentity();
        $nested = [];
        $typed = [];

        // Another collection at the same path can own the record selector.
        foreach ($this->entryFields?->fields() ?? [] as $entry) {
            if (! $entry->component instanceof Field || ! $entry->isCollectionField()) {
                continue;
            }

            if ($entry->path === $path) {
                $identity ??= $entry->component->getItemIdentity();
            } elseif (str_starts_with($entry->path, $prefix)) {
                $name = substr($entry->path, strlen($prefix));
                $nested[$name] ??= $entry->component->getItemIdentity();

                if ($nested[$name] === 'type') {
                    $typed[] = $name . '.';
                }
            }
        }

        if ($identity !== null && $identity !== 'type') {
            $copy->set($identity, null);
        }

        // Visit descendants before replacing their parents' keys.
        foreach (array_reverse($nested, true) as $name => $selector) {
            if ($identity === null && $selector === null && ! array_any($typed, static fn (string $prefix): bool => str_starts_with((string) $name, $prefix))) {
                continue;
            }

            $items = Items::keyed($copy->get((string) $name));
            $copies = [];
            $used = $items;

            foreach ($items as $item) {
                if ($selector !== null && $selector !== 'type') {
                    $item[$selector] = null;
                }

                $newKey = Items::newKey($used);
                $used[$newKey] = true;
                $copies[$newKey] = $item;
            }

            $copy->set((string) $name, $copies);
        }

        return $copy->all();
    }

    /**
     * @internal
     *
     * @param  array<string, mixed> | null  $expression
     */
    public function setEntryStateExpression(?array $expression): void
    {
        if ($expression === null) {
            unset($this->expressions['state']);

            return;
        }

        $this->expressions['state'] = $expression;
    }

    public function getExpressionValue(string $path): mixed
    {
        $path = FormState::relative($this->container, $path);

        return $this->expressionValues === null ? $this->state->get($path) : ($this->expressionValues)($path);
    }

    /** @param Closure(string): mixed | null $values */
    public function withExpressionValues(?Closure $values, ?Tree $entryFields = null): static
    {
        $context = clone $this;
        $context->expressionValues = $values;
        $context->entryFields = $entryFields;

        return $context;
    }

    /** The same request with its own copy of the state, for a component in the container at `$container`, relative to this one. */
    public function inside(string $container): static
    {
        $container = FormState::relative($this->container, $container);
        $context = $this->at(clone $this->state, $container);
        $context->subject = array_key_exists($container, $this->itemSubjects) ? $this->itemSubjects[$container] : $this->subject;
        $context->entryScope = $this->itemEntryScopes[$container] ?? $this->entryScope;
        $context->subjectReplacements = null;

        return $context;
    }

    /**
     * @param  array<string, SubjectScope | null>  $subjects
     * @param  array<string, EntryScope>  $entryScopes
     *
     * @internal
     */
    public function withItemScopes(array $subjects, array $entryScopes): static
    {
        $context = clone $this;
        $context->itemSubjects = $subjects;
        $context->itemEntryScopes = $entryScopes;

        return $context;
    }

    public function at(FormState $state, string $container = '', mixed $old = null): static
    {
        $context = clone $this;
        $context->state = $state;
        $context->container = $container;
        $context->previous = $old;
        $context->expressions = [];
        $context->layoutParameters = [];

        return $context;
    }
}
