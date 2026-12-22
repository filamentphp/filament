<?php

namespace Filament\Resources\Filters;

use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class Filter extends BaseFilter
{
    use EvaluatesResourceCallbacks;

    protected ?Closure $modifyQueryUsing = null;

    protected ?Closure $modifyBaseQueryUsing = null;

    /** @var Closure(mixed ...): (Field | null) | null */
    protected ?Closure $modifyFormFieldUsing = null;

    protected ?Closure $indicateUsing = null;

    protected Indicator | string | Closure | null $indicator = null;

    /** @var list<Component> | Closure(mixed ...): list<Component> | null */
    protected array | Closure | null $formSchema = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $defaultState = false;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $label = null;

    /** @var class-string<Field> */
    protected string $formComponent = Checkbox::class;

    public function label(string | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        $label = $this->label instanceof Closure ? $this->evaluate($this->label, ['filter' => $this]) : $this->label;

        return $label ?? Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab($this->getName())));
    }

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
        $field = $this->formComponent::make($this->getName())->label($this->getLabel());

        return $this->modifyFormFieldUsing === null ? $field : ($this->evaluate($this->modifyFormFieldUsing, ['field' => $field, 'filter' => $this]) ?? $field);
    }

    public function modifyFormFieldUsing(?Closure $callback): static
    {
        $this->modifyFormFieldUsing = $callback;

        return $this;
    }

    public function default(bool | Closure $state = true): static
    {
        $this->defaultState = $state;

        return $this;
    }

    public function getDefaultState(): bool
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

    public function indicator(Indicator | string | Closure | null $indicator): static
    {
        $this->indicator = $indicator;

        return $this;
    }

    public function indicateUsing(?Closure $callback): static
    {
        $this->indicateUsing = $callback;

        return $this;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<Indicator>
     */
    public function getIndicators(array $data): array
    {
        $callback = $this->indicateUsing ?? $this->indicator;
        $labels = $callback instanceof Closure ? $this->evaluate($callback, ['filter' => $this, 'data' => $data, 'state' => $data]) : $callback;
        $indicators = [];

        foreach (Arr::wrap($callback === null ? $this->getLabel() : $labels) as $field => $label) {
            if (blank($label)) {
                continue;
            }

            if (! is_string($label) && ! ($label instanceof Indicator)) {
                throw new \LogicException('Filter indicators must be strings or indicators.');
            }

            $indicator = $label instanceof Indicator ? clone $label : Indicator::make($label);
            $indicators[] = is_string($field) ? $indicator->removeField($field) : $indicator;
        }

        return $indicators;
    }

    public function baseQuery(?Closure $callback): static
    {
        return $this->modifyBaseQueryUsing($callback);
    }

    public function modifyBaseQueryUsing(?Closure $callback): static
    {
        $this->modifyBaseQueryUsing = $callback;

        return $this;
    }

    public function hasBaseQueryModificationCallback(): bool
    {
        return $this->modifyBaseQueryUsing !== null;
    }

    /**
     * @param Builder<Model> $query
     * @param array<array-key, mixed> $data
     * @return Builder<Model>
     */
    public function applyToBaseQuery(Builder $query, array $data = []): Builder
    {
        if ($this->modifyBaseQueryUsing !== null) {
            $this->evaluate($this->modifyBaseQueryUsing, ['filter' => $this, 'query' => $query, 'data' => $data, 'state' => $data]);
        }

        return $query;
    }

    public function query(?Closure $callback): static
    {
        return $this->modifyQueryUsing($callback);
    }

    public function modifyQueryUsing(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    /**
     * @param Builder<Model> $query
     * @param array<array-key, mixed> $data
     * @return Builder<Model>
     */
    public function apply(Builder $query, array $data = []): Builder
    {
        if ($this->modifyQueryUsing !== null) {
            $this->evaluate($this->modifyQueryUsing, ['filter' => $this, 'query' => $query, 'data' => $data, 'state' => $data]);
        }

        return $query;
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
