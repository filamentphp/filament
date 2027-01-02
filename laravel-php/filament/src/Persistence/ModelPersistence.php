<?php

namespace Filament\Persistence;

use Closure;
use Filament\Actions\ActionRecords;
use Filament\Actions\ActionTrigger;
use Filament\Actions\ParentRelationship;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Item;
use Filament\Forms\Components\Repeater;
use Filament\Forms\FormState;
use Filament\History\Change;
use Filament\History\CurrentChange;
use Filament\Localization;
use Filament\Models\TenantOwnership;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Tree;
use Filament\Subject;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

/**
 * @phpstan-import-type EntryScope from Context
 * @phpstan-import-type SubmissionResponse from Form
 *
 * @phpstan-type LoadedAssociation array{name: string, keys: mixed, value: int|string|list<int|string>|null}
 * @phpstan-type Associations array<string, array{field: Association, context: Context, loaded?: LoadedAssociation}>
 * @phpstan-type RelationshipFields array<string, array{field: Field, context: Context, loaded?: array{value: mixed}}>
 * @phpstan-type OwnedRelationship HasOne<Model, Model> | HasMany<Model, Model> | MorphOne<Model, Model> | MorphMany<Model, Model>
 * @phpstan-type Relationships array<string, array{name: string, many: bool, mapping: self, component: Component, condition: Closure(): bool, relatedModel: Closure(): ?string}>
 */
class ModelPersistence
{
    private ?ActionRecords $editRecords = null;

    protected ?Closure $authorizeUsing = null;

    protected ?Closure $generationUsing = null;

    protected ?Closure $saveUsing = null;

    protected ?Closure $createUsing = null;

    /** @var (Closure(Model): void) | null */
    private ?Closure $beforeCommit = null;

    protected ?Closure $afterSave = null;

    protected ?Closure $afterCreate = null;

    protected ?Closure $afterUpdate = null;

    protected ?Closure $afterDelete = null;

    protected ?Closure $mutateDataBeforeFillUsing = null;

    protected ?Closure $mutateDataBeforeCreateUsing = null;

    protected ?Closure $mutateDataBeforeSaveUsing = null;

    protected ?Closure $modifyQueryUsing = null;

    protected ?Closure $modifyRecordsUsing = null;

    protected ?string $orderColumn = null;

    protected ?object $relationshipIdentity = null;

    private string $relationshipLocation = '';

    private bool $dynamicRelationship = false;

    /** @var list<string> Foreign key and optional morph type on the parent of a linked layout. */
    private array $linkColumns = [];

    /** @var list<Component> | Schema | Component */
    protected array | Schema | Component $schema = [];

    /** @var EntryScope | null */
    protected ?array $entryScope = null;

    protected ?SubjectScope $collectionSubject = null;

    protected bool $schemasHidden = false;

    protected bool $maySubmitWhenHidden = false;

    private bool $hasWithheldSchema = false;

    /** @var array<string, mixed> */
    protected array $values = [];

    /** @var class-string<Model> */
    protected string $model;

    private ?Model $prototype = null;

    private ?Model $newRecord = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @internal */
    public function withNewRecord(?Model $record): static
    {
        $this->newRecord = $record;

        return $this;
    }

    /** @internal */
    public function withModel(string | Model $model): static
    {
        if (is_string($model) && ! is_subclass_of($model, Model::class)) {
            throw new LogicException('ModelPersistence requires an Eloquent model.');
        }
        $mapping = clone $this;
        $mapping->model = is_string($model) ? $model : $model::class;
        $mapping->prototype = $model instanceof Model ? $model : $this->editRecords?->getModelPrototype();

        return $mapping;
    }

    private function newModel(): Model
    {
        return $this->prototype?->newInstance() ?? app($this->model);
    }

    /**
     * @param  class-string | Model  $parentModel
     *
     * @internal
     */
    public static function related(string | Model $parentModel, string $name, ?self $persistence, object $identity, bool $hasRelatedModel): self
    {
        $mapping = $persistence === null ? static::make() : clone $persistence;
        $mapping->relationshipIdentity = $persistence ?? $identity;

        // Resolve nested relationships once the missing morph parent has a concrete type.
        if ($parentModel === Model::class) {
            $mapping->model = Model::class;

            return $mapping;
        }

        if (is_string($parentModel) && ! is_subclass_of($parentModel, Model::class)) {
            throw new LogicException('A relationship requires an Eloquent parent model.');
        }
        $parent = is_string($parentModel) ? app($parentModel) : $parentModel;
        $relationship = static::resolveRelationship($parent, $name);

        if ($hasRelatedModel && ! $relationship instanceof MorphTo) {
            throw new LogicException('Only a `MorphTo` relationship can specify `relatedModel`.');
        }

        // A `MorphTo` with no type uses the parent's query as a placeholder, never as a creation target.
        $mapping->model = $relationship instanceof MorphTo && $parent->getAttribute($relationship->getMorphType()) === null
            ? Model::class : $relationship->getRelated()::class;
        $mapping->prototype = $mapping->model === Model::class ? null : $relationship->getRelated();

        if ($relationship instanceof BelongsTo) {
            if ($mapping->authorizeUsing === null) {
                throw new LogicException('A linked relationship requires explicit authorization with `authorizeUsing()`.');
            }

            $mapping->linkColumns = [$relationship->getForeignKeyName()];

            if ($relationship instanceof MorphTo) {
                $mapping->linkColumns[] = $relationship->getMorphType();
            }
        } else {
            $mapping->authorizeUsing ??= static fn (): bool => true;
        }

        return $mapping;
    }

    /**
     * @internal
     *
     * @param  (Closure(Context): Response) | null  $authorizeAction
     */
    public function forActionEdit(?ActionRecords $records, ?Closure $authorizeAction = null): static
    {
        $this->editRecords = $records;

        return $this->authorizeUsing(static function (Model $subject, Context $context, Operation $operation) use ($records, $authorizeAction): Response {
            $records ??= app(ActionRecords::class, ['model' => $subject]);
            abort_unless($records->resource?->canViewAny() !== false && $records->authorization('view', $subject)->allowed() && $records->authorization('update', $subject)->allowed(), 404);

            return $authorizeAction !== null && $operation === Operation::Update ? $authorizeAction($context) : Response::allow();
        });
    }

    private function canReadAttribute(Model $record, string $column): bool
    {
        $resource = $this->editRecords?->resource;

        return $resource === null || ! $record instanceof ($resource->getModel()) || $resource->canReadFormAttribute($record, $column);
    }

    public function authorizeUsing(Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function generationUsing(?Closure $callback): static
    {
        $this->generationUsing = $callback;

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

    public function createUsing(?Closure $callback): static
    {
        $this->createUsing = $callback;

        return $this;
    }

    /** @internal */
    public function withOrderColumn(?string $column): static
    {
        $mapping = clone $this;
        $mapping->orderColumn = $column;

        return $mapping;
    }

    /**
     * @internal
     *
     * @param  Closure(Model): void  $callback
     */
    public function withBeforeCommit(Closure $callback): static
    {
        $mapping = clone $this;
        $mapping->beforeCommit = $callback;

        return $mapping;
    }

    public function afterSave(Closure $callback): static
    {
        $this->afterSave = $callback;

        return $this;
    }

    /** Runs `$callback` after creating a record, inside the save transaction. */
    public function afterCreate(?Closure $callback): static
    {
        $this->afterCreate = $callback;

        return $this;
    }

    /** Runs `$callback` after updating a record, inside the save transaction. */
    public function afterUpdate(?Closure $callback): static
    {
        $this->afterUpdate = $callback;

        return $this;
    }

    /** Runs `$callback` after deleting a record, inside the save transaction. */
    public function afterDelete(?Closure $callback): static
    {
        $this->afterDelete = $callback;

        return $this;
    }

    /** Receives a loaded record's `$data` and returns what fills the form. */
    public function mutateDataBeforeFillUsing(?Closure $callback): static
    {
        $this->mutateDataBeforeFillUsing = $callback;

        return $this;
    }

    /** Receives a new record's submitted `$data` and returns what to write. */
    public function mutateDataBeforeCreateUsing(?Closure $callback): static
    {
        $this->mutateDataBeforeCreateUsing = $callback;

        return $this;
    }

    /** Receives an existing record's submitted `$data` and returns what to write. */
    public function mutateDataBeforeSaveUsing(?Closure $callback): static
    {
        $this->mutateDataBeforeSaveUsing = $callback;

        return $this;
    }

    /** Edits the `$query` that loads, selects and removes a relationship's records. */
    public function modifyQueryUsing(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    /** Receives the loaded `$records` and returns the ones to fill the form with. */
    public function modifyRecordsUsing(?Closure $callback): static
    {
        $this->modifyRecordsUsing = $callback;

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

        if ($related && $this->createUsing !== null) {
            throw new LogicException('Related persistence cannot configure a createUsing() hook.');
        }

        if (! isset($this->model) || $this->model === Model::class) {
            return;
        }
        $model = $this->newModel();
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
            $this->validatedRelationship($model, $configuration);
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
    public function relatedSubject(string $relationship, ?string $selector = null, ?ResolvedComponent $collection = null): Subject
    {
        return Subject::related($this->model, function (Context $context) use ($relationship, $selector, $collection): ?Model {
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
            $query = $this->relationship($context, $parent, ['name' => $relationship, 'many' => $selector !== null, 'mapping' => $this]);

            if ($selector !== null) {
                $identifier = $context->get($selector);

                if ($identifier === null) {
                    return null;
                }

                if ((! is_int($identifier) && ! is_string($identifier)) || (string) $identifier === '') {
                    throw ValidationException::withMessages(['_record' => Localization::get('filament-forms::validation.invalid_identifier')]);
                }
                $record = $this->modifyQueryUsing === null && $this->modifyRecordsUsing === null
                    ? $context->editSnapshot?->lockedItem($parent, $relationship, $identifier)
                    : null;
                // Apply the selector outside any `orWhere()` clauses on the relationship.
                $record ??= $query->getQuery()
                    ->withGlobalScope('filament_record', static fn (Builder $query) => $query->whereKey($identifier))
                    ->first();

                if ($record === null) {
                    if ($collection !== null && $context->editSnapshot?->hadItem($collection, $context->state, $selector, $identifier)) {
                        throw new EditConflict;
                    }

                    throw (new ModelNotFoundException)->setModel($this->model, [$identifier]);
                }
            } elseif ($context->editSnapshot !== null && ! $context->editSnapshot->locking) {
                $record = $context->editSnapshot->reveal('', $parent, $relationship, fn (): array => $this->loadedRecords($context, $query))[0] ?? null;
            } else {
                if ($context->editSnapshot?->locking) {
                    $query->lockForUpdate();
                }
                $record = $query instanceof BelongsTo ? ($this->loadedRecords($context, $query)[0] ?? null) : $query->first();
            }

            if ($record !== null) {
                $record = $this->checkedRecord($record);
                $this->authorize($this->recordContext($context, $record), Operation::Read);
            }

            return $record;
        }, $this->relationshipIdentity ?? $this);
    }

    /** @return array<array-key, mixed> */
    public function load(Context $context, ?EditSnapshot $snapshot = null, ?FormState $shape = null): array
    {
        $record = $context->getSubject($this->model);

        return $record === null ? [] : $this->loadRecord($context->withSubjectScope(null)->at($shape === null ? new FormState : clone $shape), $this->checkedRecord($record), $snapshot);
    }

    /**
     * @internal
     *
     * @param  Closure(): SubmissionResponse  $submit
     * @return SubmissionResponse
     */
    public function edit(Context $context, Closure $submit): array
    {
        $record = $this->checkedRecord($context->getSubject($this->model));
        $connection = $record->getConnection();
        $nested = $connection->transactionLevel() > 0;

        try {
            return $this->transaction($context, $connection, function () use ($context, $record, $submit): array {
                $fresh = $this->editRecords?->resolveActionRecord($this->recordKey($record), $this->editRecords->scopedQuery(), lock: true) ?? $context->newQuery($record)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                if ($fresh instanceof Model) {
                    ParentRelationship::keepLink($record, $fresh);
                }

                $writing = $context->writingSubjects();
                $writing->replaceSubject($fresh);
                $writing->publishSubjects();
                $this->authorizeContext($context);
                $this->authorize($context, Operation::Update);

                return $submit();
            });
        } catch (EditConflict) {
            return ['conflict' => ['reason' => 'structure', 'fields' => []]];
        } catch (DeadlockException $exception) {
            if ($nested) {
                throw $exception;
            }

            // SQLite may reject the write after the comparison. Don't replay the application's saver.
            return ['conflict' => ['fields' => []]];
        }
    }

    /**
     * @internal
     *
     * @return list<Model>
     */
    public function getDisplayRecords(Context $context, Model $parent, string $name): array
    {
        $relationship = $this->relationship($context, $parent, ['name' => $name, 'many' => true, 'mapping' => $this]);
        $records = $this->loadedRecords($context, $relationship);

        foreach ($records as $record) {
            $this->authorize($this->recordContext($context, $record), Operation::Read);
        }

        return $records;
    }

    /** @internal */
    public function loadField(Context $context, FormState $state, ResolvedComponent $entry, bool &$exists, ?EditSnapshot $snapshot = null): mixed
    {
        /** @var Field $field */
        $field = $entry->component;
        $context = $entry->context($context, $state, resolvingSchema: true)->withSubjectScope($entry->persistenceOwner);
        $record = $context->getSubject();
        $exists = false;

        if (! $record instanceof Model) {
            return null;
        }

        if (($association = $field->getAssociation()) !== null) {
            $loaded = $this->loadAssociation($association, $context, $record);
            $exists = $loaded !== null;

            return $loaded['value'] ?? null;
        }

        if ($field->loadsStateFromRelationships()) {
            $exists = true;

            return $field->loadStateFromRelationships($context, $record);
        }
        $configuration = $field->getRelationship($record::class);

        if ($configuration !== null && $field->getItemSchema() !== null) {
            $mapping = $configuration['mapping']->withSchema($field, $entry->isServerHidden($context, $context->state));
            $mapping->maySubmitWhenHidden = $entry->maySubmitWhenHidden();
            $relationship = $this->relationship($context, $record, [...$configuration, 'many' => true, 'mapping' => $mapping]);
            $exists = true;
            $items = [];
            $location = EditSnapshot::canonical($entry, $state);

            if ($snapshot?->locking) {
                $relationship->lockForUpdate();
            }
            $load = static fn (): array => $mapping->loadedRecords($context, $relationship);
            $records = $context->editSnapshot?->reveal($location, $record, $configuration['name'], $load) ?? $load();

            if ($snapshot !== null) {
                [$owner, $relative] = EditSnapshot::relationshipOwner($entry, $state);

                if ($owner !== null) {
                    $snapshot->relationship($owner, $location, $record, $configuration['name'], $relative, $records, true, null);
                }
            }

            foreach ($records as $item) {
                $item = $mapping->checkedRecord($item);
                $here = $context->at($context->state, FormState::relative($context->getContainer(), $field->getName() . '.' . count($items)))
                    ->withItem((string) count($items), count($items));
                $items[] = [...$mapping->loadRecord($here, $item, $snapshot, EditSnapshot::item($location, $item->getKey())), '_record' => $item->getKey()];
            }

            return $items;
        }

        if (! $this->canReadAttribute($record, $field->getAttribute())) {
            return null;
        }
        $exists = $record->hasAttribute($field->getAttribute());

        return $exists ? $record->getAttribute($field->getAttribute()) : null;
    }

    /** @param array<string, bool> $submitted */
    public function save(Context $context, FormState $source, Tree $tree, array $submitted, ?Change $change = null): void
    {
        $record = $context->getSubject($this->model);
        $scopes = $this->submittedScopes($tree, $submitted);
        $connection = $this->newModel()->getConnection();
        // An application's change takes precedence. Work after the commit, such as `afterSave()`, isn't part of this one.
        $change = app(CurrentChange::class)->change ? null : $change;

        $saved = $this->transaction($context, $connection, function () use ($context, $record, $connection, $source, $tree, $scopes, $change): Model {
            $write = function () use ($context, $record, $connection, $source, $tree, $scopes): Model {
                $saved = $this->write($context->withSubjectScope(null), $record === null ? null : $this->checkedRecord($record), $context->state->all(), $connection, $tree, source: $context->at(clone $source), submitted: $scopes);

                if ($this->beforeCommit !== null) {
                    ($this->beforeCommit)($saved);
                }

                return $saved;
            };
            $saved = $change ? $change->run($write) : $write();

            if ($this->afterSave !== null) {
                $after = $this->recordContext($context->withSubjectScope(null), $saved);
                $tenant = $after->request->attributes->get('filament.tenant');
                $connection->afterCommit(function () use ($after, $tenant): void {
                    // An outer transaction may commit after the tenant middleware has returned.
                    $restoreTenant = $tenant !== null && ! $after->request->attributes->has('filament.tenant');

                    if ($restoreTenant) {
                        abort_unless(request() === $after->request, 403);
                        $after->request->attributes->set('filament.tenant', $tenant);
                    }

                    try {
                        $after->evaluate($this->afterSave);
                    } catch (ValidationException $exception) {
                        if ($after->wireRequest !== null) {
                            throw $exception;
                        }

                        throw new AfterSaveException('The record was saved but an after-commit callback failed.', previous: $exception);
                    } finally {
                        if ($restoreTenant) {
                            $after->request->attributes->remove('filament.tenant');
                        }
                    }
                });
            }

            return $saved;
        });

        $context->replaceSubject($saved);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transaction(Context $context, Connection $connection, Closure $callback): mixed
    {
        $committed = false;

        try {
            return $connection->transaction(static function () use ($connection, $callback, &$committed): mixed {
                // Laravel stages nested callbacks before their parent's. Stage this signal before writes like `saveOrFail()`.
                $connection->transaction(static function (Connection $connection) use (&$committed): void {
                    $connection->afterCommit(static function () use (&$committed): void {
                        $committed = true;
                    });
                });

                return $callback();
            });
        } catch (Throwable $exception) {
            if (! $committed) {
                $context->request->attributes->remove('filament.savedForm');

                throw $exception;
            }

            if ($exception instanceof AfterSaveException) {
                throw $exception;
            }

            throw new AfterSaveException('The record was saved but an after-commit callback failed.', previous: $exception);
        }
    }

    /** @internal */
    public function getGeneration(Context $context): string | int | null
    {
        if ($this->generationUsing === null) {
            $record = $context->getSubject();

            return $record instanceof Model ? $this->editRecords?->resource?->getGeneration($record) : null;
        }
        $generation = $context->evaluate($this->generationUsing);

        if (! is_int($generation) && ! is_string($generation)) {
            throw new LogicException('`generationUsing()` must return a string or integer.');
        }

        return $generation;
    }

    /** @return array<array-key, mixed> */
    protected function loadRecord(Context $parent, Model $record, ?EditSnapshot $snapshot = null, string $owner = '', ?string $binding = null): array
    {
        $context = $this->recordContext($parent, $record);
        $this->authorize($context, Operation::Read);
        $mapping = $this->mapping($context, $record);

        if ($snapshot !== null) {
            $snapshot->record($binding ?? $owner, $record, $this->getGeneration($context));

            if ($mapping['withheldSchema']) {
                $this->hasWithheldSchema = true;
            } elseif ($owner !== '' && $mapping['dynamicSchema']) {
                // Defaults and fill transformations can reveal descendants only when reconstructing a removed row.
                $this->captureDescendants($context->at(clone $context->state, $context->getContainer()), $record, $snapshot, $binding ?? $owner, $mapping['relationships']);
            }
        }
        $recordContext = $context;
        $context = $context->withoutItem();
        $values = [];

        foreach ($mapping['attributes'] as $path => $column) {
            if ($record->hasAttribute($column)) {
                Arr::set($values, $path, $record->getAttribute($column));
            }
        }

        foreach ($mapping['associations'] as $path => $association) {
            if (isset($association['loaded'])) {
                $loaded = $association['loaded'];
                $snapshot?->association($binding ?? $owner, $path, $loaded['name'], $loaded['keys']);
                Arr::set($values, $path, $loaded['value']);
            }
        }

        foreach ($mapping['relationshipFields'] as $path => $field) {
            if (isset($field['loaded'])) {
                Arr::set($values, $path, $field['loaded']['value']);
            }
        }

        foreach ($mapping['relationships'] as $path => $configuration) {
            $relationship = $this->relationship($context, $record, $configuration);
            $mapping = $configuration['mapping'];
            $location = FormState::relative($owner, $path);

            if ($snapshot?->locking) {
                $relationship->lockForUpdate();
            }
            $load = static fn (): array => $mapping->loadedRecords($context, $relationship);
            $records = $context->editSnapshot?->reveal($configuration['many'] ? $location : '', $record, $configuration['name'], $load) ?? $load();
            $children = null;

            if ($configuration['many'] && $snapshot?->locking && $mapping->modifyQueryUsing === null && $mapping->modifyRecordsUsing === null) {
                $snapshot->indexLockedItems($record, $configuration['name'], $records);
            }

            if ($snapshot !== null && $owner !== '' && ($mapping->modifyQueryUsing !== null || $mapping->modifyRecordsUsing !== null)) {
                // Removing the parent deletes even the rows its repeater filters out.
                $all = $this->relationship($context, $record, $configuration, modified: false);

                if ($snapshot->locking) {
                    $all->lockForUpdate();
                }
                $all->orderBy($all->getRelated()->getQualifiedKeyName());
                $children = array_values($all->get()->all());
            }

            // Evaluate visibility in the collection's schema after loading later siblings.
            if ($configuration['many'] && ! $mapping->schemasHidden && $mapping->schema instanceof Field && $mapping->schema->getHiddenExpression() === null) {
                $container = rtrim(substr($path, 0, -strlen($mapping->schema->getName())), '.');
                $mapping->schemasHidden = $mapping->schema->isHidden($context->inside($container)
                    ->withSubjectScope($mapping->collectionSubject)->withEntryScope($mapping->entryScope));
            }

            // A filter may hide every row. Check its fixed schema before reconstructing any of them.
            if ($children !== null && $children !== [] && $mapping->schemasHidden) {
                $mapping->hasWithheldSchema = $mapping->mapping()['withheldSchema'];
            }
            $childBinding = $snapshot?->relationship($binding ?? $owner, $location, $record, $configuration['name'], $path, $records, $configuration['many'], $mapping->hasWithheldSchema ? null : $children);

            if (! $mapping->hasWithheldSchema && $children !== null && $childBinding !== null) {
                $visible = array_column($records, $relationship->getRelated()->getKeyName());

                foreach ($children as $index => $child) {
                    if (! in_array($child->getKey(), $visible, true)) {
                        $mapping->captureDeletion($context, $child, $snapshot, $childBinding, $path, $configuration['many'] ? $index : null);
                    }
                }
            }

            if ($configuration['many']) {
                $items = [];

                foreach ($records as $item) {
                    $item = $mapping->checkedRecord($item);
                    $here = $context->at($context->state, FormState::relative($context->getContainer(), $path . '.' . count($items)))
                        ->withItem((string) count($items), count($items));
                    $items[] = [...$mapping->loadRecord($here, $item, $snapshot, EditSnapshot::item($location, $item->getKey())), '_record' => $item->getKey()];
                }
                Arr::set($values, $path, $items);
            } else {
                $item = $records[0] ?? null;
                $here = $context->at($context->state, FormState::relative($context->getContainer(), $path));
                $child = $item === null ? null : $mapping->loadRecord($here, $item, $snapshot, $location, $childBinding);
                // A layout can already have filled fields under the same path from another owner.
                $existing = Arr::get($values, $path);
                Arr::set($values, $path, is_array($existing) ? array_replace_recursive($existing, $child ?? []) : $child);
            }

            // Only fingerprint an unverifiable child set at lock. Its missing baseline proof
            // protects the owner without ever evaluating a hidden relationship's callbacks.
            if ($snapshot?->locking && $mapping->hasWithheldSchema) {
                $snapshot->relationship($binding ?? $owner, $location, $record, $configuration['name'], $path, $records, $configuration['many'], $children ?? $records);
            }
        }

        if ($this->mutateDataBeforeFillUsing !== null) {
            $values = $recordContext->evaluate($this->mutateDataBeforeFillUsing, parameters: ['data' => $values]);

            if (! is_array($values)) {
                throw new LogicException('`mutateDataBeforeFillUsing()` must return an array.');
            }
        }

        return $values;
    }

    /**
     * @param  OwnedRelationship | BelongsTo<Model, Model>  $relationship
     * @return list<Model>
     */
    protected function loadedRecords(Context $context, HasOneOrMany | BelongsTo $relationship): array
    {
        if ($relationship instanceof BelongsTo && ($relationship->getParentKey() === null || $this->model === Model::class)) {
            return [];
        }

        if (! self::holdsMany($relationship)) {
            $records = $relationship->limit(1)->get();
        } else {
            if ($this->orderColumn !== null) {
                $relationship->reorder($relationship->getRelated()->qualifyColumn($this->orderColumn));
            }
            $records = $relationship->orderBy($relationship->getRelated()->getQualifiedKeyName())->get();
        }

        $scopedKeys = null;

        if ($this->modifyRecordsUsing !== null) {
            if ($this->tenantOwnership($context->request) !== null) {
                $scopedKeys = [];

                foreach ($records as $record) {
                    $scopedKeys[$this->recordKey($this->checkedRecord($record))] = true;
                }
            }

            $records = app()->call($this->modifyRecordsUsing, ['records' => $records]);
        }

        if (! is_iterable($records)) {
            throw new LogicException('`modifyRecordsUsing()` must return the records.');
        }
        $loaded = [];

        foreach ($records as $record) {
            $record = $this->checkedRecord($record);
            abort_if($scopedKeys !== null && ! isset($scopedKeys[$this->recordKey($record)]), 404);
            $loaded[] = $record;
        }

        return $loaded;
    }

    /** @return BelongsTo<Model, Model> | BelongsToMany<Model, Model> */
    private function association(Association $field, Context $context, Model $parent): BelongsTo | BelongsToMany
    {
        $relationship = $field->getOptionRelationship($context, $parent);

        if ($relationship->getRelated()->getConnection() !== $parent->getConnection()) {
            throw new LogicException('The persistence tree must use one native database connection.');
        }

        return $relationship;
    }

    /** @return LoadedAssociation | null */
    private function loadAssociation(Association $field, Context $context, Model $parent): ?array
    {
        $relationship = $this->association($field, $context, $parent);

        if ($relationship instanceof BelongsTo && ! $this->canReadAttribute($parent, $relationship->getForeignKeyName())) {
            return null;
        }
        $keys = $field->getLinkedOptionKeys($context, $relationship);

        return [
            'name' => $relationship->getRelationName(),
            'keys' => $relationship instanceof BelongsTo ? $parent->getRawOriginal($relationship->getForeignKeyName()) : $keys,
            'value' => $relationship instanceof BelongsTo ? ($keys[0] ?? null) : ($keys ?? []),
        ];
    }

    /**
     * @param  BelongsToMany<Model, Model>  $relationship
     * @param  list<int|string>  $keys
     */
    private function syncAssociation(Association $field, Context $context, Model $saved, BelongsToMany $relationship, array $keys): void
    {
        // Eloquent appends the parent key after pivot predicates without grouping them.
        foreach ($relationship->newPivotQuery()->wheres as $where) {
            if (is_array($where) && ($where['boolean'] ?? null) === 'or') {
                throw new LogicException('Group `orWherePivot()` conditions inside `wherePivot()` to restrict writes to the parent.');
            }
        }

        $linked = $field->getLinkedOptionKeys($context, $relationship);

        if ($linked === null) {
            return;
        }

        $pivot = $field->getPivotData($context);
        $reserved = array_map(strtolower(...), [$relationship->getForeignPivotKeyName(), $relationship->getRelatedPivotKeyName()]);

        foreach (array_keys($pivot) as $column) {
            if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $column) !== 1 || in_array(strtolower($column), $reserved, true)) {
                throw new LogicException('`pivotData()` requires native columns other than the relationship keys.');
            }
        }

        $removed = array_diff($linked, $keys);

        if ($removed !== [] && $relationship->detach($removed) !== count($removed)) {
            throw new SaveRejectedException('The pivot rejected the removal.');
        }

        // Native sync compares keys loosely and ignores cancelled custom pivot saves.
        $added = array_diff($keys, $linked);
        $retained = $pivot === [] ? [] : array_intersect($keys, $linked);

        if ($relationship->getPivotClass() === Pivot::class) {
            if ($added !== []) {
                $relationship->attach(array_values($added), $pivot);
            }

            foreach ($retained as $key) {
                $relationship->newPivotStatementForId($key)->lockForUpdate()->sole();
                $relationship->updateExistingPivot($key, $pivot);
            }
        } else {
            foreach ($added as $key) {
                $link = $relationship->newPivot([
                    $relationship->getForeignPivotKeyName() => $saved->getAttribute($relationship->getParentKeyName()),
                    $relationship->getRelatedPivotKeyName() => $key,
                ]);

                if (! $link->fill($pivot)->save()) {
                    throw new SaveRejectedException('The pivot rejected the attachment.');
                }
            }

            foreach ($retained as $key) {
                $link = $relationship->newExistingPivot((array) $relationship->newPivotStatementForId($key)->sole());

                if ($link->fill($pivot)->isDirty() && ! $link->save()) {
                    throw new SaveRejectedException('The pivot rejected the update.');
                }
            }
            $relationship->touchIfTouching();
        }
        $saved->unsetRelation($relationship->getRelationName());
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  OwnedRelationship | null  $owner
     * @param  array<string, array<string, array<int, bool>>>  $submitted
     */
    protected function write(Context $parent, ?Model $record, array $data, Connection $connection, ?Tree $tree, ?HasOneOrMany $owner = null, ?Context $source = null, array $submitted = [], ?int $position = null): Model
    {
        $context = $this->recordContext($parent->at(new FormState($data)), $record);
        $this->authorize($context, $record === null ? Operation::Create : Operation::Update);
        $submittedData = $data;

        if (($mutate = $record === null ? $this->mutateDataBeforeCreateUsing : $this->mutateDataBeforeSaveUsing) !== null) {
            $data = $context->evaluate($mutate, parameters: ['data' => $data]);

            if (! is_array($data)) {
                throw new LogicException('A persistence data mutation must return an array.');
            }
            $context = $this->recordContext($parent->at(new FormState($data)), $record);
        }
        $schemaSource = $source?->withEntryScope($context->getEntryScope()) ?? $context;
        $source = $schemaSource->withoutItem();
        $mapping = $tree === null ? $this->mapping($schemaSource->withSubjectScope($context->getSubjectScope())) : $this->resolvedMapping($tree, $source, $submitted);
        $conditions = [];
        $links = [];
        $target = $record ?? ($this->newRecord === null ? $this->newModel() : clone $this->newRecord);

        foreach ($mapping['relationships'] as $path => $configuration) {
            $columns = $configuration['mapping']->linkColumns;

            if ($columns !== [] && Arr::has($data, $path)) {
                foreach ($columns as $column) {
                    if ($column === $target->getKeyName() || $column === $owner?->getForeignKeyName() || in_array($column, $mapping['attributes'], true) || array_key_exists($column, $this->values)) {
                        throw new LogicException('A linked layout requires its own foreign key columns.');
                    }
                    abort_unless($this->canReadAttribute($target, $column), 404);
                }
                $links[$path] = $target->only($columns);
            }

            if ($record !== null && $context->editSnapshot !== null && Arr::has($data, $path)) {
                $checked = $context->editSnapshot->loaded($record, $configuration['name'], $path);

                if ($checked === null) {
                    throw new EditConflict;
                }

                // The submitted schema can select a different filter without changing the repeater's path.
                if ($configuration['many'] && $configuration['mapping']->dynamicRelationship) {
                    $relationship = $this->relationship($context, $record, $configuration);
                    $relationship->lockForUpdate();
                    $selected = $configuration['mapping']->loadedRecords($context, $relationship);
                    $key = $configuration['mapping']->recordKey(...);

                    if (array_map($key, $selected) !== array_map($key, $checked)) {
                        throw new EditConflict;
                    }
                }
            }

            if ($submittedData !== $data && $context->editSnapshot?->changesRelationship(FormState::relative($source->getContainer(), $path), Arr::get($submittedData, $path), Arr::get($data, $path))) {
                throw new EditConflict;
            }

            if (! $configuration['many'] && Arr::has($data, $path)) {
                $conditions[$path] = $context->editSnapshot?->condition($configuration['mapping']->relationshipLocation) ?? $configuration['condition']();
            }
        }

        $ownership = $this->tenantOwnership($context->request);
        $foreignKeys = [];
        $pivots = [];

        foreach ($mapping['associations'] as $path => ['field' => $field, 'context' => $here]) {
            if (! Arr::has($data, $path) || $context->editSnapshot?->preserves(FormState::relative($source->getContainer(), $path))) {
                continue;
            }

            $relationship = $this->association($field, $here, $target);

            if ($relationship instanceof BelongsToMany) {
                $pivots[$path] = [$field, $here];

                continue;
            }

            $column = $relationship->getForeignKeyName();

            if (! $this->canReadAttribute($target, $column)) {
                continue;
            }
            $keys = $field->getAuthorizedOptionKeys($here, $relationship, Arr::get($data, $path), FormState::relative($source->getContainer(), $path));

            if ($column === $target->getKeyName() || $column === $owner?->getForeignKeyName()) {
                throw new LogicException('An association cannot change the record key or its owner.');
            }

            // A link the user cannot see is not an empty selection they can clear.
            if ($record !== null && $relationship->getParentKey() !== null && $field->getLinkedOptionKeys($here, $relationship) === []) {
                continue;
            }
            $foreignKeys[$column] = [$keys[0] ?? null, $relationship->getRelationName()];
        }

        if ($this->saveUsing !== null) {
            // The saver can mutate and return the very same model instance.
            $original = $record === null ? null : clone $record;
            $saved = $this->checkedRecord($context->evaluate($this->saveUsing, parameters: ['data' => $data]), $connection);

            if ($original !== null && ! $saved->is($original)) {
                throw new LogicException('`saveUsing()` must return the record being edited.');
            }

            // A custom saver can set its own foreign key, including on a newly created record.
            foreach ($foreignKeys as $column => [$key, $name]) {
                if ($saved->getAttribute($column) === $original?->getAttribute($column)) {
                    $saved->setAttribute($column, $key);
                    $saved->unsetRelation($name);
                }
            }

            if ($foreignKeys !== [] && $saved->isDirty(array_keys($foreignKeys)) && ! $saved->save()) {
                throw new SaveRejectedException('The model rejected the persistence write.');
            }
        } else {
            $saved = $record === null ? $target : clone $record;
            $this->checkedRecord($saved, $connection, mustExist: false);

            foreach ($mapping['attributes'] as $path => $column) {
                // A filled value can be lossy. Keep the locked attribute rather than round-tripping it.
                if (Arr::has($data, $path) && ! $context->editSnapshot?->preserves(FormState::relative($source->getContainer(), $path))) {
                    if ($column === $saved->getKeyName()) {
                        throw new LogicException('The primary key cannot be a writable persistence attribute.');
                    }
                    $saved->setAttribute($column, Arr::get($data, $path));
                }
            }

            foreach ($foreignKeys as $column => [$key, $name]) {
                $saved->setAttribute($column, $key);
                $saved->unsetRelation($name);
            }

            foreach ($this->values as $column => $value) {
                $saved->setAttribute($column, $context->evaluate($value));
            }

            if ($this->orderColumn !== null && $position !== null) {
                $saved->setAttribute($this->orderColumn, $position);
            }

            if ($record !== null) {
                $ownership?->associate($saved);
            }

            if ($record === null && $this->createUsing !== null) {
                $saved = $this->checkedRecord($context->evaluate($this->createUsing, parameters: ['data' => $data, 'subject' => $saved]), $connection);
            } elseif (! ($record === null && $owner !== null ? $owner->save($saved) : $saved->save())) {
                throw new SaveRejectedException('The model rejected the persistence write.');
            }
        }

        $ownership?->check($saved);

        if ($owner !== null) {
            $owner->whereKey($saved->getKey())->firstOrFail();
        }

        if ($this->saveUsing !== null && $this->orderColumn !== null && $position !== null) {
            $saved->setAttribute($this->orderColumn, $position);

            if (! $saved->save()) {
                throw new LogicException('The model rejected the persistence order write.');
            }

            $ownership?->check($saved);
            $owner?->whereKey($saved->getKey())->firstOrFail();
        }
        $context = $this->recordContext($parent->at(new FormState($data)), $saved);

        foreach ($pivots as $path => [$field, $here]) {
            $here = $here->withSubjectScope($context->getSubjectScope());
            $relationship = $this->association($field, $here, $saved);

            if (! $relationship instanceof BelongsToMany) {
                throw new LogicException('The association changed while saving the record.');
            }
            $keys = $field->getAuthorizedOptionKeys($here, $relationship, Arr::get($data, $path), FormState::relative($source->getContainer(), $path));
            $this->syncAssociation($field, $here, $saved, $relationship, $keys);
        }

        if ($pivots !== []) {
            $ownership?->check($saved);
        }

        foreach ($mapping['relationshipFields'] as $path => ['field' => $field, 'context' => $here]) {
            if (Arr::has($data, $path) && ! $context->editSnapshot?->preserves(FormState::relative($source->getContainer(), $path))) {
                $field->saveRelationships($here->withSubjectScope($context->getSubjectScope()), $saved, Arr::get($data, $path));
            }
        }

        if (($after = $record === null ? $this->afterCreate : $this->afterUpdate) !== null) {
            $context->evaluate($after, parameters: ['data' => $data]);
        }

        // A sibling may create or move a record into another repeater's filter during this save.
        $pending = [];

        foreach ($mapping['relationships'] as $path => $configuration) {
            if (Arr::has($data, $path)) {
                $records = $context->editSnapshot?->loaded($saved, $configuration['name'], $path);
                $pending[$path] = [$configuration, $records ?? $configuration['mapping']->loadedRecords($context, $this->relationship($context, $saved, $configuration))];
            }
        }

        foreach ($pending as $path => [$configuration, $records]) {
            $mapping = $configuration['mapping'];
            $value = Arr::get($data, $path);

            if (! $configuration['many']) {
                if (! $conditions[$path]) {
                    $value = null;
                }
                $existing = $records[0] ?? null;
                $childSource = $source->at($source->state, FormState::relative($source->getContainer(), $path));

                if ($value !== null && ! is_array($value)) {
                    throw ValidationException::withMessages([$path => Localization::get('filament-forms::validation.relationship_object')]);
                }

                $relationship = $this->relationship($context, $saved, $configuration, modified: false);

                if ($relationship instanceof BelongsTo) {
                    // A custom parent save or another field must not redirect the submitted edits.
                    if ($saved->only($mapping->linkColumns) !== $links[$path]) {
                        throw new EditConflict;
                    }

                    if ($context->newQuery($saved)->whereKey($saved->getKey())->where($links[$path])->lockForUpdate()->first() === null) {
                        throw new SaveRejectedException('The stored relationship changed before saving.');
                    }

                    if ($existing === null && array_any($links[$path], static fn (mixed $key): bool => $key !== null)) {
                        // A filtered, trashed or inaccessible target isn't an empty link.
                        continue;
                    }

                    if ($value === null) {
                        if ($existing === null) {
                            continue;
                        }
                        $relationship->dissociate();
                    } else {
                        if ($relationship instanceof MorphTo && $existing === null) {
                            $model = $configuration['relatedModel']();

                            if ($model === null) {
                                continue;
                            }
                            $mapping = $mapping->withModel($model);
                            $mapping->validate(true, $connection);
                        }

                        $linked = $mapping->write($context, $existing, $value, $connection, $tree, null, $childSource, $submitted);

                        if ($existing === null || ! $relationship instanceof MorphTo) {
                            $relationship->associate($linked);
                        } else {
                            // Keep the stored morph alias when updating a custom owner key.
                            $saved->setAttribute($relationship->getForeignKeyName(), $linked->getAttribute($relationship->getOwnerKeyName()));
                        }

                        if ($relationship->getParentKey() === null) {
                            throw new SaveRejectedException('The linked record has no owner key.');
                        }
                    }

                    // A model event or database trigger can discard the association without failing the save.
                    $expected = $saved->only($mapping->linkColumns);

                    if (($saved->isDirty($mapping->linkColumns) && ! $saved->save())
                        || $context->newQuery($saved)->whereKey($saved->getKey())->where($expected)->lockForUpdate()->first() === null) {
                        throw new SaveRejectedException('The parent rejected the relationship change.');
                    }

                    if ($value !== null) {
                        $this->relationship($context, $saved, $configuration)->whereKey($linked->getKey())->lockForUpdate()->firstOrFail();
                    }
                } elseif ($value === null) {
                    if ($existing !== null) {
                        $mapping->remove($context, $existing, $connection, $childSource);
                    }
                } else {
                    $mapping->write($context, $existing, $value, $connection, $tree, $relationship, $childSource, $submitted);
                }

                continue;
            }

            if (! is_array($value) || ! array_is_list($value)) {
                throw ValidationException::withMessages([$path => Localization::get('filament-forms::validation.relationship_list')]);
            }
            $retained = [];
            // Only records the form loaded can be updated or deleted, so a forged `_record` can't reach one that `modifyRecordsUsing()` hides.
            $loaded = [];

            foreach ($records as $existing) {
                $loaded[$mapping->recordKey($existing)] = $existing;
            }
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

            $component = $configuration['component'];
            $repeaterPath = FormState::relative($source->getContainer(), $path);
            $repeaterContext = $source->at($source->state, $repeaterPath);
            // A submission can't drop or reorder saved items past the repeater's settings, as its own methods can't.
            $canDelete = $component instanceof Repeater ? static function (Context $itemContext) use ($component, $repeaterPath): void {
                if (! $component->canDeleteItem($itemContext)) {
                    throw ValidationException::withMessages([$repeaterPath => Localization::get('filament-forms::validation.cannot_delete')]);
                }
            } : null;

            if ($component instanceof Repeater && $mapping->orderColumn !== null && ! $component->canReorderItems($repeaterContext)) {
                $submittedOrder = array_values(array_filter(
                    array_map(static fn (mixed $item): ?string => is_array($item) && (is_int($item['_record'] ?? null) || is_string($item['_record'] ?? null)) ? (string) $item['_record'] : null, $value),
                    static fn (?string $selector): bool => $selector !== null && isset($loaded[$selector]),
                ));

                if ($submittedOrder !== array_values(array_filter(array_map(strval(...), array_keys($loaded)), static fn (string $key): bool => in_array($key, $submittedOrder, true)))) {
                    throw ValidationException::withMessages([$repeaterPath => Localization::get('filament-forms::validation.cannot_reorder')]);
                }
            }

            foreach ($value as $index => $item) {
                if (! is_array($item)) {
                    throw ValidationException::withMessages([$path => Localization::get('filament-forms::validation.related_item')]);
                }
                $selector = $item['_record'] ?? null;
                unset($item['_record']);
                $existing = null;

                if ($selector !== null) {
                    if ((! is_int($selector) && ! is_string($selector)) || (string) $selector === '') {
                        throw ValidationException::withMessages(['_record' => Localization::get('filament-forms::validation.invalid_identifier')]);
                    }
                    $existing = $loaded[(string) $selector] ?? throw (new ModelNotFoundException)->setModel($mapping->model, [$selector]);

                    if (isset($retained[$mapping->recordKey($existing)])) {
                        throw ValidationException::withMessages(['_record' => Localization::get('filament-forms::validation.duplicate_record')]);
                    }
                }
                $sourceKey = $selector === null ? ($newKeys[$newPosition++] ?? null) : ($byRecord[(string) $selector] ?? null);
                $itemKey = $sourceKey ?? '_created_' . $index;

                while ($sourceKey === null && array_key_exists($itemKey, $sources)) {
                    $itemKey .= '_';
                }
                $childPath = FormState::relative($source->getContainer(), $path . '.' . $itemKey);

                if ($existing !== null && $context->editSnapshot?->adopted($childPath)) {
                    // An item added by another editor was never part of this draft.
                    $retained[$mapping->recordKey($existing)] = true;

                    continue;
                }
                $childSource = $source->at(clone $source->state, $childPath)->withItem((string) $itemKey, $sourcePositions[$sourceKey] ?? $index);

                if ($sourceKey === null) {
                    $childSource->state->set($childPath, $item);
                }
                $collection = $this->relationship($context, $saved, $configuration, modified: false);

                if (! $collection instanceof HasMany && ! $collection instanceof MorphMany) {
                    throw new LogicException('A collection requires a HasMany or MorphMany relationship.');
                }
                $child = $mapping->write($context, $existing, $item, $connection, $sourceKey === null ? null : $tree, $collection, $childSource, $submitted, $index + 1);
                $retained[$mapping->recordKey($child)] = true;
            }

            foreach (array_values($loaded) as $index => $existing) {
                if (! isset($retained[$mapping->recordKey($existing)])) {
                    $sourceKey = $byRecord[$mapping->recordKey($existing)] ?? null;
                    $itemKey = $sourceKey ?? '_removed_' . $mapping->recordKey($existing);

                    while ($sourceKey === null && array_key_exists($itemKey, $sources)) {
                        $itemKey .= '_';
                    }
                    $childSource = $source->at($source->state, FormState::relative($source->getContainer(), $path . '.' . $itemKey))
                        ->withItem((string) $itemKey, $sourcePositions[$sourceKey] ?? $index);
                    $mapping->remove($context, $existing, $connection, $childSource, $canDelete);
                }
            }
        }

        return $saved;
    }

    private function captureDeletion(Context $parent, Model $record, EditSnapshot $snapshot, string $location, string $path, ?int $index): void
    {
        if ($index !== null) {
            $key = '_removed_' . $this->recordKey($record);
            $parent = $parent->withItem($key, $index);
            $path .= '.' . $key;
            $location = EditSnapshot::item($location, $record->getKey());
        }
        $context = $this->recordContext($parent->at(clone $parent->state, FormState::relative($parent->getContainer(), $path)), $record);
        $this->captureDescendants($context, $record, $snapshot, $location);
    }

    /** @param array<string, mixed> $visible */
    private function captureDescendants(Context $context, Model $record, EditSnapshot $snapshot, string $location, array $visible = []): void
    {
        $relationships = array_diff_key($this->deletionRelationships($context, $record), $visible);
        $context = $context->withoutItem();

        foreach ($relationships as $relative => $configuration) {
            $query = $this->relationship($context, $record, $configuration, modified: false);

            if ($snapshot->locking) {
                $query->lockForUpdate();
            }
            $query->orderBy($query->getRelated()->getQualifiedKeyName());
            $children = array_values($query->get()->all());
            $childLocation = FormState::relative($location, $relative);
            $binding = $snapshot->relationship($location, $childLocation, $record, $configuration['name'], $relative, null, $configuration['many'], $children);

            foreach ($children as $position => $child) {
                $configuration['mapping']->captureDeletion($context, $child, $snapshot, $binding, $relative, $configuration['many'] ? $position : null);
            }
        }
    }

    /** @return Relationships */
    private function deletionRelationships(Context $context, Model $record): array
    {
        $context->state->set($context->getContainer(), []);

        for ($pass = 0; $pass < 32; $pass++) {
            $before = $context->state->all();
            $mapping = $this->mapping($context, $record, reconstruct: true);

            if ($context->state->all() === $before) {
                return array_filter($mapping['relationships'], static fn (array $configuration): bool => $configuration['mapping']->linkColumns === []);
            }
        }

        throw new LogicException("The reconstructed record's schema did not stabilize.");
    }

    /**
     * @param  (Closure(Context): void) | null  $canDelete  Throws when the removed item, refilled from its record, may not be deleted.
     */
    protected function remove(Context $parent, Model $record, Connection $connection, ?Context $source = null, ?Closure $canDelete = null): void
    {
        $this->checkedRecord($record, $connection);
        $source ??= $parent;
        $context = $this->recordContext($source->at(clone $source->state, $source->getContainer())->withSubjectScope($parent->getSubjectScope()), $record);
        $this->authorize($context, Operation::Delete);
        $relationships = $this->deletionRelationships($context, $record);

        if ($canDelete !== null) {
            $canDelete($context);
        }
        $context = $context->withoutItem();

        foreach ($relationships as $path => $configuration) {
            // Deleting a record deletes all its children, including those the relationship's query filters out.
            $children = $context->editSnapshot?->loaded($record, $configuration['name'], $path, deleting: true);

            if ($children === null && $context->editSnapshot !== null) {
                throw new EditConflict;
            }

            foreach ($children ?? $this->relationship($context, $record, $configuration, modified: false)->get() as $index => $child) {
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

        if ($this->afterDelete !== null) {
            $context->evaluate($this->afterDelete);
        }
    }

    private function tenantOwnership(Request $request): ?TenantOwnership
    {
        return $request->attributes->has('filament.tenant')
            ? Panel::fromRequest($request)->getTenantOwnershipForModel($this->model, $request)
            : null;
    }

    protected function authorize(Context $context, Operation $operation): void
    {
        if ($this->authorizeUsing === null) {
            throw new LogicException('ModelPersistence requires explicit authorization.');
        }

        $record = $context->getSubject($this->model);

        // Related reads already apply ownership to the whole relationship query.
        if ($record instanceof Model && ($operation !== Operation::Read || $this->relationshipIdentity === null)) {
            $this->tenantOwnership($context->request)?->check($record, lock: $operation !== Operation::Read);
        }

        $childOperation = $context->editSnapshot !== null && $this->relationshipIdentity !== null && $operation !== Operation::Read;
        $headers = $childOperation ? ['X-Filament-Edit-Refusal' => 'operation'] : [];

        try {
            $result = $context->evaluate($this->authorizeUsing, parameters: ['operation' => $operation]);

            if ($result instanceof Response) {
                $result->authorize();

                return;
            }
            abort_unless($result === true, 403, '', $headers);
        } catch (AuthorizationException $exception) {
            if (! $childOperation) {
                throw $exception;
            }
            abort($exception->status() ?? 403, $exception->getMessage(), $headers);
        }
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
        $native = $this->newModel()->getConnection();

        if ($record->getConnection() !== $native || ($connection !== null && $native !== $connection)) {
            throw new LogicException('The persistence tree must use one native database connection.');
        }

        if ($this->prototype !== null && $record->getTable() !== $this->prototype->getTable()) {
            throw new LogicException('The record must use the mapped model table.');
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
     * @param  array<string, bool>  $submitted
     * @return array<string, array<string, array<int, bool>>>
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

            foreach ($entry->getStateAncestors() as $ancestor) {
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

            if ($relationship !== null || $entry->component->getAssociation() !== null || $entry->component->loadsStateFromRelationships()) {
                if (isset($relationships[$location][$entry->path])) {
                    throw new LogicException('Relationship components must have distinct state paths within their persistence scope.');
                }

                $relationships[$location][$entry->path] = true;
            }

            if (isset($submitted[$entry->location])) {
                $scopes[$location][$container][$index] = $submitted[$entry->location];
            }
        }

        return $scopes;
    }

    /**
     * @param  array<string, array<string, array<int, bool>>>  $submitted
     * @return array{attributes: array<string, string>, associations: Associations, relationshipFields: RelationshipFields, relationships: Relationships}
     */
    protected function resolvedMapping(Tree $tree, Context $source, array $submitted): array
    {
        $attributes = [];
        $associations = [];
        $relationshipFields = [];
        $relationships = [];
        $prefix = $source->getContainer() === '' ? '' : $source->getContainer() . '.';

        foreach ($submitted[$this->relationshipLocation][$source->getContainer()] ?? [] as $index => $provided) {
            $entry = $tree->entries[$index];
            $component = $entry->component;
            $path = substr($entry->path, strlen($prefix));

            if (($relationship = $component->getRelationship($this->prototype ?? $this->model)) !== null) {
                $mapping = $relationship['mapping']->withSchema($component, $component instanceof Field && $entry->isServerHidden($source, $source->state));

                if ($mapping->linkColumns !== [] && (! $provided || $entry->isHidden($source, $source->state) || $entry->isDisabled($source, $source->state))) {
                    continue;
                }

                $mapping->maySubmitWhenHidden = $entry->maySubmitWhenHidden();
                $mapping->relationshipLocation = $entry->location;
                $mapping->dynamicRelationship = $entry->isFromDynamicSchema();
                $mapping->entryScope = $entry->entryScope;
                $relationships[$path] = [
                    'name' => $relationship['name'],
                    'many' => $component instanceof Field && $component->getItemSchema() !== null,
                    'mapping' => $mapping,
                    'component' => $component,
                    'condition' => static fn (): bool => $component->getRelationshipCondition($entry->context($source, $source->state)),
                    'relatedModel' => static fn (): ?string => $component->getRelatedModel($entry->context($source, $source->state)),
                ];
            } elseif ($component instanceof Field && ($association = $component->getAssociation()) !== null) {
                $associations[$path] = ['field' => $association, 'context' => $entry->context($source, $source->state)];
            } elseif ($component instanceof Field && $component->loadsStateFromRelationships()) {
                $relationshipFields[$path] = ['field' => $component, 'context' => $entry->context($source, $source->state)];
            } elseif ($component instanceof Field && $component->isPivotAttribute()) {
                // The related record action saves pivot values on the link.
                continue;
            } elseif ($component instanceof Field) {
                $column = $component->getAttribute();

                if (($target = $source->getSubject()) instanceof Model && ! $this->canReadAttribute($target, $column)) {
                    continue;
                }

                if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $column) !== 1) {
                    throw new LogicException('ModelPersistence requires native attribute names.');
                }
                $attributes[$path] = $column;

                if ($component->savesRelationships()) {
                    $relationshipFields[$path] = ['field' => $component, 'context' => $entry->context($source, $source->state)];
                }
            }
        }

        return ['attributes' => $attributes, 'associations' => $associations, 'relationshipFields' => $relationshipFields, 'relationships' => $relationships];
    }

    /**
     * @param  list<Component> | Schema | null  $schema
     * @param  list<Component>  $slots
     * @return array{attributes: array<string, string>, associations: Associations, relationshipFields: RelationshipFields, relationships: Relationships, dynamicSchema: bool, withheldSchema: bool}
     */
    protected function mapping(?Context $context = null, ?Model $loading = null, array | Schema | null $schema = null, string $container = '', bool $insideAttributeCollection = false, bool $reconstruct = false, bool $hidden = false, bool $disabled = false, bool $schemasHidden = false, array $slots = [], ?SubjectScope $owner = null): array
    {
        $attributes = [];
        $associations = [];
        $relationshipFields = [];
        $relationships = [];
        $dynamicSchema = false;
        $withheldSchema = false;
        $root = $schema === null;
        $owner ??= $context?->getSubjectScope();

        if ($root) {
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
                $dynamicSchema = $this->schema->hasDynamicSchema();
                $withheldSchema = $schemasHidden && ! $reconstruct && ! $resolveItems && $this->schema->hasDynamicSchema();
                // A relationship field's slots belong to the parent record, not to each item.
                $slots = $this->schema instanceof Field ? [] : $this->schema->getSlots();
                $schema = $this->schema instanceof Field
                    ? ($this->schema->getItemSchema($schemaContext) ?? $this->schema->getSchema($schemaContext))
                    : $this->schema->getSchema($schemaContext);
            } else {
                $schema = $this->schema;
            }
        }

        // Slots inherit the owner's scope, independently of its body schema.
        if ($slots !== []) {
            ['attributes' => $attributes, 'associations' => $associations, 'relationshipFields' => $relationshipFields, 'relationships' => $relationships, 'dynamicSchema' => $dynamicSlots] = $this->mapping($context?->withoutItem(), $loading, $slots, $container, $insideAttributeCollection, $reconstruct, $hidden, $disabled, $schemasHidden, owner: $owner);
            $dynamicSchema = $dynamicSchema || $dynamicSlots;
        }

        if ($schema instanceof Schema && $context !== null) {
            $absolute = FormState::relative($context->getContainer(), $container);
            $context = $schema->scopeContext($context, 'persistence:' . $absolute, $absolute)->withoutItem();
        }

        foreach (($schema instanceof Schema ? $schema->getComponents() : $schema) as $component) {
            if ($component instanceof Form || $component instanceof ActionTrigger || ($component instanceof HasDisplayItems && $component->getSlots() === [])) {
                continue;
            }
            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');
            $relationship = $component->getRelationship($loading ?? $this->prototype ?? $this->model);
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

                    if ($children['attributes'] === [] && $children['associations'] === [] && $children['relationshipFields'] === [] && $children['relationships'] === []) {
                        continue;
                    }
                }
                $relationships[$path] = [
                    'name' => $relationship['name'],
                    'many' => $component instanceof Field && $component->getItemSchema() !== null,
                    'mapping' => $mapping,
                    'component' => $component,
                    'condition' => static fn (): bool => $context === null || $component->getRelationshipCondition($component->bindSubjectContext(
                        $context->withSubjectScope($owner)->at(clone $context->state, FormState::relative($context->getContainer(), $container)),
                        'persistence:' . FormState::relative($context->getContainer(), $path),
                    )),
                    'relatedModel' => static fn (): ?string => $here === null ? null : $component->getRelatedModel($here),
                ];

                if (! $component instanceof Field) {
                    continue;
                }
            } elseif ($component instanceof Field && ($association = $component->getAssociation()) !== null) {
                if ($insideAttributeCollection) {
                    throw new LogicException('A relationship cannot be nested inside a collection stored as an attribute.');
                }

                if ($here !== null) {
                    $associations[$path] = ['field' => $association, 'context' => $here];

                    if ($loading !== null) {
                        $loaded = $this->loadAssociation($association, $here, $loading);

                        if ($loaded === null) {
                            continue;
                        }
                        $associations[$path]['loaded'] = $loaded;
                        $absolute = FormState::relative($here->getContainer(), $component->getName());

                        if (! $here->state->has($absolute)) {
                            $value = $loaded['value'];
                            $here->state->set($absolute, $reconstruct ? $component->fillValue($here, $value) : $value);
                        }
                    }
                }
            } elseif ($component instanceof Field && $component->loadsStateFromRelationships()) {
                if ($insideAttributeCollection) {
                    throw new LogicException('A relationship cannot be nested inside a collection stored as an attribute.');
                }

                if ($here !== null) {
                    $relationshipFields[$path] = ['field' => $component, 'context' => $here];

                    if ($loading !== null) {
                        $value = $component->loadStateFromRelationships($here, $loading);
                        $relationshipFields[$path]['loaded'] = ['value' => $value];
                        $absolute = FormState::relative($here->getContainer(), $component->getName());

                        if (! $here->state->has($absolute)) {
                            $here->state->set($absolute, $reconstruct ? $component->fillValue($here, $value) : $value);
                        }
                    }
                }
            } elseif ($component instanceof Field && $component->isPivotAttribute()) {
                // The related record action loads and saves pivot values on the link.
                continue;
            } elseif ($component instanceof Field) {
                if ($insideAttributeCollection && $component->savesRelationships()) {
                    throw new LogicException('A field that saves relationships cannot be nested inside a collection stored as an attribute.');
                }

                if (($items = $component->getItemSchema()) !== null) {
                    $this->mapping(schema: $items, insideAttributeCollection: true);
                }
                $column = $component->getAttribute();

                if ($loading !== null && ! $this->canReadAttribute($loading, $column)) {
                    continue;
                }

                if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $column) !== 1) {
                    throw new LogicException('ModelPersistence requires native attribute names.');
                }
                $attributes[$path] = $column;

                if ($here !== null && $component->savesRelationships()) {
                    $relationshipFields[$path] = ['field' => $component, 'context' => $here];
                }

                if ($context !== null) {
                    $absolute = FormState::relative($context->getContainer(), $path);
                    $here = $context->at($context->state, FormState::relative($context->getContainer(), $container));

                    if ($loading !== null && ! $context->state->has($absolute) && $loading->hasAttribute($column)) {
                        $value = $loading->getAttribute($column);
                        $context->state->set($absolute, $reconstruct ? $component->fillValue($here, $value) : $value);
                    } elseif (($reconstruct || $loading === null) && ! $context->state->has($absolute)) {
                        $context->state->set($absolute, $component->getDefault($here));
                    }
                }
            }
            $childSlots = $component->getSlots();

            if ($component instanceof Field && $childSlots === []) {
                continue;
            }
            $childContext = $context;

            if ($context !== null && $here !== null) {
                // A relationship field keeps its layout's callback subject, but binds its children to the record.
                $absolute = FormState::relative($context->getContainer(), $path);
                $binding = $relationship === null ? $context : $context->withSubjectScope($owner);
                $bound = $component->bindSubjectContext($binding->at(clone $context->state, $here->getContainer()), 'persistence:' . $absolute);
                $here = $here->withSubjectScope(($relationship === null ? $bound : $context)->getSubjectScope())->withEntryScope($bound->getEntryScope());
                $childContext = $bound->at($context->state, $context->getContainer());

                if (! $component instanceof Field) {
                    $childContext = $component->scopeChildren($childContext);
                } elseif (array_any($childSlots, static fn (Component $slot): bool => $slot->hasDynamicSchema())) {
                    // Dynamic slots call `forComponent()` before the form tree exists, including for omitted rows.
                    $entry = new ResolvedComponent($component, (string) $component->getKey(), '', $absolute, $here->getContainer(), [], 'persistence:' . $absolute, new Tree([], $here, $here->state));
                    $entry->subject = $here->getSubjectScope();
                    $entry->entryScope = $here->getEntryScope();
                    $childContext = $childContext->withResolvedComponent($entry);
                }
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
            $childSchema = $component instanceof Field || $component instanceof HasDisplayItems ? [] : $component->getSchema($childSchemasHidden && ! $reconstruct ? null : $here);
            $children = $this->mapping($childContext, $loading, $childSchema, $component instanceof Field ? $container : $path, $insideAttributeCollection, $reconstruct, $childHidden, $childDisabled, $childSchemasHidden, $childSlots, $owner);
            $attributes = array_replace($attributes, $children['attributes']);
            $associations = array_replace($associations, $children['associations']);
            $relationshipFields = array_replace($relationshipFields, $children['relationshipFields']);
            $dynamicSchema = $dynamicSchema || $children['dynamicSchema'] || ($childSchema instanceof Schema && $component->hasDynamicSchema());

            if (array_intersect_key($relationships, $children['relationships']) !== []) {
                throw new LogicException('Relationship components must have distinct state paths within their persistence scope.');
            }
            $relationships = array_replace($relationships, $children['relationships']);
        }

        return [
            'attributes' => $attributes,
            'associations' => $associations,
            'relationshipFields' => $relationshipFields,
            'relationships' => $relationships,
            'dynamicSchema' => $dynamicSchema,
            'withheldSchema' => $withheldSchema || ($root && $schemasHidden && $dynamicSchema),
        ];
    }

    /**
     * @param  array{name: string, many: bool, mapping: self}  $configuration
     * @return OwnedRelationship | BelongsTo<Model, Model>
     */
    private function validatedRelationship(Model $record, array $configuration): HasOneOrMany | BelongsTo
    {
        $relationship = static::resolveRelationship($record, $configuration['name']);

        if ($configuration['many'] !== self::holdsMany($relationship)) {
            throw new LogicException('A collection requires HasMany or MorphMany, and a layout requires HasOne, MorphOne, BelongsTo or MorphTo.');
        }

        if ($relationship instanceof MorphTo && $record->getAttribute($relationship->getMorphType()) !== null) {
            $configuration['mapping']->model = $relationship->getRelated()::class;
        } elseif (! $relationship instanceof MorphTo && $relationship->getRelated()::class !== $configuration['mapping']->model) {
            throw new LogicException('The relationship must match the mapped model.');
        }

        if ($configuration['mapping']->model !== Model::class) {
            $configuration['mapping']->prototype = $relationship->getRelated();
        }

        $configuration['mapping']->validate(true, $record->getConnection());

        // A filtered-out record would leave a singular relationship looking empty, so saving would add a second record.
        if (! $configuration['many'] && ($configuration['mapping']->modifyQueryUsing !== null || $configuration['mapping']->modifyRecordsUsing !== null)) {
            throw new LogicException('A singular relationship does not support `modifyQueryUsing()` or `modifyRecordsUsing()`.');
        }

        return $relationship;
    }

    /**
     * @param  array{name: string, many: bool, mapping: self}  $configuration
     * @return OwnedRelationship | BelongsTo<Model, Model>
     */
    protected function relationship(Context $context, Model $record, array $configuration, bool $modified = true): HasOneOrMany | BelongsTo
    {
        $relationship = $this->validatedRelationship($record, $configuration);

        foreach ($configuration['mapping']->linkColumns as $column) {
            abort_unless($this->canReadAttribute($record, $column), 404);
        }

        if ($relationship instanceof BelongsTo && $relationship->getParentKey() !== null && $configuration['mapping']->model !== Model::class) {
            // Keep the link constraint outside any `orWhere()` clauses declared by the relationship.
            $relationship->getQuery()->withGlobalScope('filament_link', static fn (Builder $query) => $query->where(
                $relationship->getQualifiedOwnerKeyName(),
                $relationship->getParentKey(),
            ));
        }
        $ownership = $configuration['mapping']->tenantOwnership($context->request);

        if ($ownership !== null) {
            $scopeName = Panel::fromRequest($context->request)->getTenancyScopeName();
            $relationship->getQuery()->withGlobalScope($scopeName, $ownership->scope(...));
        }

        if ($modified && ($modify = $configuration['mapping']->modifyQueryUsing) !== null) {
            app()->call($modify, ['query' => $relationship]);

            // Eloquent groups the modifier's `orWhere()` clauses before applying a scope.
            $relationship->getQuery()->withGlobalScope('filament_relationship', static function (Builder $query) use ($relationship): void {
                $query->where($relationship->getQualifiedForeignKeyName(), $relationship->getParentKey());

                if ($relationship instanceof MorphOneOrMany) {
                    $query->where($relationship->getQualifiedMorphType(), $relationship->getMorphClass());
                }
            });

            // The modifier may have removed global scopes.
            if ($ownership !== null) {
                $relationship->getQuery()->withGlobalScope($scopeName, $ownership->scope(...));
            }
        }

        return $relationship;
    }

    /** @return OwnedRelationship | BelongsTo<Model, Model> */
    protected static function resolveRelationship(Model $record, string $name): HasOneOrMany | BelongsTo
    {
        $method = method_exists($record, $name) ? new ReflectionMethod($record, $name) : null;
        $type = $method?->getReturnType();

        if ($method === null || ! $method->isPublic() || $method->isStatic()
            || ! $method->getDeclaringClass()->isSubclassOf(Model::class)
            || $method->getNumberOfRequiredParameters() !== 0
            || ! $type instanceof ReflectionNamedType
            || ! array_any([HasOne::class, HasMany::class, MorphOne::class, MorphMany::class, BelongsTo::class], static fn (string $class): bool => is_a($type->getName(), $class, true))) {
            throw new LogicException('A relationship must be a public model method with a declared HasOne, HasMany, MorphOne, MorphMany, BelongsTo or MorphTo return type and no required parameters.');
        }

        $relationship = $record->{$name}();

        if (! $relationship instanceof HasOne && ! $relationship instanceof HasMany && ! $relationship instanceof MorphOne && ! $relationship instanceof MorphMany && ! $relationship instanceof BelongsTo) {
            throw new LogicException('ModelPersistence requires a native HasOne, HasMany, MorphOne, MorphMany, BelongsTo or MorphTo relationship.');
        }

        return $relationship;
    }

    /** @param  OwnedRelationship | BelongsTo<Model, Model>  $relationship */
    private static function holdsMany(HasOneOrMany | BelongsTo $relationship): bool
    {
        return $relationship instanceof HasMany || $relationship instanceof MorphMany;
    }
}
