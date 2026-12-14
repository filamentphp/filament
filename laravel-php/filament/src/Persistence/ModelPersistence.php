<?php

namespace Filament\Persistence;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Item;
use Filament\Forms\FormState;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Tree;
use Filament\Subject;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/** @phpstan-import-type EntryScope from Context */
class ModelPersistence
{
    protected ?Closure $authorizeUsing = null;

    protected ?Closure $saveUsing = null;

    protected ?Closure $afterSave = null;

    protected ?string $orderColumn = null;

    protected ?object $relationshipIdentity = null;

    private string $relationshipLocation = '';

    /** @var list<Component> | Schema | Component */
    protected array | Schema | Component $schema = [];

    /** @var EntryScope | null */
    protected ?array $entryScope = null;

    protected ?SubjectScope $collectionSubject = null;

    protected bool $schemasHidden = false;

    protected bool $maySubmitWhenHidden = false;

    /** @var array<string, mixed> */
    protected array $values = [];

    /** @var class-string<Model> */
    protected string $model;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @internal */
    public function withModel(string $model): static
    {
        if (! is_subclass_of($model, Model::class)) {
            throw new LogicException('ModelPersistence requires an Eloquent model.');
        }
        $mapping = clone $this;
        $mapping->model = $model;

        return $mapping;
    }

    /**
     * @param  class-string  $parentModel
     *
     * @internal
     */
    public static function related(string $parentModel, string $name, ?self $persistence, object $identity): self
    {
        if (! is_subclass_of($parentModel, Model::class)) {
            throw new LogicException('A relationship requires an Eloquent parent model.');
        }
        $relationship = static::resolveRelationship(app($parentModel), $name);
        $model = $relationship->getRelated()::class;
        $mapping = ($persistence ?? static::make())->withModel($model);
        $mapping->relationshipIdentity = $persistence ?? $identity;
        $mapping->authorizeUsing ??= static fn (): bool => true;

        return $mapping;
    }

    public function authorizeUsing(Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    /**
     * @param  list<Component> | Schema | Component  $schema
     *
     * @internal
     */
    public function withSchema(array | Schema | Component $schema, bool $schemasHidden = false): static
    {
        $mapping = clone $this;
        $mapping->schema = $schema instanceof Schema ? clone $schema : $schema;
        $mapping->schemasHidden = $schemasHidden;

        return $mapping;
    }

    public function value(string $column, mixed $value): static
    {
        $this->values[$column] = $value;

        return $this;
    }

    public function saveUsing(Closure $callback): static
    {
        $this->saveUsing = $callback;

        return $this;
    }

    public function orderColumn(?string $column): static
    {
        $this->orderColumn = $column;

        return $this;
    }

    public function afterSave(Closure $callback): static
    {
        $this->afterSave = $callback;

        return $this;
    }

    public function validate(bool $related = false, ?Connection $connection = null): void
    {
        if ($this->authorizeUsing === null) {
            throw new LogicException('ModelPersistence requires an Eloquent model and explicit authorization.');
        }

        if ($related && $this->afterSave !== null) {
            throw new LogicException('Related persistence cannot configure an afterSave() hook.');
        }

        if (! $related && $this->orderColumn !== null) {
            throw new LogicException('An order column requires an owned collection relationship.');
        }

        if (! isset($this->model)) {
            return;
        }
        $model = app($this->model);
        $connection ??= $model->getConnection();

        if ($model->getConnection() !== $connection) {
            throw new LogicException('The persistence tree must use one native database connection.');
        }
        $mapping = $this->mapping();
        $serverColumns = $this->orderColumn === null ? $this->values : [...$this->values, $this->orderColumn => null];

        foreach ([...array_values($mapping['attributes']), ...array_keys($serverColumns)] as $column) {
            if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $column) !== 1 || (array_key_exists($column, $serverColumns) && $column === $model->getKeyName())) {
                throw new LogicException('ModelPersistence requires native columns other than the primary key.');
            }
        }

        foreach ($mapping['relationships'] as $configuration) {
            $this->relationship($model, $configuration);
        }
    }

    /** @internal */
    public function authorizeContext(Context $context): void
    {
        $record = $context->getSubject($this->model);

        if ($record !== null) {
            $this->checkedRecord($record);
            $this->authorize($context, Operation::Read);
        }
    }

    /** @internal */
    public function relatedSubject(string $relationship, ?string $selector = null): Subject
    {
        return Subject::related($this->model, function (Context $context) use ($relationship, $selector): ?Model {
            $parent = $context->getSubject();

            if ($parent === null) {
                return null;
            }

            if (! $parent instanceof Model) {
                throw new LogicException('Relationship persistence requires a native parent model.');
            }

            if (! $parent->exists) {
                return null;
            }
            $this->validate(true, $parent->getConnection());
            $query = $this->relationship($parent, ['name' => $relationship, 'many' => $selector !== null, 'mapping' => $this]);

            if ($selector !== null) {
                $identifier = $context->get($selector);

                if ($identifier === null) {
                    return null;
                }

                if ((! is_int($identifier) && ! is_string($identifier)) || (string) $identifier === '') {
                    throw ValidationException::withMessages(['_record' => 'The record identifier is invalid.']);
                }
                $record = $query->whereKey($identifier)->firstOrFail();
            } else {
                $record = $query->first();
            }

            if ($record !== null) {
                $record = $this->checkedRecord($record);
                $this->authorize($this->recordContext($context, $record), Operation::Read);
            }

            return $record;
        }, $this->relationshipIdentity ?? $this);
    }

    /** @return array<array-key, mixed> */
    public function load(Context $context): array
    {
        $record = $context->getSubject($this->model);

        return $record === null ? [] : $this->loadRecord($context->withSubjectScope(null)->at(new FormState), $this->checkedRecord($record));
    }

    /** @internal */
    public function loadField(Context $context, FormState $state, ResolvedComponent $entry, bool &$exists): mixed
    {
        /** @var Field $field */
        $field = $entry->component;
        $context = $entry->context($context, $state, resolvingSchema: true)->withSubjectScope($entry->persistenceOwner);
        $record = $context->getSubject();
        $exists = false;

        if (! $record instanceof Model) {
            return null;
        }
        $configuration = $field->getRelationship($record::class);

        if ($configuration !== null && $field->getItemSchema() !== null) {
            $mapping = $configuration['mapping']->withSchema($field, $entry->isServerHidden($context, $context->state));
            $mapping->maySubmitWhenHidden = $entry->maySubmitWhenHidden();
            $relationship = $this->relationship($record, [...$configuration, 'many' => true, 'mapping' => $mapping]);
            $exists = true;
            $items = [];

            if ($mapping->orderColumn !== null) {
                $relationship->reorder($relationship->getRelated()->qualifyColumn($mapping->orderColumn));
            }

            foreach ($relationship->orderBy($relationship->getRelated()->getQualifiedKeyName())->get() as $item) {
                $item = $mapping->checkedRecord($item);
                $here = $context->at($context->state, FormState::relative($context->getContainer(), $field->getName() . '.' . count($items)))
                    ->withItem((string) count($items), count($items));
                $items[] = [...$mapping->loadRecord($here, $item), '_record' => $item->getKey()];
            }

            return $items;
        }
        $exists = $record->hasAttribute($field->getAttribute());

        return $exists ? $record->getAttribute($field->getAttribute()) : null;
    }

    /** @param array<string, true> $submitted */
    public function save(Context $context, FormState $source, Tree $tree, array $submitted): void
    {
        $record = $context->getSubject($this->model);
        $scopes = $this->submittedScopes($tree, $submitted);
        $connection = app($this->model)->getConnection();
        $committed = false;

        try {
            $saved = $connection->transaction(function () use ($context, $record, $connection, $source, $tree, $scopes, &$committed): Model {
                // Laravel stages nested callbacks before their parent's. Stage this signal before writes like `saveOrFail()`.
                $connection->transaction(static function (Connection $connection) use (&$committed): void {
                    $connection->afterCommit(static function () use (&$committed): void {
                        $committed = true;
                    });
                });

                $saved = $this->write($context->withSubjectScope(null), $record === null ? null : $this->checkedRecord($record), $context->state->all(), $connection, $tree, source: $context->at(clone $source), submitted: $scopes);

                if ($this->afterSave !== null) {
                    $after = $this->recordContext($context->withSubjectScope(null), $saved);
                    $connection->afterCommit(fn () => $after->evaluate($this->afterSave));
                }

                return $saved;
            });
        } catch (Throwable $exception) {
            if (! $committed) {
                throw $exception;
            }

            throw new AfterSaveException('The record was saved but an after-commit callback failed.', previous: $exception);
        }

        $context->replaceSubject($saved);
    }

    /** @return array<array-key, mixed> */
    protected function loadRecord(Context $parent, Model $record): array
    {
        $context = $this->recordContext($parent, $record);
        $this->authorize($context, Operation::Read);
        $mapping = $this->mapping($context, $record);
        $context = $context->withoutItem();
        $values = [];

        foreach ($mapping['attributes'] as $path => $column) {
            if ($record->hasAttribute($column)) {
                Arr::set($values, $path, $record->getAttribute($column));
            }
        }

        foreach ($mapping['relationships'] as $path => $configuration) {
            $relationship = $this->relationship($record, $configuration);
            $mapping = $configuration['mapping'];

            if ($configuration['many']) {
                $items = [];

                // Evaluate visibility in the collection's schema after loading later siblings.
                if (! $mapping->schemasHidden && $mapping->schema instanceof Field && $mapping->schema->getHiddenExpression() === null) {
                    $container = rtrim(substr($path, 0, -strlen($mapping->schema->getName())), '.');
                    $mapping->schemasHidden = $mapping->schema->isHidden($context->inside($container)
                        ->withSubjectScope($mapping->collectionSubject)->withEntryScope($mapping->entryScope));
                }

                if ($mapping->orderColumn !== null) {
                    $relationship->reorder($relationship->getRelated()->qualifyColumn($mapping->orderColumn));
                }

                foreach ($relationship->orderBy($relationship->getRelated()->getQualifiedKeyName())->get() as $item) {
                    $item = $mapping->checkedRecord($item);
                    $here = $context->at($context->state, FormState::relative($context->getContainer(), $path . '.' . count($items)))
                        ->withItem((string) count($items), count($items));
                    $items[] = [...$mapping->loadRecord($here, $item), '_record' => $item->getKey()];
                }
                Arr::set($values, $path, $items);
            } else {
                $item = $relationship->first();
                $here = $context->at($context->state, FormState::relative($context->getContainer(), $path));
                Arr::set($values, $path, $item === null ? null : $mapping->loadRecord($here, $item));
            }
        }

        return $values;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  HasOne<Model, Model> | HasMany<Model, Model> | null  $owner
     * @param  array<string, array<string, list<int>>>  $submitted
     */
    protected function write(Context $parent, ?Model $record, array $data, Connection $connection, ?Tree $tree, HasOne | HasMany | null $owner = null, ?Context $source = null, array $submitted = [], ?int $position = null): Model
    {
        $context = $this->recordContext($parent->at(new FormState($data)), $record);
        $this->authorize($context, $record === null ? Operation::Create : Operation::Update);
        $schemaSource = $source?->withEntryScope($context->getEntryScope()) ?? $context;
        $source = $schemaSource->withoutItem();
        $mapping = $tree === null ? $this->mapping($schemaSource->withSubjectScope($context->getSubjectScope())) : $this->resolvedMapping($tree, $source, $submitted);
        $conditions = [];

        foreach ($mapping['relationships'] as $path => $configuration) {
            if (! $configuration['many'] && Arr::has($data, $path)) {
                $conditions[$path] = $configuration['condition']();
            }
        }

        if ($this->saveUsing !== null) {
            $saved = $this->checkedRecord($context->evaluate($this->saveUsing, parameters: ['data' => $data]), $connection);
        } else {
            $saved = $record === null ? app($this->model) : clone $record;
            $this->checkedRecord($saved, $connection, mustExist: false);

            foreach ($mapping['attributes'] as $path => $column) {
                if (Arr::has($data, $path)) {
                    if ($column === $saved->getKeyName()) {
                        throw new LogicException('The primary key cannot be a writable persistence attribute.');
                    }
                    $saved->setAttribute($column, Arr::get($data, $path));
                }
            }

            foreach ($this->values as $column => $value) {
                $saved->setAttribute($column, $context->evaluate($value));
            }

            if ($this->orderColumn !== null && $position !== null) {
                $saved->setAttribute($this->orderColumn, $position);
            }
            $success = $record === null && $owner !== null ? $owner->save($saved) : $saved->save();

            if (! $success) {
                throw new LogicException('The model rejected the persistence write.');
            }
        }

        if ($owner !== null) {
            $owner->whereKey($saved->getKey())->firstOrFail();
        }

        if ($this->saveUsing !== null && $this->orderColumn !== null && $position !== null) {
            $saved->setAttribute($this->orderColumn, $position);

            if (! $saved->save()) {
                throw new LogicException('The model rejected the persistence order write.');
            }
        }
        $context = $this->recordContext($parent->at(new FormState($data)), $saved);

        foreach ($mapping['relationships'] as $path => $configuration) {
            if (! Arr::has($data, $path)) {
                continue;
            }
            $relationship = $this->relationship($saved, $configuration);
            $mapping = $configuration['mapping'];
            $value = Arr::get($data, $path);

            if (! $configuration['many']) {
                if (! $conditions[$path]) {
                    $value = null;
                }
                $existing = $relationship->first();
                $childSource = $source->at($source->state, FormState::relative($source->getContainer(), $path));

                if ($value === null) {
                    if ($existing !== null) {
                        $mapping->remove($context, $existing, $connection, $childSource);
                    }
                } elseif (is_array($value)) {
                    $mapping->write($context, $existing, $value, $connection, $tree, $this->relationship($saved, $configuration), $childSource, $submitted);
                } else {
                    throw ValidationException::withMessages([$path => 'The relationship must be an object or null.']);
                }

                continue;
            }

            if (! is_array($value) || ! array_is_list($value)) {
                throw ValidationException::withMessages([$path => 'The relationship must be a list.']);
            }
            $retained = [];
            $sources = $source->get($path);
            $sources = is_array($sources) ? $sources : [];
            $newKeys = [];
            $newPosition = 0;
            $byRecord = [];
            $sourcePositions = [];

            foreach (array_keys($sources) as $sourceIndex => $sourceKey) {
                $sourcePositions[$sourceKey] = $sourceIndex;
                $childSource = $sources[$sourceKey];

                if (! is_array($childSource)) {
                    continue;
                }

                if (($childSource['_record'] ?? null) === null) {
                    $newKeys[] = $sourceKey;
                } elseif (is_int($childSource['_record']) || is_string($childSource['_record'])) {
                    $byRecord[(string) $childSource['_record']] = $sourceKey;
                }
            }

            foreach ($value as $index => $item) {
                if (! is_array($item)) {
                    throw ValidationException::withMessages([$path => 'The related item must be an object.']);
                }
                $selector = $item['_record'] ?? null;
                unset($item['_record']);
                $existing = null;

                if ($selector !== null) {
                    if ((! is_int($selector) && ! is_string($selector)) || (string) $selector === '') {
                        throw ValidationException::withMessages(['_record' => 'The record identifier is invalid.']);
                    }
                    $existing = $this->relationship($saved, $configuration)->whereKey($selector)->firstOrFail();

                    if (isset($retained[$mapping->recordKey($existing)])) {
                        throw ValidationException::withMessages(['_record' => 'A record may only appear once.']);
                    }
                }
                $sourceKey = $selector === null ? ($newKeys[$newPosition++] ?? null) : ($byRecord[(string) $selector] ?? null);
                $itemKey = $sourceKey ?? '_created_' . $index;

                while ($sourceKey === null && array_key_exists($itemKey, $sources)) {
                    $itemKey .= '_';
                }
                $childPath = FormState::relative($source->getContainer(), $path . '.' . $itemKey);
                $childSource = $source->at(clone $source->state, $childPath)->withItem((string) $itemKey, $sourcePositions[$sourceKey] ?? $index);

                if ($sourceKey === null) {
                    $childSource->state->set($childPath, $item);
                }
                $child = $mapping->write($context, $existing, $item, $connection, $sourceKey === null ? null : $tree, $this->relationship($saved, $configuration), $childSource, $submitted, $index + 1);
                $retained[$mapping->recordKey($child)] = true;
            }

            foreach ($this->relationship($saved, $configuration)->get() as $index => $existing) {
                if (! isset($retained[$mapping->recordKey($existing)])) {
                    $sourceKey = $byRecord[$mapping->recordKey($existing)] ?? null;
                    $itemKey = $sourceKey ?? '_removed_' . $mapping->recordKey($existing);

                    while ($sourceKey === null && array_key_exists($itemKey, $sources)) {
                        $itemKey .= '_';
                    }
                    $childSource = $source->at($source->state, FormState::relative($source->getContainer(), $path . '.' . $itemKey))
                        ->withItem((string) $itemKey, $sourcePositions[$sourceKey] ?? $index);
                    $mapping->remove($context, $existing, $connection, $childSource);
                }
            }
        }

        return $saved;
    }

    protected function remove(Context $parent, Model $record, Connection $connection, ?Context $source = null): void
    {
        $this->checkedRecord($record, $connection);
        $source ??= $parent;
        $context = $this->recordContext($source->at(clone $source->state, $source->getContainer())->withSubjectScope($parent->getSubjectScope()), $record);
        $this->authorize($context, Operation::Delete);
        $context->state->set($context->getContainer(), []);

        for ($pass = 0; $pass < 32; $pass++) {
            $before = $context->state->all();
            $mapping = $this->mapping($context, $record, reconstruct: true);

            if ($context->state->all() === $before) {
                break;
            }

            if ($pass === 31) {
                throw new LogicException("The reconstructed record's schema did not stabilize.");
            }
        }

        $context = $context->withoutItem();

        foreach ($mapping['relationships'] as $path => $configuration) {
            foreach ($this->relationship($record, $configuration)->get() as $index => $child) {
                $childPath = $path . ($configuration['many'] ? '._removed_' . $configuration['mapping']->recordKey($child) : '');
                $here = $context->at($context->state, FormState::relative($context->getContainer(), $childPath));

                if ($configuration['many']) {
                    $here = $here->withItem('_removed_' . $configuration['mapping']->recordKey($child), $index);
                }
                $configuration['mapping']->remove($context, $child, $connection, $here);
            }
        }

        if (! $record->delete()) {
            throw new LogicException('The model rejected the persistence deletion.');
        }
    }

    protected function authorize(Context $context, Operation $operation): void
    {
        if ($this->authorizeUsing === null) {
            throw new LogicException('ModelPersistence requires explicit authorization.');
        }
        $result = $context->evaluate($this->authorizeUsing, parameters: ['operation' => $operation]);

        if ($result instanceof Response) {
            $result->authorize();

            return;
        }
        abort_unless($result === true, 403);
    }

    protected function recordContext(Context $parent, ?Model $record): Context
    {
        if ($record !== null) {
            $this->checkedRecord($record);
        }

        if ($this->entryScope !== null) {
            $parent = $parent->withEntryScope($this->entryScope);
        }

        return $parent->withSubjectScope(new SubjectScope($this->model, $record, $parent->getSubjectScope()))->withSubjectPath('');
    }

    protected function checkedRecord(mixed $record, ?Connection $connection = null, bool $mustExist = true): Model
    {
        if (! $record instanceof Model || ! $record instanceof $this->model || ($mustExist && ! $record->exists)) {
            throw new LogicException('ModelPersistence requires a saved native record of the mapped model.');
        }
        $native = app($this->model)->getConnection();

        if ($record->getConnection() !== $native || ($connection !== null && $native !== $connection)) {
            throw new LogicException('The persistence tree must use one native database connection.');
        }

        return $record;
    }

    protected function recordKey(Model $record): string
    {
        $key = $record->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new LogicException('ModelPersistence requires a scalar native record key.');
        }

        return (string) $key;
    }

    /**
     * @param  array<string, true>  $submitted
     * @return array<string, array<string, list<int>>>
     */
    private function submittedScopes(Tree $tree, array $submitted): array
    {
        $scopes = [];
        $relationships = [];

        foreach ($tree->entries as $index => $entry) {
            $relationship = $entry->component->getRelationship();

            if ($relationship === null && ! $entry->component instanceof Field) {
                continue;
            }

            // Relationships in different branches can share a path. The container distinguishes rows of one relationship.
            $location = '';
            $container = '';

            foreach ($entry->ancestors as $ancestor) {
                if ($ancestor->isAttributeCollection()) {
                    continue 2;
                }

                if ($ancestor->component->getRelationship() !== null) {
                    $location = $ancestor->location;
                    $container = $ancestor->path;
                } elseif ($ancestor->component instanceof Item) {
                    $container = $ancestor->path;
                }
            }

            if ($relationship !== null) {
                if (isset($relationships[$location][$entry->path])) {
                    throw new LogicException('Relationship components must have distinct state paths within their persistence scope.');
                }

                $relationships[$location][$entry->path] = true;
            }

            if (isset($submitted[$entry->location])) {
                $scopes[$location][$container][] = $index;
            }
        }

        return $scopes;
    }

    /**
     * @param  array<string, array<string, list<int>>>  $submitted
     * @return array{attributes: array<string, string>, relationships: array<string, array{name: string, many: bool, mapping: self, condition: Closure(): bool}>}
     */
    protected function resolvedMapping(Tree $tree, Context $source, array $submitted): array
    {
        $attributes = [];
        $relationships = [];
        $prefix = $source->getContainer() === '' ? '' : $source->getContainer() . '.';

        foreach ($submitted[$this->relationshipLocation][$source->getContainer()] ?? [] as $index) {
            $entry = $tree->entries[$index];
            $component = $entry->component;
            $path = substr($entry->path, strlen($prefix));

            if (($relationship = $component->getRelationship($this->model)) !== null) {
                $mapping = $relationship['mapping']->withSchema($component, $component instanceof Field && $entry->isServerHidden($source, $source->state));
                $mapping->maySubmitWhenHidden = $entry->maySubmitWhenHidden();
                $mapping->relationshipLocation = $entry->location;
                $mapping->entryScope = $entry->entryScope;
                $relationships[$path] = [
                    'name' => $relationship['name'],
                    'many' => $component instanceof Field && $component->getItemSchema() !== null,
                    'mapping' => $mapping,
                    'condition' => static fn (): bool => $component->getRelationshipCondition($entry->context($source, $source->state)),
                ];
            } elseif ($component instanceof Field) {
                $column = $component->getAttribute();

                if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $column) !== 1) {
                    throw new LogicException('ModelPersistence requires native attribute names.');
                }
                $attributes[$path] = $column;
            }
        }

        return ['attributes' => $attributes, 'relationships' => $relationships];
    }

    /**
     * @param  list<Component> | Schema | null  $schema
     * @param  list<Component>  $slots
     * @return array{attributes: array<string, string>, relationships: array<string, array{name: string, many: bool, mapping: self, condition: Closure(): bool}>}
     */
    protected function mapping(?Context $context = null, ?Model $loading = null, array | Schema | null $schema = null, string $container = '', bool $insideAttributeCollection = false, bool $reconstruct = false, bool $hidden = false, bool $disabled = false, bool $schemasHidden = false, array $slots = [], ?SubjectScope $owner = null): array
    {
        $attributes = [];
        $relationships = [];
        $owner ??= $context?->getSubjectScope();

        if ($schema === null) {
            $schemasHidden = $schemasHidden || $this->schemasHidden;
            $hidden = $hidden || $schemasHidden;

            if ($this->schema instanceof Component) {
                $here = $context;

                if ($here !== null && ! $this->schema instanceof Field && ($path = $this->schema->getStatePath()) !== '') {
                    $here = $here->at($here->state, rtrim(substr($here->getContainer(), 0, -strlen($path)), '.'));
                }

                if ($here !== null && ! $this->schema instanceof Field && $loading === null && ! $reconstruct) {
                    $hidden = $hidden || $this->schema->isHidden($here);
                    $disabled = $disabled || $this->schema->isDisabled($here);
                }

                if (! $reconstruct && $here !== null && ! $this->schema instanceof Field && $this->schema->getHiddenExpression() === null) {
                    $schemasHidden = $schemasHidden || $this->schema->isHidden($here);
                }
                $resolveItems = $this->schema instanceof Field && $this->maySubmitWhenHidden;
                $schemaContext = $schemasHidden && ! $reconstruct && ! $resolveItems ? null : $here;
                $slots = $this->schema->getSlots();
                $schema = $this->schema instanceof Field
                    ? ($this->schema->getItemSchema($schemaContext) ?? $this->schema->getSchema($schemaContext))
                    : $this->schema->getSchema($schemaContext);
            } else {
                $schema = $this->schema;
            }
        }

        // Slots inherit the owner's scope, independently of its body schema.
        if ($slots !== []) {
            ['attributes' => $attributes, 'relationships' => $relationships] = $this->mapping($context?->withoutItem(), $loading, $slots, $container, $insideAttributeCollection, $reconstruct, $hidden, $disabled, $schemasHidden, owner: $owner);
        }

        if ($schema instanceof Schema && $context !== null) {
            $absolute = FormState::relative($context->getContainer(), $container);
            $context = $schema->scopeContext($context, 'persistence:' . $absolute, $absolute)->withoutItem();
        }

        foreach (($schema instanceof Schema ? $schema->getComponents() : $schema) as $component) {
            if ($component instanceof Form || ($component instanceof RepeatableEntry && $component->getSlots() === [])) {
                continue;
            }
            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');
            $relationship = $component->getRelationship($this->model);
            $here = $context?->at($context->state, FormState::relative($context->getContainer(), $container));

            if ($component instanceof Field && $here !== null && $loading === null && ! $reconstruct) {
                $absolute = FormState::relative($context->getContainer(), $path);

                if ($relationship === null && ! $context->state->has($absolute)) {
                    $context->state->set($absolute, $component->getDefault($here));
                }

                if (! $component->isSubmitted($here)
                    || (($hidden || $component->isHidden($here)) && ! $component->isSubmittedWhenHidden($here))
                    || (($disabled || $component->isDisabled($here)) && ! $component->isSubmittedWhenDisabled($here))) {
                    continue;
                }
            }

            if ($relationship !== null) {
                if ($insideAttributeCollection) {
                    throw new LogicException('A relationship cannot be nested inside a collection stored as an attribute.');
                }

                if ($path === '') {
                    throw new LogicException('A relationship component requires a state path.');
                }

                if (isset($relationships[$path])) {
                    throw new LogicException('Relationship components must have distinct state paths within their persistence scope.');
                }
                $mapping = $relationship['mapping']->withSchema($component, $schemasHidden);
                $mapping->maySubmitWhenHidden = $this->maySubmitWhenHidden || ($component instanceof Field && $component->maySubmitWhenHidden());
                $mapping->entryScope = $context?->getEntryScope();
                $mapping->collectionSubject = $context?->getSubjectScope();

                if ($component instanceof Field && $here !== null && $loading === null && ! $reconstruct && $component->getHiddenExpression() === null) {
                    $mapping->schemasHidden = $schemasHidden || $component->isHidden($here);
                }

                if (! $component instanceof Field && $context !== null && $loading === null && ! $reconstruct) {
                    $child = $component->bindSubjectContext(
                        $context->withSubjectScope($owner)->at(clone $context->state, FormState::relative($context->getContainer(), $container)),
                        'persistence:' . FormState::relative($context->getContainer(), $path),
                    );
                    $children = $mapping->mapping($child->at($child->state, FormState::relative($context->getContainer(), $path)));

                    if ($children['attributes'] === [] && $children['relationships'] === []) {
                        continue;
                    }
                }
                $relationships[$path] = [
                    'name' => $relationship['name'],
                    'many' => $component instanceof Field && $component->getItemSchema() !== null,
                    'mapping' => $mapping,
                    'condition' => static fn (): bool => $context === null || $component->getRelationshipCondition($component->bindSubjectContext(
                        $context->withSubjectScope($owner)->at(clone $context->state, FormState::relative($context->getContainer(), $container)),
                        'persistence:' . FormState::relative($context->getContainer(), $path),
                    )),
                ];

                continue;
            }

            if ($component instanceof Field) {
                if (($items = $component->getItemSchema()) !== null) {
                    $this->mapping(schema: $items, insideAttributeCollection: true);
                }
                $column = $component->getAttribute();

                if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $column) !== 1) {
                    throw new LogicException('ModelPersistence requires native attribute names.');
                }
                $attributes[$path] = $column;

                if ($context !== null) {
                    $absolute = FormState::relative($context->getContainer(), $path);
                    $here = $context->at($context->state, FormState::relative($context->getContainer(), $container));

                    if ($reconstruct && $context->state->has($absolute)) {
                        continue;
                    }

                    if ($loading !== null && $loading->hasAttribute($column)) {
                        $value = $loading->getAttribute($column);
                        $context->state->set($absolute, $reconstruct ? $component->fillValue($here, $value) : $value);
                    } elseif (($reconstruct || $loading === null) && ! $context->state->has($absolute)) {
                        $context->state->set($absolute, $component->getDefault($here));
                    }
                }

                continue;
            }
            $childContext = $context;

            if ($context !== null && $here !== null) {
                // A component with its own subject gives it to its callbacks and descendants, as the relationship branch does.
                $bound = $component->bindSubjectContext(
                    $context->at(clone $context->state, FormState::relative($context->getContainer(), $container)),
                    'persistence:' . FormState::relative($context->getContainer(), $path),
                );
                $here = $here->withSubjectScope($bound->getSubjectScope())->withEntryScope($bound->getEntryScope());
                $childContext = $component->scopeChildren($here->at($context->state, $context->getContainer()));
            }
            $childHidden = $hidden;
            $childDisabled = $disabled;

            if ($here !== null && $loading === null && ! $reconstruct) {
                $childHidden = $childHidden || $component->isHidden($here);
                $childDisabled = $childDisabled || $component->isDisabled($here);
            }
            $childSchemasHidden = $schemasHidden;

            if (! $reconstruct && $here !== null && $component->getHiddenExpression() === null) {
                $childSchemasHidden = $childSchemasHidden || $component->isHidden($here);
            }
            $childSchema = $component instanceof RepeatableEntry ? [] : $component->getSchema($childSchemasHidden && ! $reconstruct ? null : $here);
            $children = $this->mapping($childContext, $loading, $childSchema, $path, $insideAttributeCollection, $reconstruct, $childHidden, $childDisabled, $childSchemasHidden, $component->getSlots(), $owner);
            $attributes = array_replace($attributes, $children['attributes']);

            if (array_intersect_key($relationships, $children['relationships']) !== []) {
                throw new LogicException('Relationship components must have distinct state paths within their persistence scope.');
            }
            $relationships = array_replace($relationships, $children['relationships']);
        }

        return ['attributes' => $attributes, 'relationships' => $relationships];
    }

    /**
     * @param  array{name: string, many: bool, mapping: self}  $configuration
     * @return HasOne<Model, Model> | HasMany<Model, Model>
     */
    protected function relationship(Model $record, array $configuration): HasOne | HasMany
    {
        $relationship = static::resolveRelationship($record, $configuration['name']);

        if (($configuration['many'] && ! $relationship instanceof HasMany) || (! $configuration['many'] && ! $relationship instanceof HasOne)) {
            throw new LogicException('ModelPersistence requires the mapped native has-one or has-many relationship.');
        }

        if ($relationship->getRelated()::class !== $configuration['mapping']->model) {
            throw new LogicException('ModelPersistence requires the mapped native has-one or has-many relationship.');
        }

        if (! $configuration['many'] && $configuration['mapping']->orderColumn !== null) {
            throw new LogicException('An order column requires an owned collection relationship.');
        }
        $configuration['mapping']->validate(true, $record->getConnection());

        return $relationship;
    }

    /** @return HasOne<Model, Model> | HasMany<Model, Model> */
    protected static function resolveRelationship(Model $record, string $name): HasOne | HasMany
    {
        $method = method_exists($record, $name) ? new ReflectionMethod($record, $name) : null;
        $type = $method?->getReturnType();

        if ($method === null || ! $method->isPublic() || $method->isStatic()
            || ! $method->getDeclaringClass()->isSubclassOf(Model::class)
            || $method->getNumberOfRequiredParameters() !== 0
            || ! $type instanceof ReflectionNamedType
            || (! is_a($type->getName(), HasOne::class, true) && ! is_a($type->getName(), HasMany::class, true))) {
            throw new LogicException('A relationship must be a public model method with a declared HasOne or HasMany return type and no required parameters.');
        }

        $relationship = $record->{$name}();

        if (! $relationship instanceof HasOne && ! $relationship instanceof HasMany) {
            throw new LogicException('ModelPersistence requires an owned native has-one or has-many relationship.');
        }

        return $relationship;
    }
}
