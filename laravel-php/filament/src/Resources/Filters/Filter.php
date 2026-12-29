<?php

namespace Filament\Resources\Filters;

use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;

class Filter extends QueryFilter
{
    /** @var Closure(mixed ...): (Field | null) | null */
    protected ?Closure $modifyFormFieldUsing = null;

    /** @var list<Component> | Closure(mixed ...): list<Component> | null */
    protected array | Closure | null $formSchema = null;

    /** @var bool | Closure(mixed ...): (bool | null) | null */
    protected bool | Closure | null $defaultState = false;

    /** @var class-string<Field> */
    protected string $formComponent = Checkbox::class;

    public function toggle(): static
    {
        return $this->formComponent(Toggle::class);
    }

    public function checkbox(): static
    {
        return $this->formComponent(Checkbox::class);
    }

    /** @param class-string<Field> $component */
    public function formComponent(string $component): static
    {
        $this->formComponent = $component;

        return $this;
    }

    public function getFormField(): Field
    {
        return $this->modifyFormField($this->formComponent::make($this->getName())->label($this->getLabel()));
    }

    protected function modifyFormField(Field $field): Field
    {
        return $this->modifyFormFieldUsing === null ? $field : ($this->evaluate($this->modifyFormFieldUsing, ['field' => $field, 'filter' => $this]) ?? $field);
    }

    public function modifyFormFieldUsing(?Closure $callback): static
    {
        $this->modifyFormFieldUsing = $callback;

        return $this;
    }

    public function default(bool | Closure | null $state = true): static
    {
        $this->defaultState = $state;

        return $this;
    }

    public function getDefaultState(): ?bool
    {
        return $this->defaultState instanceof Closure ? $this->evaluate($this->defaultState, ['filter' => $this]) : $this->defaultState;
    }

    /** @param list<Component> | Closure | null $schema */
    public function form(array | Closure | null $schema): static
    {
        $this->formSchema = $schema;

        return $this;
    }

    public function hasForm(): bool
    {
        return $this->formSchema !== null;
    }

    public function getForm(): FilterForm
    {
        $schema = $this->formSchema instanceof Closure ? $this->evaluate($this->formSchema, ['filter' => $this]) : $this->formSchema;

        return FilterForm::make($this->getName())->submitAction(false)->submitDirectly()->schema($schema ?? [$this->getFormField()]);
    }

    /** @return array<array-key, mixed> | bool | null */
    public function resolveValue(mixed $value, ?FilterForm $form = null): array | bool | null
    {
        if ($this->hasForm()) {
            if (! is_array($value)) {
                return null;
            }

            $input = [];

            foreach ($value as $name => $field) {
                if (! is_string($name)) {
                    return null;
                }
                $input[$name] = $field;
            }

            return ($form ?? $this->getForm())->validatedData($input);
        }

        return match ($value) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => null,
        };
    }
}
