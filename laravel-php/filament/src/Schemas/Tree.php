<?php

namespace Filament\Schemas;

use Filament\Actions\Action;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionResult;
use Filament\Actions\ActionTrigger;
use Filament\Actions\ResourceAction;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Item;
use Filament\Forms\FormState;
use Filament\Forms\Items;
use Filament\Infolists\Components\Entry;
use Filament\Realtime;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Subject\DisplaySubject;
use Filament\Schemas\Contracts\RendersDisabledState;
use Filament\Subject\SubjectScope;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Throwable;

/** @internal */
class Tree
{
    /** @var list<ResolvedComponent> */
    public array $entries = [];

    /** @var array<string, list<ResolvedComponent>> */
    protected array $byPath = [];

    /** @var array<string, list<array{ResolvedComponent, string, string}>> */
    private array $identityOwners = [];

    /** @var array<string, list<ResolvedComponent>> */
    private array $children = [];

    /** @var list<array{ResolvedComponent, Context, Context}> */
    private array $deferredSlots = [];

    /** @var array<string, int> */
    private array $maxItemsForProcessingByPath = [];

    protected int $itemCount = 0;

    public function getItemCount(): int
    {
        return $this->itemCount;
    }

    public function checkItemCount(string $path, int $count, int $otherItems): void
    {
        $limit = $this->maxItemsForProcessingByPath[$path];

        if ($count > $limit) {
            $error = $path;
            $message = "The {$path} field may not have more than {$limit} items.";
        } elseif ($count > $this->maxItemsForProcessing - $otherItems) {
            $error = 'state';
            $message = "The form may not have more than {$this->maxItemsForProcessing} items.";
        } else {
            return;
        }

        if ($this->isBrowserInput) {
            throw ValidationException::withMessages([$error => $message]);
        }

        throw new LogicException($message);
    }

    /** @return list<string> */
    public function getCollectionPaths(): array
    {
        return array_keys($this->maxItemsForProcessingByPath);
    }

    public function exceedsMaxItemsForProcessing(FormState $state): bool
    {
        // Actions can write a collection anywhere in the form, including one shared by several fields.
        foreach ($this->maxItemsForProcessingByPath as $path => $limit) {
            $items = $state->get($path);

            if ((is_array($items) || $items instanceof stdClass) && count((array) $items) > $limit && count(Items::fromState($items)) > $limit) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Component | string | Htmlable> | Schema  $components
     * @param  array<string, bool> | null  $templateFields  Scalar paths a preview may reference, including fields omitted from the example.
     */
    public function __construct(
        array | Schema $components,
        Context $context,
        FormState $state,
        protected string $root = '',
        protected bool $isDisabled = false,
        protected int $maxItemsForProcessing = 500,
        protected bool $isBrowserInput = false,
        protected ?SubjectScope $persistenceOwner = null,
        protected ?self $entryFields = null,
        protected ?array $templateFields = null,
        ?string $primaryForm = null,
        protected bool $requiresReadOnly = false,
    ) {
        $schema = Schema::from($components);

        if ($schema->hasLazyLoadingConfiguration()) {
            throw new LogicException('A lazy child schema requires a keyed owner in an ordinary page or form.');
        }

        $container = $entryFields === null ? '' : $context->getContainer();
        $this->collectFields($schema, $context, $container);
        $this->resolve($schema->getComponents(), $schema->scopeContext($context->at($state, $container), $root, $container), $state, $root, $container, [], '');

        // A suffix action can depend on an option expression over a later field.
        foreach ($this->deferredSlots as [$entry, $scope, $bound]) {
            $this->resolveChildren($entry, $scope, $bound, $state);
        }
        $this->deferredSlots = [];

        $keys = [];
        $targets = $root === '' ? new FormTargets($primaryForm) : $context->formTargets;

        foreach ($this->entries as $entry) {
            if ($this->requiresReadOnly && ! $entry->component->allowsAutomaticRefresh()) {
                throw new LogicException('Automatic refreshes require a read-only component subtree.');
            }

            if ($root === '' && $entry->component instanceof Action && $entry->component->shouldValidateParentForm()) {
                throw new LogicException('validateParentForm() requires a writing action inside a form.');
            }

            if ($entry->component instanceof Action) {
                $targets?->collect($entry->component, $root === '' ? null : $root);
            } elseif ($root === '' && $entry->component instanceof Form) {
                $targets->register($entry->key, $entry->component);
            }

            if ($entry->component->getKey() === null || $entry->component->getKey() === '') {
                continue;
            }

            if (isset($keys[$entry->key])) {
                throw new LogicException("More than one component has the key [{$entry->key}]. Give one of them another key.");
            }

            $keys[$entry->key] = true;
        }

        $targets?->validate();
        $context->formTargets = $targets;

        foreach (array_keys($this->byPath) as $path) {
            $parent = $path;

            while (str_contains($parent, '.')) {
                $parent = substr($parent, 0, (int) strrpos($parent, '.'));
                $owners = $this->byPath[$parent] ?? [];

                if ($owners !== []) {
                    foreach ($owners as $entry) {
                        if ($entry->isCollectionField()) {
                            continue 2;
                        }
                    }

                    throw new LogicException("The field paths [{$parent}] and [{$path}] overlap.");
                }
            }
        }
    }

    /**
     * @param  list<Component>  $components
     * @param  list<ResolvedComponent>  $ancestors
     */
    protected function resolve(array $components, Context $context, FormState $state, string $parentKey, string $container, array $ancestors, string $location): void
    {
        $parent = $ancestors === [] ? null : $ancestors[array_key_last($ancestors)];
        $owner = $parent->persistenceOwner ?? $this->persistenceOwner;

        foreach ($components as $index => $component) {
            // Slot visibility belongs to the owner, even when its children have their own state path.
            if ($component instanceof Slot && $parent !== null && ($hidden = $component->getHiddenExpression())) {
                $component = (clone $component)->hidden($hidden->scopedTo($parent->container));
            }

            DisplayItems::validateComponent($component, $this->entryFields !== null);
            $component->validate();
            $component->getUpload()?->validate();

            if (($component instanceof Field || ($this->root !== '' && $component instanceof Form)) && array_any($ancestors, static fn (ResolvedComponent $ancestor): bool => $ancestor->component instanceof Slot && ! $ancestor->component->allowsFields)) {
                throw new LogicException($component instanceof Form
                    ? 'This slot cannot nest a form inside another form.'
                    : 'This slot cannot contain fields bound to the surrounding form.');
            }

            if ($component instanceof Field && $component->getSimpleItem() !== null && $component->getItemIdentity() !== null) {
                throw new LogicException('A simple collection cannot have item identity, which needs items that are arrays.');
            }

            $key = trim($parentKey . '.' . $component->getKey(), '.');
            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');
            $componentLocation = $location . '/' . ($component instanceof Item ? 'item:' . $component->getKey() : $index);
            $entry = new ResolvedComponent($component, $key, $parentKey, $path, $container, $ancestors, $componentLocation, $this->entryFields ?? $this, inDisplayItem: $this->entryFields !== null);
            $isRelationship = $component->getRelationship() !== null;

            if ($isRelationship) {
                foreach ($entry->getStateAncestors() as $ancestor) {
                    if ($ancestor->isAttributeCollection()) {
                        throw new LogicException('A relationship cannot be nested inside a collection stored as an attribute.');
                    }
                }
            }

            // A layout's `subject()` changes its callbacks, not the record that owns a relationship.
            $binding = $isRelationship && $owner !== null ? $context->withSubjectScope($owner) : $context;
            $bound = $component instanceof Form ? $context : $component->bindSubjectContext($binding->at(clone $state, $container), $key . '/' . $componentLocation);
            $entry->subject = ($isRelationship && $component instanceof Field ? $context : $bound)->getSubjectScope();
            $entry->entryScope = $bound->getEntryScope();
            $entry->persistenceOwner = $owner;

            if ($owner !== null && ($isRelationship || ($component instanceof Item && $parent?->component->getRelationship() !== null))) {
                $entry->persistenceOwner = $bound->getSubjectScope();
            }

            $this->entries[] = $entry;
            $this->children[$parent->location ?? ''][] = $entry;

            if ($component instanceof Field) {
                $this->byPath[$path][] = $entry;

                // Different types of field can share a path, where callbacks read the stored items.
                if ($context->collectionFields !== null) {
                    if ($component->getItemSchema() !== null && $component::class === $this->byPath[$path][0]->component::class) {
                        $context->collectionFields[$path] = $component;
                    } else {
                        unset($context->collectionFields[$path]);
                    }
                }
            }

            if ($component instanceof Form) {
                continue;
            }

            // An item key addresses browser state, never a position on the subject.
            if (! $component instanceof Item && ! $component instanceof Field) {
                $bound = $component->scopeChildren($bound);
            }

            if (! $component instanceof Item) {
                // A field owns its slots' keys, but their values live alongside its own.
                $this->resolve($component->getSlots(), $bound, $state, $key, $component instanceof Field ? $container : $path, [...$ancestors, $entry], $entry->location . '/slots');
            }

            // Display rows are built only when rendering, after all previewable fields are known.
            if ($component instanceof HasDisplayItems) {
                continue;
            }

            if ($component instanceof Field && $component->getItemSchema() !== null) {
                $items = Items::normalize($state, $path, $component);

                if (! isset($this->maxItemsForProcessingByPath[$path])) {
                    $this->itemCount += count($items);
                }

                $limit = $component->getMaxItemsForProcessing($entry->context($context, $state));
                $this->maxItemsForProcessingByPath[$path] = min($this->maxItemsForProcessingByPath[$path] ?? $limit, $limit);
                $this->checkItemCount($path, count($items), $this->itemCount - count($items));

                $children = [];
                $identity = $component->getItemIdentity();

                foreach (array_keys($items) as $itemIndex => $item) {
                    if ($identity !== null) {
                        $this->identityOwners["{$path}.{$item}.{$identity}"][] = [$entry, "{$path}.{$item}", $identity];
                    }

                    $child = new Item((string) $item, $component, $itemIndex);

                    if (($relationship = $component->getRelationship($bound->getSubjectType())) !== null) {
                        if ($relationship['mapping'] === null) {
                            throw new LogicException('A relationship requires a parent model.');
                        }
                        $child->subjectBinding($relationship['mapping']->relatedSubject($relationship['name'], $item . '._record', $entry));
                    }
                    $children[] = $child;
                }
                $this->resolve($children, $bound, $state, $key, $path, [...$ancestors, $entry], $entry->location);

                continue;
            }

            if ($component instanceof Slot && $component->needsFieldIndex()) {
                $this->deferredSlots[] = [$entry, $context, $bound];

                continue;
            }

            $this->resolveChildren($entry, $context, $bound, $state);
        }
    }

    private function resolveChildren(ResolvedComponent $entry, Context $context, Context $bound, FormState $state): void
    {
        $component = $entry->component;
        $parent = $entry->ancestors[array_key_last($entry->ancestors)] ?? null;
        $ancestors = [...$entry->ancestors, $entry];
        $path = $entry->path;
        // An opt-in needs the same protected fields during fill, updates and submission.
        $resolve = ! $entry->isServerHidden($context, $state) || ($component instanceof Item && $entry->maySubmitWhenHidden());
        $children = $component->getSchema($resolve ? $entry->context($context, $state, resolvingSchema: true) : null);

        if ($children->hasLazyLoadingConfiguration()) {
            if (! filled($component->getKey()) || $this->entryFields !== null) {
                throw new LogicException('A lazy child schema requires a keyed owner in an ordinary page or form.');
            }

            $entry->lazySchema = $children;
        }
        $entry->schemaLayoutProps = $children->getLayoutProps();
        $childContext = $children->scopeContext($bound, $entry->key . '/' . $entry->location, $path, $component instanceof Item ? $component : null);

        if ($component instanceof Item && $parent !== null) {
            $parent->itemSubjects[$path] = $entry->subject = $childContext->getSubjectScope();
            $entry->entryScope = $childContext->getEntryScope();

            if ($entry->entryScope !== null) {
                $parent->itemEntryScopes[$path] = $entry->entryScope;
            }

            $this->resolve($component->getSlots(), $childContext, $state, $entry->key, $path, $ancestors, $entry->location . '/slots');
        }

        $this->collectFields($children, $childContext, $path);
        $this->resolve($children->getComponents(), $childContext, $state, $entry->key, $path, $ancestors, $entry->location);
    }

    /** Lets a schema or visibility callback read a collection that comes after it. */
    private function collectFields(Schema $schema, Context $context, string $container): void
    {
        $fields = $context->collectionFields;

        if ($fields === null) {
            return;
        }

        foreach ($schema->getComponents() as $component) {
            // A nested form has its own state.
            if ($component instanceof Form) {
                continue;
            }

            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');

            if (! $component instanceof Field) {
                $this->collectFields($component->getSchema(), $context, $path);
            } elseif (! isset($this->byPath[$path]) && ! isset($fields[$path]) && $component->getItemSchema() !== null) {
                $fields[$path] = $component;
            }
        }
    }

    /** @return list<ResolvedComponent> */
    public function fields(): array
    {
        return array_values(array_filter($this->entries, static fn (ResolvedComponent $entry): bool => $entry->component instanceof Field));
    }

    public function stateForComparison(FormState $state): FormState
    {
        if ($this->persistenceOwner !== null || $this->maxItemsForProcessingByPath === []) {
            return $state;
        }

        // Strip browser keys from the inside out, while nested paths still address their original rows.
        $values = clone $state;

        foreach (array_reverse($this->getCollectionPaths()) as $path) {
            $values->set($path, array_values(Items::keyed($values->get($path))));
        }

        return $values;
    }

    /** @return iterable<ResolvedComponent> */
    public function fieldsForComparison(): iterable
    {
        foreach ($this->fields() as $entry) {
            // Manual lists have no trusted row identity. Compare the list once, never its children by position.
            if ($this->persistenceOwner === null && array_any($entry->getStateAncestors(), static fn (ResolvedComponent $ancestor): bool => $ancestor->component instanceof Item)) {
                continue;
            }

            yield $entry;
        }
    }

    /** @return iterable<ResolvedComponent> */
    public function fieldsForFill(): iterable
    {
        foreach ($this->byPath as $entries) {
            if ($this->persistenceOwner === null || count($entries) === 1) {
                yield $entries[0];

                continue;
            }

            // A plain repeater sharing a relationship's path cannot supply its rows, selectors or child records.
            yield array_find($entries, static fn (ResolvedComponent $entry): bool => ! $entry->isAttributeCollection()
                && ! array_any($entry->getStateAncestors(), static fn (ResolvedComponent $ancestor): bool => $ancestor->isAttributeCollection())) ?? $entries[0];
        }
    }

    public function find(string $key): ?ResolvedComponent
    {
        foreach ($this->entries as $entry) {
            if ($entry->component->getKey() !== null && $entry->component->getKey() !== '' && $entry->key === $key) {
                return $entry;
            }
        }

        return null;
    }

    public function survivingOwner(ResolvedComponent $component): ?ResolvedComponent
    {
        // A method can remove its own row or disappear from a dynamic schema.
        foreach ([$component, ...array_reverse($component->ancestors)] as $owner) {
            $entry = filled($owner->component->getKey())
                ? $this->find($owner->key)
                : array_find($this->entries, static fn (ResolvedComponent $entry): bool => $entry->key === $owner->key
                    && $entry->container === $owner->container
                    && $entry->component === $owner->component);

            if ($entry !== null) {
                return $entry;
            }
        }

        return null;
    }

    public function formFor(string $key): ?ResolvedComponent
    {
        $form = null;

        foreach ($this->entries as $entry) {
            if ($entry->key === $key && filled($entry->component->getKey())) {
                return $entry->component instanceof Form ? $entry : null;
            }

            if ($entry->component instanceof Form && str_starts_with($key, $entry->key . '.') && ($form === null || strlen($entry->key) > strlen($form->key))) {
                $form = $entry;
            }
        }

        return $form;
    }

    /**
     * @param  array{component: string, method: string, arguments: array<string, mixed>}  $request
     * @return array{result: mixed, outcome?: string, replacement?: array{action: string, arguments?: object}}
     */
    public function callComponent(Context $context, FormState $state, array $request, bool $readOnly = false): array
    {
        $entry = $this->find($request['component']);
        $method = $entry?->component->getMethods()[$request['method']] ?? null;

        if ($entry === null || $method === null) {
            abort(404);
        }

        if ($entry->isHidden($context, $state)) {
            if (
                $entry->component instanceof ResourceAction &&
                $entry->component->requiresExistingRecord() &&
                $request['method'] === 'action' &&
                $method->isWriting() &&
                $entry->context($context, $state)->getSubject() === null
            ) {
                return ['result' => null, 'outcome' => 'failure', 'message' => 'This record is no longer available.'];
            }

            abort(404);
        }

        abort_if($readOnly && ! $method->isReading(), 403, 'A reading request cannot run a writing method.');
        abort_if(! $method->isReading() && $entry->isDisabled($context, $state), 403, 'This component is disabled.');

        $here = $entry->context($context, $state);

        if ($method->isWriting()) {
            $here = $here->writingSubjects();
        }

        try {
            return ActionResult::response($method->call($here, $request['arguments'], $entry->component));
        } catch (ActionInterrupted $interruption) {
            return ['result' => null, ...$interruption->response($here->request)];
        }
    }

    public function hasEntryField(string $path): bool
    {
        if ($this->templateFields !== null) {
            if (! isset($this->templateFields[$path])) {
                throw new LogicException('A local preview needs a matching field in the item template.');
            }

            return true;
        }

        return isset($this->byPath[$path]) && ! isset($this->maxItemsForProcessingByPath[$path]);
    }

    /** @return list<string> */
    public function getEntryItemKeys(Context $context, string $path): array
    {
        foreach ($this->byPath[$path] ?? [] as $entry) {
            if ($entry->isCollectionField() && ! $entry->isServerHidden($context, $context->state)) {
                $keys = [];

                foreach ($this->children[$entry->location] ?? [] as $child) {
                    if ($child->component instanceof Item) {
                        $keys[] = (string) $child->component->getKey();
                    }
                }

                return $keys;
            }
        }

        return [];
    }

    public function hasDisplayItems(): bool
    {
        return array_any($this->entries, fn ($entry) => $entry->component instanceof HasDisplayItems);
    }

    public function expressionValue(Context $context, FormState $state, string $path): mixed
    {
        // A display item's selectors must not affect the source fields' visibility.
        $context = $context->withoutItem();

        foreach ($this->byPath[$path] ?? [] as $entry) {
            if (! $entry->isServerHidden($context, $state)) {
                /** @var Field $field */
                $field = $entry->component;

                return $field->getItemSchema() === null ? $state->get($path) : array_map(strval(...), array_keys(Items::keyed($state->get($path))));
            }
        }

        foreach ($this->identityOwners[$path] ?? [] as [$owner, $itemPath, $identity]) {
            if (! $owner->isServerHidden($context, $state)) {
                $item = $state->get($itemPath);

                return is_array($item) ? ($item[$identity] ?? null) : null;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function flat(Context $context, FormState $state, bool $includeHidden = false): array
    {
        $values = [];

        foreach ($this->fields() as $entry) {
            if (! $includeHidden && $entry->isServerHidden($context, $state)) {
                continue;
            }

            /** @var Field $field */
            $field = $entry->component;
            $values[$entry->path] = $field->getItemSchema() === null ? $state->get($entry->path) : array_map(strval(...), array_keys(Items::keyed($state->get($entry->path))));

            if (($identity = $field->getItemIdentity()) !== null) {
                foreach (Items::keyed($state->get($entry->path)) as $itemKey => $item) {
                    $values[$entry->path . '.' . $itemKey . '.' . $identity] = $item[$identity] ?? null;
                }
            }
        }

        return $values;
    }

    private function planDisplayReads(ResolvedComponent $entry, Context $context, FormState $state, DisplaySubject $source): void
    {
        if ($entry->subject?->instance !== $source || $entry->component->hasLazyLoadingConfiguration() || $entry->displayHidden !== null) {
            return;
        }

        $entry->displayHidden = $entry->isServerHidden($context, $state);

        if ($entry->displayHidden) {
            return;
        }

        if ($entry->component instanceof Entry) {
            $entry->displayPaths = $entry->component->displayAttributes($entry->context($context, $state));
            $source->request($entry->displayPaths);
        }

        if ($entry->lazySchema === null) {
            foreach ($this->children[$entry->location] ?? [] as $child) {
                $this->planDisplayReads($child, $context, $state, $source);
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $formFill
     * @param  array<string, mixed>  $parentProps
     * @return list<array<string, mixed>>
     */
    public function render(Context $context, FormState $state, ?ResolvedComponent $parent = null, array $formFill = [], array $parentProps = []): array
    {
        $nodes = [];
        $children = $this->children[$parent->location ?? ''] ?? [];

        foreach ($children as $entry) {
            if (($source = $entry->subject?->instance) instanceof DisplaySubject) {
                $this->planDisplayReads($entry, $context, $state, $source);
            }
        }

        foreach ($children as $entry) {
            if ($entry->component instanceof Item) {
                $components = array_filter($this->children[$entry->location] ?? [], static fn (ResolvedComponent $child): bool => ! $child->component instanceof Slot);
                $parent?->component->validateItemSchema(count($components), $parentProps);
            }

            $nodes[] = $this->renderNode($entry, $context, $state, $formFill);
        }

        return $nodes;
    }

    /** @return array{channel: string, scope: string} | null */
    public function realtimeSubscription(ResolvedComponent $entry, Context $here): ?array
    {
        if (! $entry->component->hasRealtimeConfiguration()) {
            return null;
        }

        if (! filled($entry->component->getKey()) || $this->root !== '' || $here->getAncestorDrafts() !== []
            || ! array_all($entry->ancestors, static fn (ResolvedComponent $parent): bool => $parent->component->allowsAutomaticRefresh())
            || ! $this->isReadOnly($entry)) {
            throw new LogicException('Real-time updates require a keyed, read-only page component.');
        }

        return $entry->component->isRealtime($here) ? app(Realtime::class)->subscription($here, $entry->component, $entry->key) : null;
    }

    protected function isReadOnly(ResolvedComponent $entry): bool
    {
        return $entry->component->allowsAutomaticRefresh()
            && array_all($this->children[$entry->location] ?? [], fn (ResolvedComponent $child): bool => $this->isReadOnly($child));
    }

    public function pollingInterval(ResolvedComponent $entry, Context $here): ?int
    {
        if (! $entry->component->hasPollingConfiguration()) {
            return null;
        }

        if (! filled($entry->component->getKey()) || ! $this->isReadOnly($entry)) {
            throw new LogicException('Polling requires a keyed, read-only component.');
        }

        return $entry->component->getPollingMilliseconds($here);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    public function refresh(string $key, Context $context, FormState $state, array $arguments = []): array
    {
        if (array_key_exists('components', $arguments)) {
            $validated = Validator::make($arguments, [
                'components' => ['required', 'array', 'list', 'min:1', 'max:50'],
                'components.*' => ['required', 'string', 'distinct:strict'],
            ])->validate();
            /** @var list<string> $components */
            $components = $validated['components'];
            abort_unless($components[0] === $key && array_all($components, static fn (string $component): bool => strlen($component) <= 1024), 422);

            return array_map(function (string $component) use ($context, $state): array {
                try {
                    return ['component' => $component, 'status' => 200, 'result' => $this->refresh($component, $context, $state)];
                } catch (Throwable $exception) {
                    report($exception);
                    $status = app(ExceptionHandler::class)->render($context->request, $exception)->getStatusCode();

                    return ['component' => $component, 'status' => $status, 'result' => null];
                }
            }, $components);
        }

        $entry = $this->find($key) ?? abort(404);
        abort_if($entry->isHidden($context, $state), 404);
        abort_unless($entry->component->hasPollingConfiguration(), 404);

        return $this->renderNode($entry, $context, $state, loaded: true);
    }

    /** @return array<string, mixed> */
    public function load(string $key, Context $context, FormState $state): array
    {
        $entry = $this->find($key) ?? abort(404);
        abort_if($entry->isHidden($context, $state), 404);
        $here = $entry->context($context, $state);
        abort_unless($entry->component->isLazyLoaded($here) || $entry->lazySchema?->isLazyLoaded($here), 404);

        return $this->renderNode($entry, $context, $state, loaded: true);
    }

    /**
     * @param  array<string, list<string>>  $formFill
     * @param  array{channel: string, scope: string} | null  $updates
     * @return array<string, mixed>
     */
    public function renderNode(ResolvedComponent $entry, Context $context, FormState $state, array $formFill = [], ?array $updates = null, bool $loaded = false): array
    {
        $component = $entry->component;
        $node = ['type' => $component->getType()];

        if ($component->getKey() !== null && $component->getKey() !== '') {
            $node['key'] = $entry->key;
        }

        $hidden = $entry->displayHidden ?? $entry->isServerHidden($context, $state);
        $entry->displayHidden = null;

        if ($hidden) {
            return [...$node, 'hidden' => true, 'props' => (object) []];
        }

        $here = $entry->context($context, $state);

        if ($hidden = $component->getHiddenExpression()) {
            $node['hiddenWhen'] = $hidden->toArray($entry->container);
        }

        if (($span = $component->getColumnSpan()) !== []) {
            $node['columnSpan'] = $span;
        }

        $node += $component->getGrowthProps($here);

        if ($component->hasLazyLoadingConfiguration() && (! isset($node['key']) || ! $this->isReadOnly($entry))) {
            throw new LogicException('Lazy loading requires a keyed, read-only component.');
        }

        if (! $loaded && $updates === null) {
            if ($component->isLazyLoaded($here)) {
                $node['lazyLoaded'] = ['target' => 'component'];

                if (($placeholder = $component->getLazyLoadingPlaceholder($here)) !== null) {
                    $node['lazyLoaded']['placeholder'] = $placeholder instanceof View ? $placeholder->render() : $placeholder->toHtml();
                }

                return [...$node, 'props' => (object) []];
            }

            if ($entry->lazySchema?->isLazyLoaded($here)) {
                $node['lazyLoaded'] = ['target' => 'schema'];

                if (($placeholder = $entry->lazySchema->getLoadingPlaceholder($here)) !== null) {
                    $node['lazyLoaded']['placeholder'] = $placeholder instanceof View ? $placeholder->render() : $placeholder->toHtml();
                }

                foreach ($this->fields() as $field) {
                    if (in_array($entry, $field->lazyAncestors(), true) && ! $field->isServerHidden($context, $state)) {
                        $node['lazyLoaded']['fields'][] = $field->path;
                    }
                }
            }
        }

        if (! isset($node['lazyLoaded'])) {
            if ($component->hasPollingConfiguration() && ($interval = $this->pollingInterval($entry, $here)) !== null) {
                $node['pollingInterval'] = $interval;
            }

            if (! $component instanceof Form && $component->hasRealtimeConfiguration() && ! $entry->isHidden($context, $state) && ($updates ??= $this->realtimeSubscription($entry, $here))) {
                $node['realtime'] = $updates;
            }
        }

        if ($component instanceof Form) {
            return [...$node, ...$component->render($context, $entry->key, $this->isDisabled || $entry->isDisabled($context, $state), $formFill[$entry->key] ?? [])];
        }

        if ($component instanceof Item) {
            $here = $here->inside((string) $component->getKey())->withItem((string) $component->getKey(), $component->getIndex());
        }

        if ($component instanceof Entry && ($source = $entry->subject?->instance) instanceof DisplaySubject) {
            $paths = $entry->displayPaths === false ? $component->displayAttributes($here) : $entry->displayPaths;
            $entry->displayPaths = false;
            $here = $here->withSubjectScope(new SubjectScope(null, $paths === [] ? [] : $source->read($paths), $entry->subject->parent));
        }

        if ($component instanceof HasDisplayItems) {
            $display = $component->getDisplayItems($here);
            $itemType = $component->getItemType();
        }

        $props = $display->props ?? $component->getProps($here);
        $expressions = $here->getExpressions();

        if (isset($display->previewPath) && ($this->entryFields ?? $this)->templateFields !== null) {
            $node['itemsFrom'] = $display->previewPath;
        }

        if ($component instanceof Field) {
            $props['name'] = $entry->path;

            if (($identity = $component->getItemIdentity()) !== null) {
                $props['itemIdentity'] = $identity;
            }
        }

        if ($component instanceof RendersDisabledState) {
            $props['disabled'] = $this->isDisabled || $entry->isDisabled($context, $state);

            if ($this->isDisabled || $entry->isServerDisabled($context, $state)) {
                if ($component instanceof Field) {
                    $props['live'] = null;
                }
            } else {
                $disabled = [];

                foreach ([...$entry->ancestors, $entry] as $ancestor) {
                    if ($expression = $ancestor->component->getDisabledExpression()) {
                        $disabled[] = $expression->toArray($ancestor->container);
                    }
                }

                if ($disabled !== []) {
                    $expressions['disabled'] = count($disabled) === 1 ? $disabled[0] : ['any' => $disabled];
                }
            }
        }

        if (($attributes = $component->getExtraAttributes($here)) !== []) {
            $props['extraAttributes'] = $attributes;
        }

        $node['props'] = (object) $props;

        if (($surfaces = $component->renderSurfaces($here)) !== []) {
            $node['surfaces'] = (object) $surfaces;
        }

        if ($expressions !== []) {
            $node['expressions'] = (object) $expressions;
        }

        $node += $entry->schemaLayoutProps;

        if (isset($node['lazyLoaded'])) {
            $children = [];

            foreach ($this->children[$entry->location] ?? [] as $child) {
                if ($child->component instanceof Slot) {
                    $children[] = $this->renderNode($child, $context, $state, $formFill);
                }
            }
        } else {
            $children = $this->render($context, $state, $entry, $formFill, $props);
        }

        if (isset($display, $itemType)) {
            if ($display->columns !== []) {
                $node['schemaLayout'] = ['columns' => $display->columns];
            }

            $owner = isset($node['key']) ? "key:{$entry->key}" : "location:{$entry->location}";
            $requiresReadOnly = $this->requiresReadOnly || array_any(
                [...$entry->ancestors, $entry],
                static fn (ResolvedComponent $ancestor): bool => $ancestor->component->hasPollingConfiguration() || $ancestor->component->hasRealtimeConfiguration() || $ancestor->component->hasLazyLoadingConfiguration(),
            );

            foreach (array_keys($display->items) as $index => $itemKey) {
                $key = ltrim($entry->key . '.display-' . hash('sha256', $owner . "\0" . $itemKey), '.');
                $itemContext = $display->itemContext($here, (string) $itemKey, $index);
                $schema = $component->getSchema($itemContext->inside(''), ['state' => $display->items]);
                $component->validateItemSchema(count($schema->getComponents()), $props);
                $contents = new self($schema, $itemContext, $itemContext->state, $key, entryFields: $this->entryFields ?? $this, requiresReadOnly: $requiresReadOnly)->render($itemContext, $itemContext->state);
                $children[] = [
                    'type' => $itemType,
                    'key' => $key,
                    'props' => (object) [],
                    ...$schema->getLayoutProps(),
                    ...($contents === [] ? [] : ['schema' => $contents]),
                ];
            }
        }

        if ($children !== []) {
            $node['schema'] = $children;
        }

        return $node;
    }
}
