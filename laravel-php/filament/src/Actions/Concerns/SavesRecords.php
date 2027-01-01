<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionRecords;
use Filament\Actions\ActionResult;
use Filament\Actions\ParentRelationship;
use Filament\Actions\SaveRecord;
use Filament\Context;
use Filament\Expression;
use Filament\Expression\Operand;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Persistence\AfterSaveException;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\Record;
use Filament\Schema;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

trait SavesRecords
{
    use BelongsToParentRecord;
    use HasPivotAttributes;
    use HasSource;

    protected ?Closure $mutateDataUsing = null;

    protected ?Closure $beforeFormFilled = null;

    protected ?Closure $afterFormFilled = null;

    protected ?Closure $beforeFormValidated = null;

    protected ?Closure $afterFormValidated = null;

    private ?SaveRecord $submission = null;

    protected string | Expression | Closure | null $successNotificationTitle = null;

    protected Notification | Closure | null $successNotification = null;

    protected string | Expression | Closure | null $redirect = null;

    protected function hasModal(): bool
    {
        return $this->url === null;
    }

    public function requiresConfirmation(bool | Expression | Closure $condition = true): static
    {
        throw new LogicException(ucfirst(static::getDefaultName()) . ' actions always open their form, so they cannot require confirmation.');
    }

    public function schema(array | Schema | Closure | null $components): static
    {
        return parent::schema($components ?? $this->resource?->getForm());
    }

    public function mutateDataUsing(?Closure $callback): static
    {
        $this->mutateDataUsing = $callback;

        return $this;
    }

    public function successNotification(Notification | Closure | null $notification): static
    {
        $this->successNotification = $notification;
        $this->successNotificationTitle = null;

        return $this;
    }

    public function successNotificationTitle(string | Expression | Closure | null $title): static
    {
        $this->successNotificationTitle = $title;
        $this->successNotification = null;

        return $this;
    }

    public function successRedirectUrl(string | Expression | Closure | null $url): static
    {
        $this->redirect = $url ?? '';

        return $this;
    }

    /** @internal */
    public function defaultSuccessRedirectUrl(string | Closure $url): void
    {
        $this->redirect ??= $url;
    }

    public function beforeFormFilled(?Closure $callback): static
    {
        $this->beforeFormFilled = $callback;

        return $this;
    }

    public function afterFormFilled(?Closure $callback): static
    {
        $this->afterFormFilled = $callback;

        return $this;
    }

    public function beforeFormValidated(?Closure $callback): static
    {
        $this->beforeFormValidated = $callback;

        return $this;
    }

    public function afterFormValidated(?Closure $callback): static
    {
        $this->afterFormValidated = $callback;

        return $this;
    }

    private function formSchema(): Schema
    {
        if ($this->handler !== SaveRecord::class) {
            throw new LogicException('Use `using()` to customize how the action saves the record.');
        }

        if ($this->fillFormFromArgument !== null) {
            throw new LogicException('`fillFormFromArgument()` requires an action form, not a record form.');
        }

        $schema = $this->getActionSchema() ?? Schema::make();

        if (! $schema instanceof Schema) {
            throw new LogicException('The action needs a fixed schema. Put dynamic fields inside a section.');
        }

        return $schema;
    }

    // An embedded form can outlive a request. Resolve its dynamic model and owner on a fresh action.
    private function forForm(Context $context): static
    {
        $action = clone $this;
        $action->bindDefaults($context, null, 'record');

        return $action;
    }

    protected function makeActionForm(string $key): Form
    {
        $model = $this->records?->getRecordType() ?? fn (Context $context): string => $this->forForm($context)->records($context)->getRecordType();

        return Form::make($key)->subject($model)->schema($this->formSchema())->successNotification(null)
            ->pivotAttributes(array_map(strval(...), array_keys($this->pivotAttributes)), $this->pivotAttributes === [] ? null : fn (Context $context): ?Model => $this->forForm($context)->pivotOwner($context))
            ->submitActionUsing($this->submitForm(...), function (string $hook, Context $context): void {
                $callback = match ($hook) {
                    'beforeFormFilled' => $this->beforeFormFilled,
                    'afterFormFilled' => $this->afterFormFilled,
                    'beforeFormValidated' => $this->beforeFormValidated,
                    'afterFormValidated' => $this->afterFormValidated,
                    default => null,
                };
                $this->evaluate($callback, $context, ['action' => $this, 'record' => $context->getSubject(), 'data' => $context->state->all()]);
            });
    }

    /** @param array<string, bool> $submitted */
    private function submitForm(Context $context, FormState $source, Tree $tree, array $submitted, ?ActionReceipt $receipt): Closure
    {
        $action = $this->forForm($context);
        $action->records($context);
        $action->formReceipt = $receipt;
        $arguments = $context->getArguments();
        $another = $this->prepareRepeat($context);
        $action->submission = app(SaveRecord::class, ['source' => $source, 'tree' => $tree, 'submitted' => $submitted]);

        try {
            $result = $action->execute($context, $arguments, $context->state->all());
        } catch (Throwable $exception) {
            if ($action->submission->committed) {
                throw new AfterSaveException('The record was saved but its action did not finish.', previous: $exception);
            }

            throw $exception;
        }

        $record = $action->submission->record ?? null;

        if ($record !== null && $this->requiresRecordLock) {
            $context->replaceSubject($record);
        }

        // The protected form hands off feedback only after its comparison transaction commits.
        return function () use ($record, $context, $source, $tree, $another, $result): ActionResult {
            try {
                $success = $record === null ? [] : $this->successEffects($context, $record, $source, $tree, $another);
            } catch (Throwable $exception) {
                throw new AfterSaveException('The record was saved but its success feedback failed.', previous: $exception);
            }

            return new ActionResult(result: null, replacement: $result instanceof ActionResult ? $result->replacement : null, success: $success);
        };
    }

    private function prepareRepeat(Context $context): ?Closure
    {
        return null;
    }

    /**
     * Returns a callback that seeds a new model before form values are mapped.
     *
     * @param  array<string, mixed>  $parameters
     * @return (Closure(Model): Model) | null
     */
    protected function newRecordUsing(Context $context, array $parameters): ?Closure
    {
        return null;
    }

    /** @param array<string, mixed> $parameters */
    protected function beforeRecordCreated(Context $context, array $parameters, Model $record): void {}

    /** @return array<string, mixed> */
    protected function savedRecordParameters(Context $context, Model | Record $record): array
    {
        return ['record' => $record];
    }

    /**
     * @param  (Closure(Context, Context, array<string, mixed>, FormState, Tree): ?object) | null  $another
     * @return array{redirectUrl?: string, preserve?: object}
     */
    private function successEffects(Context $context, Model | Record $record, FormState $source, Tree $tree, ?Closure $another): array
    {
        $saved = $context->withSubjectScope(new SubjectScope($record::class, $record));
        $parameters = [...$this->savedRecordParameters($context, $record), 'action' => $this, 'data' => $source->all()];
        $success = [];
        $title = $this->evaluate($this->successNotificationTitle, $saved, $parameters);
        $notification = (is_string($title) && filled($title)) ? Notification::make()->success()->title($title) : null;

        if ($this->successNotification !== null) {
            $notification = $this->evaluate($this->successNotification, $saved, [...$parameters, 'notification' => Notification::make()->success()->title(Localization::get(static::SUCCESS_TITLE_KEY))]);

            if (! ($notification === null || $notification instanceof Notification)) {
                throw new LogicException('A success notification callback must return a notification or `null`.');
            }
        }

        if ($another !== null) {
            if (($preserve = $another($context, $saved, $parameters, $source, $tree)) !== null) {
                $success['preserve'] = $preserve;
            }
        } else {
            $url = $this->evaluate($this->redirect, $saved, $parameters);

            if (is_string($url) && filled($url)) {
                $success['redirectUrl'] = $url;
            }
        }

        $notification?->send();

        return $success;
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): Model | Record
    {
        if ($this->apiWriteContext !== null) {
            $source = new FormState($this->formData($parameters['data']));
            $context = $context->at($source);
            $submission = app(SaveRecord::class, ['source' => $source, 'tree' => new Tree([], $context, $source), 'submitted' => []]);

            return $this->saveRecord($context, $submission, $parameters, $started);
        }

        if ($this->submission !== null) {
            return $this->saveRecord($context, $this->submission, $parameters, $started);
        }

        // `run()` accepts pivot values without a form field, as attaching does. A hidden field drops its value, so remember what was sent.
        $input = $this->formData($parameters['data']);
        $pivot = $this->parentRelationship === null ? null : (Arr::undot($input)['pivot'] ?? null);
        $inputPaths = array_map(strval(...), array_keys(Arr::dot($input)));
        $form = $this->makeForm('form')->submitActionUsing(function (Context $context, FormState $source, Tree $tree, array $submitted) use ($parameters, $pivot, $inputPaths, &$started): Model | Record {
            $data = $context->state->all();
            $fields = array_map(static fn (ResolvedComponent $entry): string => $entry->path, $tree->fields());

            // Restore only values without a field. A hidden or disabled field keeps its value out, as with the record's own attributes.
            if (is_array($pivot)) {
                $values = is_array($data['pivot'] ?? null) ? $data['pivot'] : [];

                foreach ($pivot as $name => $value) {
                    if (! in_array("pivot.{$name}", $fields, true)) {
                        $values[$name] = $value;
                    }
                }

                if ($values !== []) {
                    $data['pivot'] = $values;
                }
            } elseif ($pivot !== null && ! array_key_exists('pivot', $data)) {
                $data['pivot'] = $pivot;
            }

            return $this->saveRecord($context, app(SaveRecord::class, ['source' => $source, 'tree' => $tree, 'submitted' => $submitted]), [...$parameters, 'data' => $data], $started, $inputPaths);
        });

        if ($this->checkedRecord !== null) {
            $form->subject($this->checkedRecord);
        }

        $record = $form->submitOnce($context, 'form', $input);

        if (! $record instanceof Model && ! $record instanceof Record) {
            throw new LogicException('The action requires a saved record.');
        }

        return $record;
    }

    /** @return array<string, Operand> | Closure(mixed ...): array<string, mixed> | null */
    private function applyFormFill(Form $form): array | Closure | null
    {
        if (! is_array($this->fillForm)) {
            return $this->fillForm;
        }

        [$values, $bindings] = $this->splitFormFill($this->fillForm);
        $form->fillUsing(static fn (): array => $values);

        return $bindings;
    }

    /**
     * @param  array<string, mixed>  $fill
     * @return array{array<string, mixed>, array<string, Operand>}
     */
    private function splitFormFill(array $fill): array
    {
        $values = [];
        $bindings = [];

        foreach ($fill as $path => $value) {
            if ($value instanceof Operand) {
                $expression = $value->toArray();

                // The browser applies owner bindings. They never replace the server's initial values.
                if (! array_key_exists('value', $expression)) {
                    $bindings[$path] = $value;

                    continue;
                }
                $value = $expression['value'];
            }
            $values[$path] = $value;
        }

        return [$values, $bindings];
    }

    /** @return array<string, mixed> */
    protected function formData(mixed $data): array
    {
        if (! is_array($data)) {
            throw new LogicException('Action data must be an array keyed by form field.');
        }

        $fields = [];

        foreach ($data as $path => $value) {
            if (! is_string($path)) {
                throw new LogicException('Action data must be keyed by form field.');
            }
            $fields[$path] = $value;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed> | null  $data
     * @return array<string, string>
     */
    private function sourceFields(Tree $tree, ?Record $record, ?array $data = null): array
    {
        $fields = [];
        $resource = $this->resource();
        $declared = [];
        $attributes = $resource->declaredAttributes(declared: $declared, forRecord: true, forWrite: $data !== null);
        $infer = $this->hasStandaloneSource && ! $declared && $resource->getSource()?->getAttributes() === [];
        $only = $infer ? $resource->getSource()->getRecordOnly() : null;

        foreach ($tree->fieldsForComparison() as $entry) {
            /** @var Field $field */
            $field = $entry->component;
            $name = $field->getAttribute();
            $attribute = $attributes[$name] ?? null;

            if (! $infer && $attribute === null) {
                continue;
            }

            if ($data === null && $record !== null && (($only !== null && ! in_array($name, $only, true)) || $attribute?->canViewAttribute($record->attributes) === false)) {
                continue;
            }

            if ($data !== null) {
                if (! Arr::has($data, $entry->path)) {
                    continue;
                }

                $attribute?->getAttributeCase()?->getAttribute()->getUpdateAuthorizationResponse($record?->attributes)->authorize();
            }

            $fields[$entry->path] = $name;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  list<string> | null  $inputPaths  The paths sent to `run()`, which a hidden field drops from the form state.
     */
    private function saveRecord(Context $context, SaveRecord $submission, array $parameters, bool &$started, ?array $inputPaths = null): Model | Record
    {
        $records = $this->records($context);
        $key = $this->checkedRecord instanceof Model ? $this->checkedRecord->getKey() : null;
        $source = $records->resource?->getSource();

        if ($source === null) {
            $parameters['model'] = $records->getModel();
        } elseif ($this->apiWriteContext === null) {
            $data = $this->formData($parameters['data']);
            $parameters['data'] = [];
            $record = $this->checkedRecord instanceof Record ? $this->checkedRecord : null;

            foreach ($this->sourceFields($submission->tree, $record, $data) as $path => $name) {
                $parameters['data'][$name] = Arr::get($data, $path);
            }
        }

        // Pivot values belong to the link to the parent, not to the related record.
        $pivotInput = null;

        if ($this->parentRelationship !== null && is_array($parameters['data']) && array_key_exists('pivot', $parameters['data'])) {
            $pivotInput = $parameters['data']['pivot'];
            unset($parameters['data']['pivot']);
        }

        if ($this->mutateDataUsing !== null) {
            $parameters['data'] = $this->evaluate($this->mutateDataUsing, $context, $parameters);
        }

        if ($source !== null) {
            $record = $this->processSource($context, $parameters, $started);

            if (! $record instanceof Record) {
                throw new LogicException('Return the saved source record.');
            }

            $submission->committed = true;

            return $submission->record = $record;
        }

        $prototype = $records->scopedQuery()->getModel();
        $connection = $prototype->getConnection();
        $this->evaluate($this->before, $context, $parameters);
        $prepare = $this->using === null && $this->checkedRecord === null ? $this->newRecordUsing($context, $parameters) : null;
        $pivotData = $this->parentRelationship === null ? [] : $this->pivotDataForSave($context, $records, $submission, $pivotInput, $inputPaths);
        $started = true;

        try {
            $result = $this->runInTransaction(function () use ($submission, $records, $prototype, $context, $parameters, $pivotData, $connection, $key, $prepare): Model {
                if ($this->formReceipt !== null) {
                    // Laravel runs nested `afterCommit()` callbacks first. Mark the upload as saved
                    // before a failing model callback can trigger the form's upload cleanup.
                    $connection->transaction(static function (Connection $connection) use ($submission): void {
                        $connection->afterCommit(static fn (): bool => $submission->committed = true);
                    });
                }

                $parameters['data'] = $this->formData($parameters['data']);
                $relationship = $this->lockParentRelationship($context, $key);

                if ($relationship !== null) {
                    if ($relationship instanceof HasMany) {
                        $parameters['data'][$relationship->getForeignKeyName()] = $relationship->getParentKey();
                    }
                    $parameters['relationship'] = $relationship;
                    $parameters['ownerRecord'] = $relationship->getParent();
                }

                $record = $submission(
                    $records,
                    $prototype,
                    $context,
                    $this->apiWriteContext !== null ? null : $this->formSchema(),
                    $parameters['data'],
                    $this->checkedRecord instanceof Model ? $this->checkedRecord : null,
                    $this->using === null ? null : fn (): mixed => $this->evaluate($this->using, $context, $parameters),
                    $relationship,
                    $prepare,
                    $prepare === null ? null : fn (Model $record) => $this->beforeRecordCreated($context, $parameters, $record),
                );

                // An inverse field or `using()` callback may already have created the link.
                if ($relationship instanceof BelongsToMany && $this->checkedRecord === null && ! $relationship->newPivotStatementForId($record)->exists()) {
                    $relationship->attach($record, $pivotData);
                } elseif ($relationship instanceof BelongsToMany && $pivotData !== []) {
                    $this->updatePivotLink($relationship, $record, $pivotData);
                }

                $savedKey = $record->getKey();
                $this->evaluate($this->after, $context->withSubjectScope(new SubjectScope($record::class, $record)), [...$parameters, ...$this->savedRecordParameters($context, $record), 'result' => $record]);

                if ($this->parentRelationship !== null) {
                    ParentRelationship::refreshMember($context, $records, $savedKey, $this->parentRelationship->resolve($records, lock: true));
                }

                if ($this->feedback !== null) {
                    $this->throwWriteFeedback($this->feedback);
                }

                return $record;
            }, $connection);
        } catch (QueryException | SaveRejectedException $exception) {
            if ($this->apiWriteContext !== null && $exception instanceof QueryException && (isset($submission->record) || ! $this->isWriteRefusal($exception))) {
                throw $exception;
            }

            throw new ActionFailed(Localization::get($this->requiresRecordLock ? 'filament-actions::edit.single.notifications.failed.title' : 'filament-actions::create.single.failure'), previous: $exception);
        }

        if ($result instanceof ActionInterrupted) {
            throw $result;
        }

        return $submission->record;
    }

    private function pivotOwner(Context $context): ?Model
    {
        if ($this->parentRelationship === null) {
            throw new LogicException('Pivot attributes require a many-to-many relationship.');
        }

        try {
            return $this->parentRelationship->resolve($this->records($context))->getParent();
        } catch (AuthorizationException | ModelNotFoundException) {
            return null;
        }
    }

    /**
     * @param  list<string> | null  $inputPaths
     * @return array<string, mixed>
     */
    private function pivotDataForSave(Context $context, ActionRecords $records, SaveRecord $submission, mixed $input, ?array $inputPaths): array
    {
        $relationship = $this->parentRelationship?->resolve($records);

        foreach ($submission->tree->fields() as $entry) {
            $field = $entry->component;

            // A field never grants a write by itself.
            if ($field instanceof Field && $field->isPivotAttribute() && ! isset($this->pivotAttributes[Str::after($field->getName(), 'pivot.')])) {
                throw new LogicException("Allow pivot attribute [{$field->getName()}] on the action using `allowPivotAttributes()`.");
            }
        }

        if ($this->pivotAttributes !== [] && ! $relationship instanceof BelongsToMany) {
            throw new LogicException('Pivot attributes require a many-to-many relationship.');
        }

        if ($input !== null && ! is_array($input)) {
            throw ValidationException::withMessages(['pivot' => Localization::get('filament-actions::action.validation.unexpected_input')]);
        }

        $unexpected = array_diff_key($input ?? [], $this->pivotAttributes);

        if ($unexpected !== []) {
            throw ValidationException::withMessages(array_fill_keys(array_map(static fn (int | string $name): string => "pivot.{$name}", array_keys($unexpected)), Localization::get('filament-actions::action.validation.unexpected_input')));
        }

        if (! $relationship instanceof BelongsToMany) {
            return [];
        }

        $paths = $inputPaths ?? array_map(strval(...), array_keys((array) ($context->wireRequest->state ?? [])));

        return $this->validatedPivotData($context, $relationship, $input === null ? [] : ['pivot' => $input], $paths, partial: $this->checkedRecord !== null);
    }

    /**
     * Returns the link a related record action changes, or `null` if the record has several and the row didn't identify one.
     *
     * @param  BelongsToMany<Model, Model>  $relationship
     */
    private function pivotLink(BelongsToMany $relationship, Model $record, bool $lock = false): ?Model
    {
        $query = $relationship->newPivotStatementForId($record);
        $link = $record->getRawOriginal('filament_link_key');

        // A table that lists each link separately identifies the row's link by its pivot key.
        if (is_int($link) || is_string($link)) {
            $query->where($relationship->getTable() . '.' . $relationship->newPivot()->getKeyName(), $link);
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = $query->limit(2)->get()->all();

        if ($rows === []) {
            throw new ModelNotFoundException;
        }

        return count($rows) === 1 ? $relationship->newExistingPivot((array) $rows[0]) : null;
    }

    /**
     * @param  BelongsToMany<Model, Model>  $relationship
     * @param  array<string, mixed>  $values
     */
    private function updatePivotLink(BelongsToMany $relationship, Model $record, array $values): void
    {
        // Never update every link between the same records.
        $pivot = $this->pivotLink($relationship, $record, lock: true) ?? throw new ActionFailed(Localization::get('filament-actions::edit.single.notifications.failed.title'));
        $pivot->forceFill($values);

        if (! $pivot->isDirty()) {
            return;
        }

        if ($pivot->getAttribute($pivot->getKeyName()) !== null) {
            $pivot->save() ?: throw new SaveRejectedException('The pivot model rejected the update.');

            return;
        }

        // Without a pivot key, the model would save every link between the same records, including those outside the relationship's scope.
        $relationship->newPivotStatementForId($record)->update($pivot->getDirty());
    }
}
