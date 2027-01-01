<?php

namespace Filament\Schemas;

use Filament\Actions\Action;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionRecords;
use Filament\Actions\ActionResult;
use Filament\Actions\BulkAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\RecordAction;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Item;
use Filament\Forms\FormState;
use Filament\Forms\Items;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Localization;
use Filament\Realtime;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\Contracts\RendersDisabledState;
use Filament\Subject\DisplaySubject;
use Filament\Subject\SubjectScope;
use Filament\Tables\Table;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Throwable;

/** @internal */
class Tree
{
    private readonly bool $protectsEditorsByDefault;

    private readonly bool $isViewing;

    /** @var list<ResolvedComponent> */
    public array $entries = [];

    /** @var array<string, list<ResolvedComponent>> */
    protected array $byPath = [];

    /** @var array<string, list<array{ResolvedComponent, string, string}>> */
    private array $identityOwners = [];

    /** @var array<string, list<ResolvedComponent>> */
    private array $children = [];

    /** @var array<string, ActionRecords | null> */
    private array $tableActionRecords = [];

    /** @var list<array{ResolvedComponent, Context, Context}> */
    private array $deferredSlots = [];

    /** @var array<string, int> */
    private array $maxItemsForProcessingByPath = [];

    protected int $itemCount = 0;

    public LogicException | ValidationException | null $itemLimitError = null;

    public function getItemCount(): int
    {
        return $this->itemCount;
    }

    public function checkItemCount(string $path, int $count, int $otherItems): void
    {
        $limit = $this->maxItemsForProcessingByPath[$path];

        if ($count > $limit) {
            if (! $this->isBrowserInput) {
                throw new LogicException("The {$path} field may not have more than {$limit} items.");
            }

            throw ValidationException::withMessages([$path => Localization::get('filament-forms::validation.items.max', ['attribute' => $path, 'max' => $limit])]);
        }

        if ($count > $this->maxItemsForProcessing - $otherItems) {
            if (! $this->isBrowserInput) {
                throw new LogicException("The form may not have more than {$this->maxItemsForProcessing} items.");
            }

            throw ValidationException::withMessages(['state' => Localization::get('filament-forms::validation.form.max_items', ['max' => $this->maxItemsForProcessing])]);
        }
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
     * @param  array<string, bool> | null  $filledCollections  Whether each value came from a collection, or `null` outside a fill.
     * @param  array<string, int>  $fixedItemCounts
     */
    public function __construct(
        array | Schema $components,
        Context $context,
        FormState $state,
        protected string $root = '',
        public bool $isDisabled = false,
        protected int $maxItemsForProcessing = 500,
        protected bool $isBrowserInput = false,
        protected ?SubjectScope $persistenceOwner = null,
        protected ?self $entryFields = null,
        protected ?array $templateFields = null,
        ?string $primaryForm = null,
        protected bool $requiresReadOnly = false,
        protected bool $direct = false,
        ?ResolvedComponent $parent = null,
        private ?array $filledCollections = null,
        private array $fixedItemCounts = [],
    ) {
        // A dynamic select may become a repeater before we reach the fixed rows that determined its type.
        $this->itemCount = array_sum($fixedItemCounts);
        $schema = Schema::from($components);

        if ($schema->hasLazyLoadingConfiguration()) {
            throw new LogicException('A lazy child schema requires a keyed owner in an ordinary page or form.');
        }

        $this->protectsEditorsByDefault = $schema->protectsEditorsByDefault;
        $container = $parent->path ?? ($entryFields === null ? '' : $context->getContainer());
        $this->isDisabled = $parent->tree->isDisabled ?? $isDisabled;
        $formKey = $parent->tree->root ?? $root;
        $this->collectFields($schema, $context, $container);
        $scope = $schema->scopeContext($context->at($state, $container), $root, $container);
        $this->isViewing = $scope->getSubjectScope()?->display !== null || ($parent->tree->isViewing ?? false);
        $this->resolve($schema->getComponents(), $scope, $state, $root, $container, $parent === null ? [] : [...$parent->ancestors, $parent], $parent->location ?? '');

        // A suffix action can depend on an option expression over a later field.
        foreach ($this->deferredSlots as [$entry, $scope, $bound]) {
            $this->resolveChildren($entry, $scope, $bound, $state);
        }
        $this->deferredSlots = [];

        $keys = [];
        $targets = $root === '' ? new FormTargets($primaryForm, protectsEditorsByDefault: $this->protectsEditorsByDefault) : $context->formTargets;

        foreach ($this->entries as $entry) {
            if ($this->direct) {
                if ($entry->lazySchema !== null || $entry->component->hasLazyLoadingConfiguration() || ($entry->component instanceof Entry && $entry->component->hasLazyLoadedStateConfiguration())) {
                    throw new LogicException('Lazy loading requires an ordinary form.');
                }

                Form::validateDirectComponent($entry->component, $entry->key);
            }

            if ($this->requiresReadOnly && ! $entry->component->allowsAutomaticRefresh()) {
                throw new LogicException('Automatic refreshes require a read-only component subtree.');
            }

            if ($formKey === '' && $entry->component instanceof Action && $entry->component->shouldValidateParentForm()) {
                throw new LogicException('validateParentForm() requires a writing action inside a form.');
            }

            if ($entry->component instanceof Action) {
                $targets?->collect($entry->component, $formKey === '' ? null : $formKey);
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
            if ($component instanceof Action && $component->isWriting() && ($context->isReadOnlyRelationship || $parent?->isInReadOnlyRelationship())) {
                continue;
            }

            if (($component instanceof BulkAction || $component instanceof ExportBulkAction) && array_any($ancestors, static fn (ResolvedComponent $entry): bool => $entry->component instanceof Table && $entry->component->allowsDuplicates($context))) {
                continue;
            }

            if ($component instanceof RecordAction) {
                $component = $component->copyForConfiguration();
            }

            // Slot visibility belongs to the owner, even when its children have their own state path.
            if ($component instanceof Slot && $parent !== null && ($hidden = $component->getHiddenExpression())) {
                $component = (clone $component)->hidden($hidden->scopedTo($parent->container));
            }

            if ($this->protectsEditorsByDefault && $component instanceof Form) {
                $component = $component->withDefaultConflictProtection();
            }

            DisplayItems::validateComponent($component, $this->entryFields !== null);
            $component->validate();
            $component->getUpload()?->validate();

            if ($component instanceof Form && $this->isViewing && ! $component->isDisplayForm()) {
                throw new LogicException('Provide fields or entries in the view schema instead of a separate form.');
            }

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
            $entry = new ResolvedComponent($component, $key, $parentKey, $path, $container, $ancestors, $componentLocation, $this->entryFields ?? $parent->tree ?? $this, inDisplayItem: $this->entryFields !== null);
            $relationship = $component->getRelationship()['name'] ?? null;
            $isRelationship = $relationship !== null;

            if ($isRelationship) {
                foreach ($entry->getStateAncestors() as $ancestor) {
                    if ($ancestor->isAttributeCollection()) {
                        throw new LogicException('A relationship cannot be nested inside a collection stored as an attribute.');
                    }
                }
            }

            // A layout's `subject()` changes its callbacks, not the record that owns a relationship.
            $binding = $isRelationship && $owner !== null ? $context->withSubjectScope($owner) : $context;
            $display = $isRelationship ? $binding->getSubjectScope()?->display : null;

            if ($display !== null && ($binding->getSubject() !== $display->getRecord() || ! $display->canViewRelationship($relationship))) {
                continue;
            }

            if ($entry->isRecordAction()) {
                $binding = $context->withResolvedComponent($entry);
            }

            $address = $key . '/' . $componentLocation;
            $binding = $component instanceof Form ? $context : $binding->at(clone $state, $container);

            if ($component instanceof RecordAction) {
                $table = array_find(array_reverse($ancestors), static fn (ResolvedComponent $entry): bool => $entry->component instanceof Table);

                if ($table?->component instanceof Table) {
                    // Each row has its own tree. Evaluate the source once on the tree that owns the table.
                    $records = $table->tree->tableActionRecords[$table->location] ??= $table->component->getActionRecords($table->context($context, $state));

                    if ($component->bindDefaults($binding, $records, $address, $table->component->getTableRelationship())) {
                        $records?->resource?->configureActionUrl($component);
                    }
                } elseif (($page = $context->getResourcePage()) !== null) {
                    $page->configureAction($component, $binding, $address, isHeader: str_starts_with($key, 'headerActions.'));
                } else {
                    $component->bindDefaults($binding, null, $address);
                }
            }

            $bound = $component instanceof Form
                ? $context
                : $component->bindSubjectContext($binding, $address);

            if ($display !== null && ! $component instanceof Field) {
                if ($bound->getSubject() === null || ($scope = $bound->getSubjectScope()) === null) {
                    continue;
                }

                $scope->display = $display;
                $bound = $bound->withSubjectPath($relationship);
            }

            $entry->subject = ($isRelationship && $component instanceof Field ? $context : $bound)->getSubjectScope();
            $entry->entryScope = $bound->getEntryScope();
            $entry->persistenceOwner = $owner;

            if ($owner !== null && ($isRelationship || ($component instanceof Item && $parent?->component->getRelationship() !== null))) {
                $entry->persistenceOwner = $bound->getSubjectScope();
            }

            $this->entries[] = $entry;
            $this->children[$parent->location ?? ''][] = $entry;

            if ($component instanceof Field) {
                $first = $this->byPath[$path][0]->component ?? null;

                if ($first instanceof Field && ($first->hasDerivedState() || $component->hasDerivedState())) {
                    throw new LogicException("The derived field at [{$path}] needs its own state path.");
                }

                if ($component->hasDerivedState() && $entry->isCollectionField()) {
                    throw new LogicException('Use `deriveUsing()` on fields inside an item, not on the collection.');
                }

                if ($first instanceof Field && $first->getBrowserStateFormat() !== $component->getBrowserStateFormat()) {
                    throw new LogicException("The fields at [{$path}] use different browser state formats. Give them separate state paths.");
                }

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
                // A multiple select's values aren't row keys. The form must first re-read the original input.
                $items = ($this->filledCollections[$path] ?? true) ? Items::normalize($state, $path, $component) : [];

                if (! isset($this->maxItemsForProcessingByPath[$path])) {
                    $this->itemCount += count($items) - ($this->fixedItemCounts[$path] ?? 0);
                }

                $limit = $component->getMaxItemsForProcessing($entry->context($context, $state));
                $this->maxItemsForProcessingByPath[$path] = min($this->maxItemsForProcessingByPath[$path] ?? $limit, $limit);

                try {
                    $this->checkItemCount($path, count($items), $this->itemCount - count($items));
                } catch (LogicException | ValidationException $exception) {
                    if ($this->filledCollections === null || ! $entry->isFromDynamicSchema()) {
                        throw $exception;
                    }

                    // A sibling may still replace this repeater. Never resolve excess rows in the meantime.
                    $this->itemLimitError ??= $exception;

                    continue;
                }

                $children = [];
                $identity = $component->getItemIdentity();

                foreach (array_keys($items) as $itemIndex => $item) {
                    if ($identity !== null) {
                        $this->identityOwners["{$path}.{$item}.{$identity}"][] = [$entry, "{$path}.{$item}", $identity];
                    }

                    $child = new Item((string) $item, $component, $itemIndex);

                    if ($display !== null) {
                        $child->subject($display->items[$path][$item] ?? null);
                    } elseif (($relationship = $component->getRelationship($bound->getSubjectType())) !== null) {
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
        $reads = PageStateReads::of($context->request);
        $reads->enter();

        try {
            // An opt-in needs the same protected fields during fill, updates and submission.
            $resolve = ! $entry->isServerHidden($context, $state) || ($component instanceof Item && $entry->maySubmitWhenHidden());
            $children = $component->getSchema($resolve ? $entry->context($context, $state, resolvingSchema: true) : null);
        } finally {
            $entry->pageStateReads = $reads->leave();
        }

        if ($children->hasLazyLoadingConfiguration()) {
            if (! filled($component->getKey()) || $this->entryFields !== null) {
                throw new LogicException('A lazy child schema requires a keyed owner in an ordinary page or form.');
            }

            $entry->lazySchema = $children;
        }

        // Discovery can run before later fields have been filled, or for hidden branches.
        if ($children->hasLayout()) {
            $entry->layoutSchema = $children;
        }

        $childPath = $component instanceof Item ? rtrim($path . '.' . $component->getItemDataPath(), '.') : $path;
        $childContext = $entry->isRecordAction()
            ? $bound
            : $children->scopeContext($bound, $entry->key . '/' . $entry->location, $childPath, $component instanceof Item ? $component : null);

        if ($component instanceof Item && $parent !== null) {
            $parent->itemSubjects[$path] = $entry->subject = $childContext->getSubjectScope();
            $entry->entryScope = $childContext->getEntryScope();

            if ($entry->entryScope !== null) {
                $parent->itemEntryScopes[$path] = $entry->entryScope;
            }

            $this->resolve($component->getSlots(), $childContext, $state, $entry->key, $path, $ancestors, $entry->location . '/slots');
        }

        $this->collectFields($children, $childContext, $childPath);
        $this->resolve($children->getComponents(), $childContext, $state, $children->usesPageKeys ? '' : $entry->key, $childPath, $ancestors, $entry->location);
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
    public function childrenOf(ResolvedComponent $parent): array
    {
        return $this->children[$parent->location] ?? [];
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
    public function fieldsForFill(bool $preferCollections = false): iterable
    {
        foreach ($this->byPath as $path => $entries) {
            // A helper can share the browser's item keys, but only the collection can fill their children.
            if ($preferCollections && count($entries) > 1 && isset($this->maxItemsForProcessingByPath[$path])) {
                $entries = array_values(array_filter($entries, static fn (ResolvedComponent $entry): bool => $entry->isCollectionField()));
            }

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

    /** Finds the only action with this full key or, failing that, this local key. */
    public function findAction(string $name): ?ResolvedComponent
    {
        $entry = $this->find($name);

        if ($entry !== null) {
            return $entry->component instanceof Action ? $entry : null;
        }

        $matches = array_filter($this->entries, static fn (ResolvedComponent $entry): bool => $entry->component instanceof Action && $entry->component->getKey() === $name);

        return count($matches) === 1 ? reset($matches) : null;
    }

    public function findMethodOwner(string $key, Context $context, FormState $state): ?ResolvedComponent
    {
        $entry = $this->find($key);
        $table = $context->wireRequest->table ?? null;

        if ($entry !== null || ! $table instanceof stdClass || ! is_string($table->component ?? null) || ! is_string($table->key ?? null)) {
            return $entry;
        }

        $owner = $this->find($table->component);
        $root = $table->component . '.recordActions-' . bin2hex($table->key);

        if (! $owner?->component instanceof Table || ! str_starts_with($key, $root . '.') || $owner->isHidden($context, $state) || ! $owner->component->getRowActions()) {
            return null;
        }

        // Resolve the row only for dispatch. It may no longer exist when the form renders after the action.
        $here = $owner->context($context, $state);
        $selection = json_decode(json_encode($table, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        [$record, $actions] = is_array($selection) ? $owner->component->resolveRow($here, $selection) : [null, []];

        if ($record === null && (($context->wireRequest->method ?? null) !== 'actionResult' || $owner->component->getResourceSlug() === null || $owner->component->allowsDuplicates($here))) {
            return null;
        }

        $here = $here->withSubjectScope(new SubjectScope($record === null ? null : $record::class, $record, $here->getSubjectScope()));
        $entry = new self($actions, $here, $state, $root, parent: $owner)->find($key);

        if ($record === null && (! $entry?->component instanceof RecordAction || ! $entry->component->hasResultAuthorization() || ($entry->component->getRegistration()[0] ?? null) !== $owner->component->getResourceSlug())) {
            return null;
        }

        return $entry;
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
        $entry = $this->findMethodOwner($request['component'], $context, $state);
        $method = $entry?->component->getMethods()[$request['method']] ?? null;

        if ($entry === null || $method === null) {
            abort(404);
        }

        if ($entry->isHidden($context, $state)) {
            if (
                $entry->component instanceof RecordAction &&
                $entry->component->requiresExistingRecord() &&
                $request['method'] === 'action' &&
                $method->isWriting() &&
                $entry->context($context, $state)->getSubject() === null
            ) {
                return ['result' => null, 'outcome' => 'failure', 'message' => Localization::get('filament-actions::action.errors.record_unavailable')];
            }

            abort(404);
        }

        abort_if(! $method->isReading() && ($readOnly || $context->isReadOnlyRelationship || $entry->isInReadOnlyRelationship()), 403, Localization::get('filament-schemas::errors.read_only'));
        abort_if((! $method->isReading() || $entry->isRecordAction()) && $entry->isDisabled($context, $state), 403, Localization::get('filament-schemas::errors.disabled'));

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
        return array_any($this->entries, fn ($entry): bool => $entry->component instanceof HasDisplayItems);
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
        if ($entry->subject?->getDisplaySubject() !== $source || $entry->component->hasLazyLoadingConfiguration() || $entry->displayHidden !== null) {
            return;
        }

        $reads = PageStateReads::of($context->request);
        $reads->enter();

        try {
            $entry->displayHidden = $entry->isServerHidden($context, $state);
        } finally {
            $entry->pageStateReads = array_values(array_unique([...$entry->pageStateReads, ...$reads->leave()]));
        }

        if ($entry->displayHidden) {
            return;
        }

        if ($entry->component instanceof Entry) {
            $here = $entry->context($context, $state);

            if ($entry->component->hasLazyLoadedStateConfiguration() && $entry->component->hasDynamicLazyLoadedStateMetadata()) {
                $entry->displayPaths = $entry->component->getRequiredAttributes($here) ?? [];
                $source->request($entry->displayPaths);

                return;
            }

            if ($entry->stateDeferred = $entry->component->isStateLazyLoaded($here)) {
                return;
            }

            $entry->displayPaths = $entry->component->displayAttributes($here);

            if ($entry->displayPaths !== null || $entry->subject->instance === $source) {
                $source->request($entry->displayPaths);
            }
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
            if (($source = $entry->subject?->getDisplaySubject()) !== null) {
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

    /**
     * @param  array<string, list<string>>  $formFill
     * @return list<array<string, mixed>>
     */
    private function renderSlots(ResolvedComponent $entry, Context $context, FormState $state, array $formFill): array
    {
        $slots = [];

        foreach ($this->children[$entry->location] ?? [] as $child) {
            if ($child->component instanceof Slot) {
                $slots[] = $this->renderNode($child, $context, $state, $formFill);
            }
        }

        return $slots;
    }

    private function lazySchemaContext(Component $component, Context $context): Context
    {
        if (! $component instanceof Item || ($dataPath = $component->getItemDataPath()) === '') {
            return $context;
        }

        $key = (string) $component->getKey();

        return $context->inside($key . '.' . $dataPath)->withItem($key, $component->getIndex());
    }

    /** @return array{fields?: list<string>, typedCollections?: list<string>} */
    private function lazySchemaFields(ResolvedComponent $entry, Context $context, FormState $state): array
    {
        $loading = [];

        foreach ($this->fields() as $field) {
            if (in_array($entry, $field->lazyAncestors(), true) && ! $field->isServerHidden($context, $state)) {
                $loading['fields'][] = $field->path;

                if ($field->component instanceof Field && $field->component->getItemIdentity() === 'type') {
                    $loading['typedCollections'][] = $field->path;
                }
            }
        }

        return $loading;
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
        $reads = PageStateReads::of($context->request);
        $reads->enter();

        try {
            $hidden = $entry->isHidden($context, $state);
        } finally {
            $paths = $reads->leave();
        }

        if ($hidden) {
            // A component the page state hides keeps following it, so it can show again.
            abort_unless($paths !== [] && filled($entry->component->getKey()) && $this->isReadOnly($entry), 404);

            return ['type' => $entry->component->getType(), 'key' => $entry->key, 'hidden' => true, 'props' => (object) [], 'pageState' => $paths];
        }

        abort_unless($entry->component->hasPollingConfiguration() || $this->isReadOnly($entry), 404);
        $node = $this->renderNode($entry, $context, $state, loaded: true);
        // A component that follows page state refreshes when it changes, even without polling.
        abort_unless($entry->component->hasPollingConfiguration() || isset($node['pageState']), 404);

        return $node;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    public function load(string $key, Context $context, FormState $state, array $arguments = []): array
    {
        $keys = [$key];
        $grouped = array_key_exists('components', $arguments) || array_key_exists('group', $arguments);

        if ($grouped) {
            $requested = $arguments['components'] ?? null;

            if (! is_array($requested) || ! array_is_list($requested) || count($requested) > 500 || ($requested[0] ?? null) !== $key || ! is_string($arguments['group'] ?? null)) {
                abort(422);
            }

            foreach ($requested as $item) {
                if (! is_string($item) || blank($item) || strlen($item) > 1024) {
                    abort(422);
                }
            }

            abort_unless(count(array_unique($requested)) === count($requested), 422);
            $keys = $requested;
        }

        $targets = $this->loadTargets($keys, $context->at($state, $context->getContainer()), $grouped);
        $components = [];
        $members = [];

        foreach ($keys as $target) {
            [, $entry, $scope] = $targets[$target] ?? abort(404);
            abort_if($entry->isHidden($scope, $scope->state), 404);

            if (! $grouped) {
                continue;
            }

            if (! $entry->component instanceof Entry || ! $entry->component->getLazyLoadedStateGroup()) {
                abort(404);
            }

            if (($source = $entry->subject?->instance) instanceof DisplaySubject) {
                $entry->displayPaths = $entry->component->getRequiredAttributes($entry->context($scope, $scope->state));
                $source->request($entry->displayPaths);
            }
        }

        foreach ($keys as $target) {
            [$tree, $entry, $scope] = $targets[$target];
            $component = $entry->component;
            $here = $tree->displayContext($entry, $entry->context($scope, $scope->state), metadata: true);
            $deferred = $component instanceof Entry && $component->isStateLazyLoaded($here);
            $entry->stateDeferred = $deferred;

            if (! $grouped) {
                abort_unless($deferred
                    ? $component->getLazyLoadedStateGroup() === null
                    : $component->isLazyLoaded($here) || $entry->lazySchema?->isLazyLoaded($this->lazySchemaContext($component, $here)), 404);

                return $tree->renderNode($entry, $scope, $scope->state, loaded: true);
            }

            if (! $deferred) {
                abort(404);
            }

            $group = $component->getLazyLoadedStateGroup();

            if ($group === null || hash('sha256', $group->getName($here, $component)) !== $arguments['group']) {
                abort(404);
            }

            $loader ??= $group;
            $resultKey = $component->getLazyLoadedStateKey($here);

            if ($tree->entryFields !== null) {
                abort_unless($target === $entry->key . '.result-' . hash('sha256', $resultKey), 404);
            }

            if (isset($components[$resultKey])) {
                throw new LogicException("Duplicate lazy-loaded state key [{$resultKey}].");
            }

            $components[$resultKey] = $component;
            $members[$resultKey] = [$tree, $entry, $scope, $here, $target];
        }

        // Only read after every member has passed access checks and contributed its paths.
        $records = [];

        foreach ($members as $resultKey => [, $entry, , $here]) {
            $here = $this->displayContext($entry, $here);
            $first ??= $here;
            $records[$resultKey] = $here->getSubject();
        }

        $values = $loader->getState($first, $components, $records);
        $nodes = [];

        foreach ($members as $resultKey => [$tree, $entry, $scope, , $target]) {
            $component = $components[$resultKey];
            $loadedEntry = (clone $component)->key($component->getKey())->lazyLoadedState(false)->state($values[$resultKey]);
            $nodes[] = ['key' => $target] + $tree->renderNode($entry, $scope, $scope->state, loaded: true, loadedEntry: $loadedEntry);
        }

        return $nodes;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, array{self, ResolvedComponent, Context}>
     */
    private function loadTargets(array $keys, Context $context, bool $grouped): array
    {
        $state = $context->state;
        $targets = [];
        $requested = [];

        foreach ($keys as $key) {
            $requested[$grouped && $this->entryFields !== null ? preg_replace('/\.result-[a-f0-9]{64}$/D', '', $key) : $key] = $key;
        }

        foreach ($this->entries as $entry) {
            if (isset($requested[$entry->key]) && filled($entry->component->getKey())) {
                $targets[$requested[$entry->key]] = [$this, $entry, $context];
            }

            if (! $entry->component instanceof HasDisplayItems) {
                continue;
            }

            $prefix = $this->displayPrefix($entry);
            $rows = [];

            foreach ($keys as $key) {
                if (str_starts_with($key, $prefix)) {
                    $rows[explode('.', substr($key, strlen($prefix)), 2)[0]][] = $key;
                }
            }

            if ($rows === [] || $entry->isHidden($context, $state)) {
                continue;
            }

            $here = $entry->context($context, $state);
            $display = $entry->component->getDisplayItems($here);

            foreach ($this->displayRows($entry, $display, $here, $display->props ?? $entry->component->getProps($here), $rows) as $row => [$tree, $itemContext]) {
                $targets += $tree->loadTargets($rows[$row], $itemContext, $grouped);
            }
        }

        return $targets;
    }

    private function displayContext(ResolvedComponent $entry, Context $here, bool $metadata = false): Context
    {
        $component = $entry->component;

        if (! $component instanceof Entry || ! ($source = $entry->subject?->instance) instanceof DisplaySubject) {
            return $here;
        }

        if ($metadata) {
            if (! $component->hasLazyLoadedStateConfiguration() || ! $component->hasDynamicLazyLoadedStateMetadata()) {
                return $here;
            }

            $paths = ($entry->displayPaths === false ? $component->getRequiredAttributes($here) : $entry->displayPaths) ?? [];
        } else {
            $paths = $entry->displayPaths === false ? $component->displayAttributes($here) : $entry->displayPaths;
        }

        // Preserve cast metadata without exposing the model as the callback subject.
        return $here->withSubjectScope(new SubjectScope(type: null, instance: $paths === [] ? [] : $source->read($paths), parent: $entry->subject->parent, displayModel: $source->model));
    }

    /**
     * @param  array<string, list<string>>  $formFill
     * @param  array{channel: string, scope: string} | null  $updates
     * @return array<string, mixed>
     */
    public function renderNode(ResolvedComponent $entry, Context $context, FormState $state, array $formFill = [], ?array $updates = null, bool $loaded = false, ?Entry $loadedEntry = null): array
    {
        $reads = PageStateReads::of($context->request);
        $reads->enter();

        try {
            $node = $this->renderNodeContent($entry, $context, $state, $formFill, $updates, $loaded, $loadedEntry);
        } finally {
            $paths = array_values(array_unique([...$entry->pageStateReads, ...$reads->leave()]));
        }

        if ($paths === []) {
            return $node;
        }

        // The nearest component the browser can refresh on its own follows the page state it and its descendants read, even while hidden, so it can reappear.
        if (isset($node['key']) && $this->isReadOnly($entry)) {
            $node['pageState'] = $paths;
        } else {
            $reads->propagate($paths);
        }

        return $node;
    }

    /**
     * @param  array<string, list<string>>  $formFill
     * @param  array{channel: string, scope: string} | null  $updates
     * @return array<string, mixed>
     */
    private function renderNodeContent(ResolvedComponent $entry, Context $context, FormState $state, array $formFill, ?array $updates, bool $loaded, ?Entry $loadedEntry): array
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

        $node += $component->getGrowthProps($here);

        if ($component->hasLazyLoadingConfiguration() && (! isset($node['key']) || ! $this->isReadOnly($entry))) {
            throw new LogicException('Lazy loading requires a keyed, read-only component.');
        }

        if ($entry->stateDeferred === null) {
            $here = $this->displayContext($entry, $here, metadata: true);
            $entry->displayPaths = false;
        }

        $deferred = $component instanceof Entry && ($entry->stateDeferred ?? $component->isStateLazyLoaded($here));
        $entry->stateDeferred = null;

        if (! $loaded && $updates === null) {
            if ($deferred || $component->isLazyLoaded($here)) {
                if ($component instanceof Entry) {
                    $here->layoutParameters = ['state' => null];
                }

                $node += $component->getGridProps($here);
                $node['lazyLoaded'] = ['target' => 'component'];

                if (! $deferred && ($key = $component->getKey()) !== null && str_contains($key, '.')) {
                    $node['lazyLoaded']['relativeKey'] = $key;
                }

                if ($deferred) {
                    $node['lazyLoaded']['entry'] = $component->getEntryLabelProps($here);
                    $node += $entry->layoutSchema?->getLayoutProps($here, $component) ?? [];

                    if ($entry->lazySchema?->isLazyLoaded($here)) {
                        $node['lazyLoaded'] += $this->lazySchemaFields($entry, $context, $state);
                        $children = $this->renderSlots($entry, $context, $state, $formFill);
                    } else {
                        $children = $this->render($context, $state, $entry, $formFill);
                    }

                    if ($children !== []) {
                        $node['schema'] = $children;
                    }

                    if ($group = $component->getLazyLoadedStateGroup()) {
                        $node['lazyLoaded']['group'] = hash('sha256', $group->getName($here, $component));

                        if ($this->entryFields !== null) {
                            $node['key'] = $entry->key . '.result-' . hash('sha256', $component->getLazyLoadedStateKey($here));
                        }
                    }
                }

                if (($placeholder = $component->getLazyLoadingPlaceholder($here)) !== null) {
                    $node['lazyLoaded']['placeholder'] = $placeholder instanceof View ? $placeholder->render() : $placeholder->toHtml();
                }

                return [...$node, 'props' => (object) []];
            }

            if ($entry->lazySchema !== null && $entry->lazySchema->isLazyLoaded($schemaContext = $this->lazySchemaContext($component, $here))) {
                $node['lazyLoaded'] = ['target' => 'schema', ...$this->lazySchemaFields($entry, $context, $state)];

                if (($placeholder = $entry->lazySchema->getLoadingPlaceholder($schemaContext)) !== null) {
                    $node['lazyLoaded']['placeholder'] = $placeholder instanceof View ? $placeholder->render() : $placeholder->toHtml();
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

        if ($deferred && $loadedEntry === null && ($group = $component->getLazyLoadedStateGroup())) {
            // A poll or real-time refresh addresses just one member of the group.
            $resultKey = $component->getLazyLoadedStateKey($here);
            $entry->displayPaths = $component->getRequiredAttributes($here);
        }

        $here = $this->displayContext($entry, $here);
        $entry->displayPaths = false;

        if ($loadedEntry !== null) {
            $component = $loadedEntry;
        } elseif ($deferred) {
            $component = (clone $component)->key($component->getKey())->lazyLoadedState(false);

            if (isset($group, $resultKey)) {
                $values = $group->getState($here, [$resultKey => $component], [$resultKey => $here->getSubject()]);
                $component->state($values[$resultKey]);
            }
        }

        if ($component instanceof HasDisplayItems) {
            $display = $component->getDisplayItems($here);
            $itemType = $component->getItemType();
            $here->layoutParameters = ['state' => $display->items];
        }

        $props = $display->props ?? $component->getProps($here);
        $node += $component->getGridProps($here);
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

        if ($entry->layoutSchema !== null) {
            $layoutContext = $here;

            if ($component instanceof Item) {
                if (($dataPath = $component->getItemDataPath()) !== '') {
                    $layoutContext = $here->inside($dataPath);
                    $layoutContext->layoutParameters = ['state' => $layoutContext->get('') ?? []];
                } else {
                    $layoutContext->layoutParameters = ['state' => $here->get('../') ?? []];
                }
            }

            $node += $entry->layoutSchema->getLayoutProps($layoutContext, $component instanceof Item ? $component->field : $component);
        }

        $children = isset($node['lazyLoaded'])
            ? $this->renderSlots($entry, $context, $state, $formFill)
            : $this->render($context, $state, $entry, $formFill, $props);

        if (isset($display, $itemType)) {
            if ($display->columns !== []) {
                $node['schemaLayout'] = ['columns' => $display->columns];
            }

            foreach ($this->displayRows($entry, $display, $here, $props) as [$tree, $itemContext, $schema]) {
                $contents = $tree->render($itemContext, $itemContext->state);
                $itemContext->layoutParameters = ['state' => $display->items];
                $children[] = [
                    'type' => $itemType,
                    'key' => $tree->root,
                    'props' => (object) [],
                    ...$schema->getLayoutProps($itemContext, $component),
                    ...($contents === [] ? [] : ['schema' => $contents]),
                ];
            }
        }

        if ($children !== []) {
            $node['schema'] = $children;
        }

        return $node;
    }

    private function displayPrefix(ResolvedComponent $entry): string
    {
        $component = $entry->component;
        $name = $component instanceof RepeatableEntry ? $component->getName() : '';
        $owner = filled($component->getKey()) ? "key:{$entry->key}" : "location:{$entry->location}:{$component->getType()}:{$name}";

        return ltrim($entry->key . '.display-' . substr(hash('sha256', $owner), 0, 16), '.');
    }

    /**
     * @param  array<string, mixed>  $props
     * @param  array<string, list<string>> | null  $rows
     * @return iterable<string, array{self, Context, Schema}>
     */
    private function displayRows(ResolvedComponent $entry, DisplayItems $display, Context $here, array $props, ?array $rows = null): iterable
    {
        $prefix = $this->displayPrefix($entry);
        $requiresReadOnly = $this->requiresReadOnly || array_any(
            [...$entry->ancestors, $entry],
            static fn (ResolvedComponent $ancestor): bool => $ancestor->component->hasPollingConfiguration() || $ancestor->component->hasRealtimeConfiguration() || $ancestor->component->hasLazyLoadingConfiguration(),
        );

        $length = array_is_list($display->items) ? count($display->items) : null;

        foreach (array_keys($display->items) as $index => $itemKey) {
            $item = $display->items[$itemKey];
            $id = $item instanceof Model ? $item->getKey() : (is_array($item) ? ($item['id'] ?? null) : (get_object_vars($item)['id'] ?? null));
            $row = substr(hash('sha256', serialize(is_scalar($id) ? [$itemKey, $id] : [$itemKey, null, $length])), 0, 48);

            if ($rows !== null && ! isset($rows[$row])) {
                continue;
            }

            $itemContext = $display->itemContext($here, (string) $itemKey, $index);
            $schema = $entry->component->getSchema($itemContext->inside(''), ['state' => $display->items]);
            $entry->component->validateItemSchema(count($schema->getComponents()), $props);
            $tree = new self($schema, $itemContext, $itemContext->state, $prefix . $row, entryFields: $this->entryFields ?? $this, requiresReadOnly: $requiresReadOnly, direct: $this->direct);

            yield $row => [$tree, $itemContext, $schema];
        }
    }
}
