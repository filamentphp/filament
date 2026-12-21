<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Schema;
use Filament\Subject\SubjectScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use LogicException;

class ActionApi
{
    /** @var array<string, string> | null */
    protected ?array $input = null;

    protected ?Closure $inputUsing = null;

    protected ?Closure $resultUsing = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @param array<array-key, string> | null $input */
    public function input(?array $input): static
    {
        $this->input = $input === null ? null : [];
        $this->inputUsing = null;

        foreach ($input ?? [] as $name => $field) {
            $name = is_int($name) ? $field : $name;

            if (blank($name) || isset($this->input[$name]) || in_array($field, $this->input ?? [], true)) {
                throw new LogicException('Action input names must be unique and nonblank.');
            }

            $this->input[$name] = $field;
        }

        return $this;
    }

    public function inputUsing(?Closure $callback): static
    {
        $this->inputUsing = $callback;
        $this->input = null;

        return $this;
    }

    public function resultUsing(?Closure $callback): static
    {
        $this->resultUsing = $callback;

        return $this;
    }

    /** @internal */
    public function prepare(Schema | Closure | null $schema): void
    {
        if ($this->inputUsing !== null) {
            return;
        }

        if ($schema instanceof Closure) {
            throw new LogicException('Use `inputUsing()` for a dynamic action schema.');
        }

        $fields = [];

        foreach ($schema?->getComponents() ?? [] as $field) {
            if (! $field instanceof Field || $field->getType() === 'hidden' || str_contains($field->getName(), '.') || isset($fields[$field->getName()])) {
                throw new LogicException('Use `inputUsing()` unless the action has a flat list of distinct editable fields.');
            }

            Form::validateDirectComponent($field, $field->getName());
            $fields[$field->getName()] = $field->getName();
        }

        $this->input ??= $fields;

        if (array_diff($this->input, $fields) !== [] || array_diff($fields, $this->input) !== []) {
            throw new LogicException('Map every action field once or validate independent API input with `inputUsing()`.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @internal
     */
    public function validateInput(Context $context, Action $action, Model $record, Schema | Closure | null $schema, array $input): mixed
    {
        if ($this->inputUsing !== null) {
            return $context->withSubjectScope(new SubjectScope($record::class, $record))
                ->evaluate($this->inputUsing, $action, ['data' => $input, 'record' => $record]);
        }

        $mapped = [];

        foreach ($input as $name => $value) {
            if (! isset($this->input[$name])) {
                throw ValidationException::withMessages(['' => 'Unexpected action input.']);
            }

            $mapped[$this->input[$name]] = $value;
        }

        $values = [];

        if ($schema instanceof Schema) {
            Form::make('input')->subject($record)->schema($schema)->submitDirectly()
                ->submitUsing(static function (array $data) use (&$values): void {
                    $values = $data;
                })->submitOnce($context, 'input', $mapped);
        }

        return $values;
    }

    /** @internal */
    public function inputName(string $field): ?string
    {
        if ($this->inputUsing !== null) {
            return $field;
        }

        $name = array_search($field, $this->input ?? [], true);

        return $name === false ? null : $name;
    }

    /** @internal */
    public function result(Context $context, Action $action, mixed $result): mixed
    {
        return $context->evaluate($this->resultUsing, $action, ['action' => $action, 'result' => $result]);
    }
}
