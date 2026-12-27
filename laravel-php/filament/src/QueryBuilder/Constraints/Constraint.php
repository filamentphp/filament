<?php

namespace Filament\QueryBuilder\Constraints;

use Closure;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Heroicon;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Illuminate\Support\Str;
use LogicException;

class Constraint
{
    use EvaluatesResourceCallbacks;
    use HasAttributeCase;

    /** @var array<string, Operator> */
    protected array $operators = [];

    /** @var array<array-key, mixed> | null */
    protected ?array $settings = null;

    protected ?bool $isInverse = null;

    /** @var string | Expression<string> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $attribute = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $attributeLabel = null;

    /** @var string | Heroicon | Closure(mixed ...): (string | Heroicon | null) | null */
    protected string | Heroicon | Closure | null $icon = null;

    public function __construct(
        protected string $name,
    ) {}

    public static function make(?string $name = null): static
    {
        $name ??= static::getDefaultName();

        if (blank($name)) {
            throw new LogicException('A constraint needs a name.');
        }

        $constraint = app(static::class, ['name' => $name]);
        $constraint->setUp();

        return $constraint;
    }

    protected function setUp(): void {}

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $constraint = static::make($attribute->getName());
        $constraint->attributeCase = $case;

        return $constraint->label($attribute->getLabel());
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        $label = $this->label instanceof Expression ? $this->label->evaluate(app(Context::class)) : $this->resolve($this->label);

        return $label ?? Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab($this->name)));
    }

    public function attribute(string | Closure | null $name): static
    {
        $this->attribute = $name;

        return $this;
    }

    public function getAttribute(): string
    {
        return $this->resolve($this->attribute) ?? $this->name;
    }

    public function attributeLabel(string | Closure | null $label): static
    {
        $this->attributeLabel = $label;

        return $this;
    }

    public function getAttributeLabel(): string
    {
        return $this->resolve($this->attributeLabel) ?? $this->getLabel();
    }

    public function icon(string | Heroicon | Closure | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function getIcon(): ?string
    {
        $icon = $this->resolve($this->icon);

        return $icon instanceof Heroicon ? $icon->value : $icon;
    }

    /** @param array<Operator | class-string<Operator>> $operators */
    public function operators(array $operators): static
    {
        $this->operators = [];

        return $this->pushOperators($operators);
    }

    /** @param array<Operator | class-string<Operator>> $operators */
    public function pushOperators(array $operators): static
    {
        foreach ($operators as $operator) {
            $operator = is_string($operator) ? $operator::make() : $operator;
            $this->operators[$operator->getName()] = $operator;
        }

        return $this;
    }

    /** @param array<Operator | class-string<Operator>> $operators */
    public function unshiftOperators(array $operators): static
    {
        foreach ($operators as $operator) {
            $operator = is_string($operator) ? $operator::make() : $operator;
            $this->operators = [$operator->getName() => $operator] + $this->operators;
        }

        return $this;
    }

    /** @return array<string, Operator> */
    public function getOperators(): array
    {
        $visible = [];

        foreach ($this->operators as $name => $operator) {
            $operator = (clone $operator)->constraint($this);

            if ($operator->isVisible()) {
                $visible[$name] = $operator;
            }
        }

        return $visible;
    }

    public function getOperator(string $name): ?Operator
    {
        return $this->getOperators()[$name] ?? null;
    }

    /** @param array<array-key, mixed> | null $settings */
    public function settings(?array $settings): static
    {
        $this->settings = $settings;

        return $this;
    }

    /** @return array<array-key, mixed> | null */
    public function getSettings(): ?array
    {
        return $this->settings;
    }

    public function inverse(?bool $condition = true): static
    {
        $this->isInverse = $condition;

        return $this;
    }

    public function isInverse(): ?bool
    {
        return $this->isInverse;
    }

    /**
     * @template TValue of string | Heroicon | bool | null
     *
     * @param  TValue | Closure(mixed ...): TValue  $value
     * @return TValue
     */
    protected function resolve(mixed $value): mixed
    {
        return $value instanceof Closure ? $this->evaluate($value, ['constraint' => $this, 'settings' => $this->settings, 'isInverse' => $this->isInverse]) : $value;
    }
}
