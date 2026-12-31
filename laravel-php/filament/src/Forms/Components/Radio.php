<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeInline;
use Filament\Forms\Components\Concerns\CanDisableOptions;
use Filament\Forms\Components\Concerns\HasDescriptions;
use Filament\Forms\Components\Concerns\HasGridDirection;
use Filament\Forms\Components\Concerns\HasOptions;
use Filament\Forms\Rules\RadioValue;
use Filament\Forms\SelectOption;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;
use UnitEnum;

/** @phpstan-import-type SelectOptionData from SelectOption */
class Radio extends Field
{
    use CanBeInline;
    use CanDisableOptions;
    use HasDescriptions;
    use HasGridDirection;
    use HasOptions {
        getEnabledLabels as protected;
    }

    protected const bool CAN_CONTAIN_CHILDREN = false;

    private const string BOOLEAN_LABELS = 'filament-forms::components.radio.boolean';

    protected bool $isBoolean = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isInline = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasCards = false;

    public function getType(): string
    {
        return 'radio';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings() && $this->hasFixedOptions();
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $field = parent::fromAttribute($case);
        $attribute = $case->getAttribute();

        // An attribute's options may hold groups, which a radio rejects when it renders them.
        return $field->setOptions($attribute->getOptions() ?? static fn (Context $context) => $attribute->getOptions($context->getSubjectType()));
    }

    public static function fromPivotAttribute(HasAttribute $case): static
    {
        $field = parent::fromPivotAttribute($case);
        $name = $case->getAttribute()->getName();

        return $field->setOptions($case->getAttribute()->getOptions() ?? throw new LogicException("Define the options of pivot attribute [{$name}] on the attribute."));
    }

    /** @param array<array-key, string | Htmlable | SelectOption | UnitEnum> | Arrayable<*, covariant string | Htmlable | SelectOption | UnitEnum> | class-string<UnitEnum> | Expression<mixed> | Closure | null $options */
    public function options(array | Arrayable | string | Expression | Closure | null $options): static
    {
        $this->isBoolean = false;

        return $this->setOptions($options);
    }

    public function boolean(?string $trueLabel = null, ?string $falseLabel = null): static
    {
        $this->isBoolean = true;

        return $this->setOptions(array_filter([1 => $trueLabel, 0 => $falseLabel], is_string(...)));
    }

    /** @return list<SelectOptionData> */
    public function getOptions(Context $context): array
    {
        $options = $this->normalizeOptions($this->evaluateOptions($context));

        return $this->disableOptions($context, $options, $this->getSiblingRepeaterItemValues($context));
    }

    /** @return list<SelectOptionData> */
    protected function normalizeOptions(mixed $options): array
    {
        return $this->mapOptions($options, function (int | string $value, mixed $option): array {
            $option = $this->normalizeOption($value, $option);

            if ($option['value'] === '') {
                throw new LogicException('Radio option values cannot be empty.');
            }

            return $option;
        });
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function cards(bool | Expression | Closure $condition = true): static
    {
        $this->hasCards = $condition;

        return $this;
    }

    public function hasCards(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasCards, $context, 'cards');
    }

    public function validate(): void
    {
        $this->validateOptions();

        if ($this->options instanceof Expression) {
            $this->options->mapResults($this->normalizeOptions(...));
        }
    }

    public function toBrowser(Context $context, mixed $value): ?string
    {
        return match (true) {
            is_bool($value) && $this->isBoolean => $value ? '1' : '0',
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof UnitEnum => static::getEnumCaseValue($value),
            is_scalar($value) && $value !== '' => (string) $value,
            default => null,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    public function submitValue(Context $context, mixed $value): mixed
    {
        if (is_string($value)) {
            $values = $this->isBoolean ? ['1' => true, '0' => false] : $this->getOptionValues($context, $this->evaluateOptions($context));
            $value = $values[$value] ?? $value;
        }

        return parent::submitValue($context, $value);
    }

    /** @return list<string> */
    public function getInValidationRuleValues(Context $context): array
    {
        $values = array_map(strval(...), array_keys($this->getEnabledOptions($context)));
        $cases = $this->getEnumValues($context);

        return $cases === null ? $values : array_values(array_intersect($values, $cases));
    }

    protected function getTypeRules(Context $context): array
    {
        return [app(RadioValue::class, ['radio' => $this, 'context' => $context])];
    }

    public function getJsonSchema(bool $isRequired): array
    {
        $values = $this->getFixedOptionValues();

        return ['type' => 'string', ...($values === null ? [] : ['enum' => $values])];
    }

    public function getProps(Context $context): array
    {
        if (! $this->hasDisabledOptions() && $this->options instanceof Expression) {
            $context->prop('options', $this->options->mapResults($this->normalizeOptions(...)), $this);
        }

        return [
            ...parent::getProps($context),
            'options' => $this->getOptions($context),
            'descriptions' => $this->getDescriptionsProp($context),
            'inline' => $this->isInline($context),
            'cards' => $this->hasCards($context),
            ...$this->getOptionGridProps($context),
        ];
    }
}
