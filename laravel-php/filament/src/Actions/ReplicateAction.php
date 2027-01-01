<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\SavesRecords;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use LogicException;

class ReplicateAction extends RecordAction
{
    use SavesRecords {
        process as private saveReplica;
    }

    protected const string SUCCESS_TITLE_KEY = 'filament-actions::replicate.single.notifications.replicated.title';

    protected bool $refreshesRecord = true;

    /** @var list<string> | Closure | null */
    protected array | Closure | null $excludedAttributes = null;

    protected ?Closure $mutateRecordDataUsing = null;

    protected ?Closure $beforeReplicaSaved = null;

    private ?Model $source = null;

    public static function getDefaultName(): string
    {
        return 'replicate';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())->action(SaveRecord::class)
            ->label(static fn (): string => Localization::get('filament-actions::replicate.single.label'))
            ->successNotificationTitle(static fn (): string => Localization::get(static::SUCCESS_TITLE_KEY));
    }

    /** @param list<string> | Closure | null $attributes */
    public function excludeAttributes(array | Closure | null $attributes): static
    {
        $this->excludedAttributes = $attributes;

        return $this;
    }

    /** @return list<string> */
    public function getExcludedAttributes(Context $context): array
    {
        $attributes = $this->evaluate($this->excludedAttributes, $context, ['record' => $context->getSubject()]) ?? [];

        if (! is_array($attributes)) {
            throw new LogicException('Excluded attributes must be a list of attribute names.');
        }

        $names = [];

        foreach ($attributes as $attribute) {
            $names[] = is_string($attribute) ? $attribute : throw new LogicException('Excluded attributes must be a list of attribute names.');
        }

        return $names;
    }

    public function mutateRecordDataUsing(?Closure $callback): static
    {
        $this->mutateRecordDataUsing = $callback;

        return $this;
    }

    public function beforeReplicaSaved(?Closure $callback): static
    {
        $this->beforeReplicaSaved = $callback;

        return $this;
    }

    public function schema(array | Schema | Closure | null $components): static
    {
        // Unlike a create or edit action, the action has no default form.
        return parent::schema($components);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function requiresConfirmation(bool | Expression | Closure $condition = true): static
    {
        return parent::requiresConfirmation($condition);
    }

    /** @internal */
    public function ensureReceiptConfiguration(): void
    {
        if ($this->approval !== null || $this->isRetryable() || $this->api !== null) {
            throw new LogicException('Replicate actions cannot require approval, be retryable or be shared with the API.');
        }
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'replicate');
    }

    protected function recordAccess(Model | Record | null $record): Response
    {
        if (! $record instanceof Model || parent::recordAccess($record)->denied() || Resource::isRecordTrashed($record)) {
            return Response::denyAsNotFound(Localization::get('filament-actions::action.errors.record_unavailable'));
        }

        $create = $this->records()->authorization('create');

        return $create->denied() ? $create : $this->records()->authorization('replicate', $record);
    }

    protected function makeForm(string $key): Form
    {
        return $this->makeActionForm($key)->fillUsing(fn (Context $context): array => $this->forForm($context)->fillReplica($context));
    }

    /** @return array<string, mixed> */
    private function fillReplica(Context $context): array
    {
        $record = $context->getSubject();

        if (! $record instanceof Model) {
            abort(404);
        }

        $schema = $this->formSchema();

        // Without a form, the callback changes the copy when it is saved.
        if ($schema->getComponents() === []) {
            return [];
        }

        $this->ensureLinksAreKept($schema->getComponents(), $record);

        // Load the form like an edit form, then copy the owned related records it lists.
        $data = ModelPersistence::make()->forActionEdit($this->records($context))
            ->authorizeUsing(static fn (): Response => Response::allow())
            ->withModel($record)->withSchema($schema)
            ->load($context);
        $data = $this->copyOwnedRecords($context, $schema, $data);
        $data = $this->mutateRecordData($context, $record, $data);
        // Exclusions and mutation can select a different dynamic layout.
        $this->ensureResolvedLinksAreKept(new Tree($schema, $context, new FormState($data)), $record);

        return $data;
    }

    /**
     * A linked record, such as an order's customer, is independent of the copy, which keeps the same link.
     *
     * @param  array<Component | mixed>  $components
     */
    private function ensureLinksAreKept(array $components, Model $model): void
    {
        foreach ($components as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            $owner = $model;

            if (($name = $component->getRelationship()['name'] ?? null) !== null) {
                $relationship = $model->{$name}();

                if (! $relationship instanceof Relation || $relationship instanceof BelongsTo) {
                    throw new LogicException("A replicate form cannot edit the linked [{$name}] record. The copy keeps the same link.");
                }

                $owner = $relationship->getRelated();
            }

            if (! $component->hasDynamicSchema()) {
                $this->ensureLinksAreKept($component->getSchema()->getComponents(), $owner);
            }

            if ($component instanceof Field && ($items = $component->getItemSchema()) !== null) {
                $this->ensureLinksAreKept($items->getComponents(), $owner);
            }
        }
    }

    private function ensureResolvedLinksAreKept(Tree $tree, Model $model): void
    {
        foreach ($tree->entries as $entry) {
            $owner = $model;

            foreach ($entry->getStateAncestors() as $ancestor) {
                if (($name = $ancestor->component->getRelationship()['name'] ?? null) !== null) {
                    $relationship = $owner->{$name}();

                    if (! $relationship instanceof Relation) {
                        throw new LogicException("The [{$name}] relationship must return a relation.");
                    }

                    $owner = $relationship->getRelated();
                }
            }

            $this->ensureLinksAreKept([$entry->component], $owner);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function copyOwnedRecords(Context $context, Schema $schema, array $data): array
    {
        $state = new FormState($data);
        $tree = new Tree($schema, $context, $state);
        $record = $context->getSubject();

        if ($record instanceof Model) {
            $this->ensureResolvedLinksAreKept($tree, $record);
        }

        $excluded = $this->getExcludedAttributes($context);
        $entries = array_reverse($tree->fields());

        // Exclusions name root columns, while loaded values use each field's state path.
        foreach ($entries as $entry) {
            if (! $entry->component instanceof Field || array_any($entry->getStateAncestors(), static fn ($ancestor): bool => $ancestor->isAttributeCollection() || $ancestor->component->getRelationship() !== null)) {
                continue;
            }

            $attribute = $entry->component->getAttribute();

            if (($association = $entry->component->getAssociation()) !== null && $record instanceof Model) {
                $relationship = $association->getOptionRelationship($entry->context($context, $state), $record);
                $attribute = $relationship instanceof BelongsTo ? $relationship->getForeignKeyName() : null;
            }

            if (in_array($attribute, $excluded, true)) {
                Arr::forget($data, $entry->path);
            }
        }

        $state = new FormState($data);

        // Visit nested collections before their parents, as copying a repeater item does.
        foreach ($entries as $entry) {
            $field = $entry->component;

            if (! $field instanceof Field || ! $entry->isCollectionField() || $field->getItemIdentity() !== '_record' || ! is_array($items = $state->get($entry->path))) {
                continue;
            }

            foreach ($items as $index => $item) {
                if (is_array($item)) {
                    $state->set("{$entry->path}.{$index}._record", null);
                }
            }
        }

        return $state->all();
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function mutateRecordData(Context $context, Model $record, array $data): array
    {
        if ($this->mutateRecordDataUsing !== null) {
            $data = $this->evaluate($this->mutateRecordDataUsing, $context, ['action' => $this, 'record' => $record, 'data' => $data]);
        }

        return $this->formData($data);
    }

    protected function invokeHandler(int | string | null $key, mixed $data, ?Context $context, ?ActionReceipt $receipt = null, bool &$started = false): mixed
    {
        // The record being replicated is the source of the copy, not the target of the write.
        if ($context !== null) {
            $source = $context->getSubject();
        } else {
            $source = $key === null ? null : $this->records()->resolveActionRecord($key);
            $context = app(Context::class, ['request' => request()]);

            if ($source !== null) {
                if ($this->expectedRecord !== null && ! $source->is($this->expectedRecord)) {
                    throw new ModelNotFoundException;
                }

                $context = $context->withSubjectScope(new SubjectScope($source::class, $source));
                $this->authorizeRun($source);

                if (($relationship = $this->parentRelationship?->resolve($this->records())) !== null) {
                    ParentRelationship::requireMember($context, $relationship, $source, lock: false);
                }

                $this->getActionAuthorizationResponse($context)->authorize();
            }
        }

        if (! $source instanceof Model || ! $source->exists) {
            throw new ModelNotFoundException;
        }

        $this->source = $source;

        return parent::invokeHandler(null, $data, $context, $receipt, $started);
    }

    protected function authorizeRun(Model | Record | null $record): void
    {
        parent::authorizeRun($record ?? $this->source);
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): Model
    {
        $record = $this->source ?? throw new ModelNotFoundException;
        $parameters['record'] = $record;
        $schema = $this->formSchema();
        $this->ensureLinksAreKept($schema->getComponents(), $record);
        $this->ensureResolvedLinksAreKept($this->submission->tree ?? new Tree($schema, $context, new FormState($this->formData($parameters['data']))), $record);

        $replica = $this->saveReplica($context, $parameters, $started, $receipt);

        if (! $replica instanceof Model) {
            throw new LogicException('The action requires a saved record.');
        }

        return $replica;
    }

    /** @param array<string, mixed> $parameters */
    protected function newRecordUsing(Context $context, array $parameters): ?Closure
    {
        $record = $parameters['record'];

        if (! $record instanceof Model) {
            throw new LogicException('Replicating requires the source record.');
        }

        $excluded = $this->getExcludedAttributes($context);
        // The table may have tagged the row with the link it belongs to.
        $copy = $record->replicate([...$excluded, 'filament_link_key']);
        // Without a form, `mutateRecordDataUsing()` supplies the values to change on the copy.
        $changes = [];

        if ($this->formSchema()->getComponents() === [] && $this->mutateRecordDataUsing !== null) {
            $data = Arr::except($record->attributesToArray(), $excluded);
            // Apply only what the callback changed, so the copy never takes the source's key.
            $changes = array_filter($this->mutateRecordData($context, $record, $data), static fn (mixed $value, int | string $name): bool => ! array_key_exists($name, $data) || $data[$name] !== $value, ARRAY_FILTER_USE_BOTH);
        }

        // Seed before mapping so model defaults cannot overwrite unsubmitted source values.
        $copy->forceFill($changes);

        return static fn (Model $replica): Model => $replica->setRawAttributes($copy->getAttributes());
    }

    /** @param array<string, mixed> $parameters */
    protected function beforeRecordCreated(Context $context, array $parameters, Model $record): void
    {
        $this->evaluate($this->beforeReplicaSaved, $context, [...$parameters, 'replica' => $record]);
    }

    /** @return array<string, mixed> */
    protected function savedRecordParameters(Context $context, Model | Record $record): array
    {
        return ['record' => $this->source ?? $context->getSubject(), 'replica' => $record];
    }

    protected function resolveSurfaces(): array
    {
        if ($this->records === null && $this->resource === null) {
            return $this->surfaces;
        }

        $form = $this->makeForm('form')->submitAction(false);
        $modal = $this->configuredModal()->withDefaultHeading(fn (Context $context): string => Localization::get('filament-actions::replicate.single.modal.heading', ['label' => $this->getRecordTitle($context)]));

        if (($confirmation = $this->requiresConfirmation) !== null && $confirmation !== false) {
            $modal = $modal->withDefaultDescription(fn (Context $context): ?string => $this->evaluateBoolean($confirmation, $context) ? Localization::get('filament-actions::modal.confirmation') : null);
        }

        if ($this->color === 'gray') {
            $modal = $modal->withDefaultSubmitActionColor('primary');
        }

        return [...$this->surfaces, 'modal' => $modal->lazy()->withSubmitForm($form, null, Localization::get('filament-actions::replicate.single.modal.actions.replicate.label'), $this->applyFormFill($form))];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = Heroicon::Square2Stack->value;
        }

        return $props;
    }
}
