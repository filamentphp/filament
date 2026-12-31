<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Contracts\HasDescription;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeInline;
use Filament\Forms\Components\Concerns\HasOptions;
use Filament\Forms\Rules\RadioValue;
use Filament\Forms\SelectOption;
use Filament\GridDirection;
use Filament\Schemas\Columns;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;
use ReflectionMethod;
use stdClass;
use UnitEnum;

/** @phpstan-import-type SelectOptionData from SelectOption */
class Radio extends Field
{
    use CanBeInline;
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

    /** @var array<array-key, string | array{html: string, plain: string}> | Expression<mixed> | Closure */
    protected array | Expression | Closure $descriptions = [];

    /** @var array<string, int> */
    protected array $optionColumns = [];

    /** @var GridDirection | string | Expression<GridDirection | string> | Closure | null */
    protected GridDirection | string | Expression | Closure | null $gridDirection = null;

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

    public function disableOptionWhen(bool | Closure | null $callback, bool $merge = false): static
    {
        if (! $merge) {
            $this->isOptionDisabled = [];
        }

        if ($callback !== null && $callback !== false) {
            $this->isOptionDisabled[] = $callback;
        }

        return $this;
    }

    public function hasDynamicDisabledOptions(): bool
    {
        return $this->dependsOnSiblingItems() || array_any($this->isOptionDisabled, static fn (bool | Closure $condition): bool => $condition instanceof Closure);
    }

    public function isOptionDisabled(string | int $value, string | Htmlable $label, Context $context): bool
    {
        $label = $this->normalizeOptionText($label);

        return in_array((string) $value, $this->getSiblingRepeaterItemValues($context), strict: true)
            || $this->isOptionDisabledByCondition((string) $value, is_string($label) ? $label : $label['plain'], $context);
    }

    /** @return array<array-key, string | array{html: string, plain: string}> */
    public function getEnabledOptions(Context $context): array
    {
        return $this->getEnabledLabels($this->getOptions($context));
    }

    /** @param array<array-key, string | Htmlable> | Arrayable<*, covariant string | Htmlable> | Expression<mixed> | Closure $descriptions */
    public function descriptions(array | Arrayable | Expression | Closure $descriptions): static
    {
        if ($descriptions instanceof Expression) {
            $descriptions->checkUntypedResultItems(Htmlable::class, fn (): never => throw $this->invalidOptionException());
        }

        $this->descriptions = $descriptions instanceof Expression || $descriptions instanceof Closure
            ? $descriptions
            : $this->normalizeDescriptions($descriptions);

        return $this;
    }

    /** @return array<array-key, string | array{html: string, plain: string}> */
    public function getDescriptions(Context $context): array
    {
        return $this->getConfiguredDescriptions($context) ?: array_column($this->normalizeOptions($this->evaluateOptions($context)), 'description', 'value');
    }

    /** @return array<array-key, string | array{html: string, plain: string}> */
    private function getConfiguredDescriptions(Context $context): array
    {
        $descriptions = $this->descriptions;

        if ($descriptions instanceof Expression) {
            $descriptions = $descriptions->mapResults(fn (mixed $value): object => (object) $this->normalizeDescriptions($value, $context, fromExpression: true));
        }

        $resolved = $context->prop('descriptions', $descriptions, $this);

        // Fixed descriptions were normalized in `descriptions()`. An empty map can still inherit enum descriptions.
        return is_array($descriptions) && $descriptions !== []
            ? $descriptions
            : $this->normalizeDescriptions($resolved, $context, fromExpression: $descriptions instanceof Expression);
    }

    /** @return array<array-key, string | array{html: string, plain: string}> */
    protected function normalizeDescriptions(mixed $descriptions, ?Context $context = null, bool $fromExpression = false): array
    {
        if ($descriptions instanceof Arrayable) {
            $descriptions = $descriptions->toArray();
        } elseif ($descriptions instanceof stdClass) {
            $descriptions = (array) $descriptions;
        }

        if (! is_array($descriptions)) {
            throw new LogicException('Radio descriptions must map option values to text or HTML.');
        }

        $result = [];

        foreach ($descriptions as $value => $description) {
            $result[$value] = $this->normalizeOptionText($description, fromExpression: $fromExpression);
        }

        if ($result === [] && $context !== null && $this->enum !== null && ($enum = $this->getEnum($context)) !== null && is_a($enum, HasDescription::class, allow_string: true)) {
            foreach ($enum::cases() as $case) {
                if (filled($description = $case->getDescription())) {
                    $result[static::getEnumCaseValue($case)] = $this->normalizeOptionText($description);
                }
            }
        }

        return $result;
    }

    /** @return string | array{html: string, plain: string} | null */
    public function getDescription(string | int $value, Context $context): string | array | null
    {
        return $this->getDescriptions($context)[$value] ?? null;
    }

    public function hasDescription(string | int $value, Context $context): bool
    {
        return $this->getDescription($value, $context) !== null;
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

    /** @param array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $columns */
    public function columns(array | int | Expression | Closure | null $columns = 2): static
    {
        if (! is_array($columns) && ! is_int($columns)) {
            throw new LogicException('Radio option columns must be fixed counts.');
        }

        $this->optionColumns = Columns::merge($this->optionColumns, $columns);

        return $this;
    }

    /** @return array<string, int> */
    public function getColumns(): array
    {
        return $this->optionColumns;
    }

    /** @param GridDirection | string | Expression<GridDirection | string> | Closure | null $gridDirection */
    public function gridDirection(GridDirection | string | Expression | Closure | null $gridDirection): static
    {
        if ($gridDirection instanceof Expression) {
            $gridDirection = $gridDirection->mapResults(static fn (mixed $direction): string => is_string($direction) && GridDirection::tryFrom($direction) !== null
                ? $direction
                : throw new LogicException('Grid direction must be row or column.'));
        }

        $this->gridDirection = $gridDirection;

        return $this;
    }

    public function getGridDirection(Context $context): ?GridDirection
    {
        $direction = $context->prop('gridDirection', $this->gridDirection, $this);

        return $direction instanceof GridDirection ? $direction : (is_string($direction) ? GridDirection::tryFrom($direction) : null);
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
            // Inferred descriptions travel with their options, so a browser expression can replace both together.
            'descriptions' => (object) (new ReflectionMethod($this, 'getDescriptions')->getDeclaringClass()->name === self::class
                ? $this->getConfiguredDescriptions($context)
                : $this->getDescriptions($context)),
            'inline' => $this->isInline($context),
            'cards' => $this->hasCards($context),
            ...(($columns = $this->getColumns()) === [] ? [] : ['columns' => $columns]),
            ...(($direction = $this->getGridDirection($context)) === null ? [] : ['gridDirection' => $direction->value]),
        ];
    }
}
