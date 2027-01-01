<?php

namespace Filament\Resources;

use Filament\Context;
use Filament\Resources\Filters\BaseFilter;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\TrashedFilter;
use Illuminate\Validation\ValidationException;

/** @internal */
class ListFilters
{
    /** @var array<string, list<array<string, mixed>>> */
    public array $schemas = [];

    /** @var array<string, mixed> */
    public array $drafts = [];

    /** @var array<string, bool | array<array-key, mixed>> */
    public array $values = [];

    public bool $withTrashed = false;

    /** The trashed filter's value: `null` hides deleted records, `'1'` includes them and `'0'` shows only them. */
    public ?string $trashed = null;

    /**
     * @param  list<BaseFilter>  $definitions
     * @param  array<string, BaseFilter>  $comparisons
     * @param  array<string, mixed>  $input
     * @param  list<string> | bool  $useDefaults
     */
    public function __construct(
        public array $definitions,
        public array $comparisons,
        public array $input,
        private readonly ?Context $tableContext,
        private readonly array | bool $useDefaults,
    ) {}

    public function usesDefault(string $name): bool
    {
        return is_array($this->useDefaults) ? in_array($name, $this->useDefaults, true) : $this->useDefaults;
    }

    public function resolve(Filter $filter): void
    {
        $name = $filter->getName();
        $form = null;

        if ($this->tableContext !== null) {
            if ($filter->hasForm()) {
                $form = $filter->getForm();
                $rendered = $form->render($this->tableContext->forSurface(), 'filters.' . $name);
                $this->schemas[$name] = $rendered['schema'];
                $defaults = array_filter((array) $rendered['props']['state'], static fn ($value): bool => filled($value) && $value !== false);

                if ($this->usesDefault($name) && $defaults !== []) {
                    $this->input[$name] = $defaults;
                }
            } elseif ($this->usesDefault($name) && $filter->getDefaultState()) {
                $this->input[$name] = true;
            }
        }

        if (! array_key_exists($name, $this->input)) {
            return;
        }

        try {
            $value = $filter->resolveValue($this->input[$name], $form);
        } catch (ValidationException $exception) {
            $this->validationFailed($name, $this->input[$name], $exception);

            return;
        }

        if ($value === null) {
            throw new InvalidSelection('filters.' . $name);
        }

        if ($value === false || (is_array($value) && ! array_any($value, static fn (mixed $field): bool => filled($field) && $field !== false))) {
            return;
        }

        $this->values[$name] = $value;

        if ($filter instanceof TrashedFilter && is_array($value) && in_array($value['value'] ?? null, ['1', '0'], true)) {
            $this->withTrashed = true;
            $this->trashed = $value['value'];
        }
    }

    public function validationFailed(string $name, mixed $input, ValidationException $exception): void
    {
        if ($this->usesDefault($name)) {
            $this->drafts[$name] = $input;

            return;
        }

        if ($this->tableContext === null) {
            throw new InvalidSelection('filters.' . $name);
        }

        $messages = [];

        foreach ($exception->errors() as $field => $errors) {
            $messages["arguments.filters.{$name}.{$field}"] = $errors;
        }

        throw ValidationException::withMessages($messages);
    }
}
