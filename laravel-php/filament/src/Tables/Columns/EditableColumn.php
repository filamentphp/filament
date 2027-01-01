<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\History\Change;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schemas\Tree;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

abstract class EditableColumn extends Column
{
    /** @var list<Closure(self, Field): void> */
    protected array $configureField = [];

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isDisabled = false;

    protected string | bool | Closure | null $authorization = null;

    protected ?Closure $updateStateUsing = null;

    protected ?Closure $beforeStateUpdated = null;

    protected ?Closure $afterStateUpdated = null;

    protected string | Closure | null $tooltip = null;

    /** @return class-string<Field> */
    abstract protected function getFieldClass(): string;

    public static function fromPivotAttribute(HasAttribute $case): static
    {
        throw new LogicException('Edit pivot attributes with an edit action that allows them.');
    }

    public function url(string | Closure | null $url, bool | Closure | null $shouldOpenInNewTab = null): static
    {
        throw new LogicException('An editable column cannot open a URL. Its control keeps its own click.');
    }

    public function openUrlInNewTab(bool | Closure $condition = true): static
    {
        throw new LogicException('An editable column cannot open a URL. Its control keeps its own click.');
    }

    public function action(?Action $action): static
    {
        throw new LogicException('An editable column cannot run an action. Its control keeps its own click.');
    }

    public function disabledClick(bool | Closure $condition = true): static
    {
        throw new LogicException('An editable column cannot disable its click. Its control keeps its own click, so use `disabled()` to disable the control.');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function disabled(bool | Expression | Closure $condition = true): static
    {
        $this->isDisabled = $condition;

        return $this;
    }

    public function authorize(string | BackedEnum | Closure | bool | null $ability = 'update'): static
    {
        $this->authorization = $ability instanceof BackedEnum ? (string) $ability->value : $ability;

        return $this;
    }

    /** @param list<mixed> | Closure $rules */
    public function rules(array | Closure $rules): static
    {
        $this->configureField[] = static function (self $column, Field $field) use ($rules): void {
            $field->rules($rules instanceof Closure ? $column->fieldCallback($rules) : static fn (): array => $rules);
        };

        return $this;
    }

    public function validationAttribute(string | Closure | null $label): static
    {
        $this->configureField[] = static function (self $column, Field $field) use ($label): void {
            $field->validationAttribute($label instanceof Closure ? $column->fieldCallback($label) : $label);
        };

        return $this;
    }

    /** @param array<string, string | Closure> $messages */
    public function validationMessages(array $messages): static
    {
        $this->configureField[] = static function (self $column, Field $field) use ($messages): void {
            $field->validationMessages(static fn (Context $context, mixed $state): array => array_map(
                static fn ($message): mixed => $context->evaluate($message, parameters: ['record' => $context->getSubject(), 'column' => $column, 'state' => $state]),
                $messages,
            ));
        };

        return $this;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraInputAttributes(array | Closure $attributes, bool $merge = false): static
    {
        $this->configureField[] = static function (self $column, Field $field) use ($attributes, $merge): void {
            $field->extraInputAttributes($attributes instanceof Closure ? $column->fieldCallback($attributes) : $attributes, $merge);
        };

        return $this;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraAttributes(array | Closure $attributes, bool $merge = false): static
    {
        $this->configureField[] = static function (self $column, Field $field) use ($attributes, $merge): void {
            $field->extraAttributes($attributes instanceof Closure ? $column->fieldCallback($attributes) : $attributes, $merge);
        };

        return $this;
    }

    protected function fieldCallback(Closure $callback): Closure
    {
        return fn (Context $context, mixed $state): mixed => $context->evaluate($callback, parameters: ['record' => $context->getSubject(), 'column' => $this, 'state' => $state]);
    }

    protected function getField(): Field
    {
        $class = $this->getFieldClass();
        $field = $this->attributeCase !== null
            ? $class::fromAttribute($this->attributeCase)
            : $class::make(str_contains($this->name, '.') ? 'value' : $this->name);

        foreach ($this->configureField as $configure) {
            $configure($this, $field);
        }

        return $field;
    }

    public function tooltip(string | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    public function updateStateUsing(?Closure $callback): static
    {
        $this->updateStateUsing = $callback;

        return $this;
    }

    public function beforeStateUpdated(?Closure $callback): static
    {
        $this->beforeStateUpdated = $callback;

        return $this;
    }

    public function afterStateUpdated(?Closure $callback): static
    {
        $this->afterStateUpdated = $callback;

        return $this;
    }

    protected function canPersist(Context $context, Model $record): bool
    {
        if ($this->getAttribute() === null || $this->name === $record->getKeyName()) {
            return false;
        }

        $connection = $record->getConnection();

        if ($connection !== app($record::class)->getConnection()) {
            return false;
        }

        $table = $record->getTable();
        $key = 'filament.columns.' . spl_object_id($connection) . '.' . $table;
        $columns = $context->request->attributes->get($key);

        if (! is_array($columns)) {
            $columns = $connection->getSchemaBuilder()->getColumnListing($table);
            $context->request->attributes->set($key, $columns);
        }

        return in_array($this->name, $columns, true);
    }

    /** @internal */
    public function getAuthorizationResponse(Context $context, mixed $state): Response
    {
        $record = $context->getSubject();
        $parameters = ['column' => $this, 'record' => $record, 'state' => $state];

        if ($record === null
            || ($this->updateStateUsing === null && (! $record instanceof Model || ! $this->canPersist($context, $record)))
            || $context->evaluateBoolean($this->isDisabled, parameters: $parameters)) {
            return Response::deny();
        }

        $response = is_string($this->authorization)
            ? Gate::forUser(Context::currentUser())->inspect($this->authorization, [$record])
            : $context->evaluate($this->authorization ?? true, parameters: $parameters);

        if ($response instanceof Response && $response->denied()) {
            return $response;
        }

        return $response ? $this->getAttributeUpdateResponse($context) : Response::deny();
    }

    /** @internal */
    public function isDisabled(Context $context, mixed $state): bool
    {
        return $this->getAuthorizationResponse($context, $state)->denied();
    }

    public function allowsCustomSort(Table $table): bool
    {
        return $this->canViewAttribute() && parent::allowsCustomSort($table);
    }

    /** @internal */
    public function canRead(Context $context, Record $record): bool
    {
        return ($this->getAttribute() === null || array_key_exists($this->name, $record->attributes))
            && $this->canViewAttribute($context->getSubject());
    }

    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        $field = $this->getField();
        $props = parent::getCellProps($context, $state, $record);
        $props['state'] = $field->toBrowser($context, $props['state']);
        $here = $context->at(new FormState([$field->getName() => $props['state']]));
        $props['disabled'] = $this->isDisabled($context, $props['state']);

        if (($tooltip = $here->evaluate($this->tooltip, parameters: ['column' => $this, 'record' => $here->getSubject(), 'state' => $props['state']])) !== null) {
            $props['tooltip'] = $tooltip;
        }

        if ($attributes = $field->getExtraInputAttributes($here)) {
            $props['extraInputAttributes'] = $attributes;
        }

        if ($attributes = $field->getExtraAttributes($here)) {
            $props['extraAttributes'] = $attributes;
        }

        return $props;
    }

    /** @internal */
    public function updateState(Context $context, ?Resource $resource, Record $display, mixed $input): void
    {
        $record = $context->getSubject();

        if (! $record instanceof Model && ! $record instanceof Record) {
            abort(404);
        }

        $field = $this->getField()->label($this->getLabel($context));
        $props = parent::getCellProps($context, $this->getState($context, $display), $display);
        $this->getAuthorizationResponse($context, $field->toBrowser($context, $props['state']))->authorize();

        $form = Form::make('cell')->subject($record)->schema([$field]);
        $form->submitActionUsing(function (Context $writing, FormState $source, Tree $tree, array $submitted) use ($record, $resource, $field): Closure {
            $name = $field->getName();
            abort_unless($writing->state->has($name), 403);
            $parameters = ['column' => $this, 'record' => $record, 'state' => $writing->state->get($name)];
            $writing->evaluate($this->beforeStateUpdated, parameters: $parameters);

            if ($this->updateStateUsing !== null) {
                $result = $writing->evaluate($this->updateStateUsing, parameters: $parameters);

                if (is_array($result) && isset($result['error'])) {
                    throw ValidationException::withMessages([$name => $result['error']]);
                }
            } else {
                if (! $record instanceof Model) {
                    abort(403);
                }

                $mapping = ModelPersistence::make()->withModel($record::class)->withSchema([$field]);

                if ($resource !== null) {
                    $mapping->forActionEdit($resource->getActionRecords());
                } else {
                    $mapping->authorizeUsing(static fn (Operation $operation, Model $subject): bool => $operation === Operation::Update && $subject->is($record));
                }

                $mapping->validate();
                $mapping->save($writing, $source, $tree, $submitted, Change::make('panel')->performedBy(Context::currentUser()));
                $parameters['record'] = $writing->getSubject();
            }

            return fn () => $writing->evaluate($this->afterStateUpdated, parameters: $parameters);
        });

        $form->submitOnce(app(Context::class, ['request' => $context->request]), 'cell', [$field->getName() => $input]);
    }
}
