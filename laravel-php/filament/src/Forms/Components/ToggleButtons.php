<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeInline;
use Filament\Forms\Components\Concerns\CanDisableOptions;
use Filament\Forms\Components\Concerns\HasGridDirection;
use Filament\Forms\Components\Concerns\HasOptions;
use Filament\Forms\Rules\ToggleButtonsValue;
use Filament\Forms\SelectOption;
use Filament\Size;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;
use Traversable;
use UnitEnum;

/**
 * Buttons for choosing one option, or several with `multiple()`. Its state is one option value or `null`, or a list of option values.
 *
 * @phpstan-import-type SelectOptionData from SelectOption
 */
class ToggleButtons extends Field
{
    use CanBeInline;
    use CanDisableOptions;
    use HasGridDirection;
    use HasOptions {
        getEnabledLabels as protected;
    }

    protected const bool CAN_CONTAIN_CHILDREN = false;

    private const string BOOLEAN_LABELS = 'filament-forms::components.toggle_buttons.boolean';

    protected bool $isBoolean = false;

    protected bool $hasDefault = false;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isMultiple = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isInline = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isGrouped = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isFullWidth = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $areButtonLabelsHidden = false;

    /** @var Size | string | Expression<Size | string | null> | Closure(mixed ...): (Size | string | null) | null */
    protected Size | string | Expression | Closure | null $size = null;

    /** @var array<array-key, string | BackedEnum | null> | Closure(mixed ...): array<array-key, string | BackedEnum | null> */
    protected array | Closure $colors = [];

    /** @var array<array-key, string | BackedEnum | null> | Closure(mixed ...): array<array-key, string | BackedEnum | null> */
    protected array | Closure $icons = [];

    /** @var array<array-key, string | null> | Closure(mixed ...): array<array-key, string | null> */
    protected array | Closure $tooltips = [];

    public function getType(): string
    {
        return 'toggle-buttons';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings() && $this->hasFixedOptions();
    }

    public function hasLocalItemDefault(): bool
    {
        if ($this->fillUsing !== null || $this->isMultiple instanceof Closure) {
            return false;
        }

        return $this->isMultiple
            ? $this->default === null || (is_array($this->default) && array_is_list($this->default) && array_all($this->default, static fn (mixed $value): bool => is_scalar($value)))
            : parent::hasLocalItemDefault();
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $field = parent::fromAttribute($case);
        $attribute = $case->getAttribute();

        // An attribute's options may hold groups, which toggle buttons reject when they render them.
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

    /** Yes and no options, which submit `true` and `false`, in green and red with check and cross icons that `colors()` and `icons()` replace. */
    public function boolean(?string $trueLabel = null, ?string $falseLabel = null): static
    {
        $this->isBoolean = true;
        $this->colors = [1 => 'success', 0 => 'danger'];
        $this->icons = [1 => 'forms::components.toggle-buttons.boolean.true', 0 => 'forms::components.toggle-buttons.boolean.false'];

        return $this->setOptions(array_filter([1 => $trueLabel, 0 => $falseLabel], is_string(...)));
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(Context $context): bool
    {
        return $this->evaluateBoolean($this->isMultiple, $context);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function grouped(bool | Expression | Closure $condition = true): static
    {
        $this->isGrouped = $condition;

        return $this;
    }

    public function isGrouped(Context $context): bool
    {
        return $this->evaluateBoolean($this->isGrouped, $context, 'grouped');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function fullWidth(bool | Expression | Closure $condition = true): static
    {
        $this->isFullWidth = $condition;

        return $this;
    }

    public function isFullWidth(Context $context): bool
    {
        return $this->evaluateBoolean($this->isFullWidth, $context, 'fullWidth');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenButtonLabels(bool | Expression | Closure $condition = true): static
    {
        $this->areButtonLabelsHidden = $condition;

        return $this;
    }

    public function areButtonLabelsHidden(Context $context): bool
    {
        return $this->evaluateBoolean($this->areButtonLabelsHidden, $context, 'hiddenButtonLabels');
    }

    /** @param Size | string | Expression<Size | string | null> | Closure | null $size */
    public function size(Size | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getSize(Context $context): string
    {
        return Size::resolve($this->size, $context, 'size', $this) ?? Size::Medium->value;
    }

    /** @param array<array-key, string | BackedEnum | null> | Arrayable<array-key, string | BackedEnum | null> | Closure | null $colors */
    public function colors(array | Arrayable | Closure | null $colors): static
    {
        $this->colors = $colors instanceof Arrayable ? $colors->toArray() : ($colors ?? []);

        return $this;
    }

    /** @return array<string, string> */
    public function getColors(Context $context): array
    {
        return $this->resolveColors($context, $this->evaluateOptions($context));
    }

    public function getColor(string | int $value, Context $context): ?string
    {
        return $this->getColors($context)[$value] ?? null;
    }

    /** @param array<array-key, string | BackedEnum | null> | Arrayable<array-key, string | BackedEnum | null> | Closure | null $icons */
    public function icons(array | Arrayable | Closure | null $icons): static
    {
        $this->icons = $icons instanceof Arrayable ? $icons->toArray() : ($icons ?? []);

        return $this;
    }

    /** @return array<string, string> */
    public function getIcons(Context $context): array
    {
        return $this->resolveIcons($context, $this->evaluateOptions($context));
    }

    public function getIcon(string | int $value, Context $context): ?string
    {
        return $this->getIcons($context)[$value] ?? null;
    }

    /** @param array<array-key, string | null> | Arrayable<array-key, string | null> | Closure | null $tooltips */
    public function tooltips(array | Arrayable | Closure | null $tooltips): static
    {
        $this->tooltips = $tooltips instanceof Arrayable ? $tooltips->toArray() : ($tooltips ?? []);

        return $this;
    }

    /** @return array<string, string> */
    public function getTooltips(Context $context): array
    {
        $tooltips = [];

        foreach ($this->evaluateOptionSetting($this->tooltips, $context) as $value => $tooltip) {
            if (! is_string($tooltip) && $tooltip !== null) {
                throw new LogicException('Toggle button tooltips must be text.');
            }

            if (filled($tooltip)) {
                $tooltips[(string) $value] = $tooltip;
            }
        }

        return $tooltips;
    }

    public function getTooltip(string | int $value, Context $context): ?string
    {
        return $this->getTooltips($context)[$value] ?? null;
    }

    /**
     * A nonempty `colors()` map replaces the colors of enum options.
     *
     * @return array<string, string>
     */
    private function resolveColors(Context $context, mixed $options): array
    {
        return $this->resolveEnumSetting(
            $this->evaluateOptionSetting($this->colors, $context),
            $context,
            $options,
            static fn (mixed $color, ?UnitEnum $case): ?string => EnumPresentation::color(blank($color) ? null : $color, $case, 'toggle buttons'),
        );
    }

    /**
     * A nonempty `icons()` map replaces the icons of enum options.
     *
     * @return array<string, string>
     */
    private function resolveIcons(Context $context, mixed $options): array
    {
        return $this->resolveEnumSetting(
            $this->evaluateOptionSetting($this->icons, $context),
            $context,
            $options,
            static fn (mixed $icon, ?UnitEnum $case): ?string => blank($icon = EnumPresentation::icon(blank($icon) ? null : $icon, $case)) ? null : $icon,
        );
    }

    /**
     * @param  array<array-key, mixed> | Closure  $setting
     * @return array<array-key, mixed>
     */
    private function evaluateOptionSetting(array | Closure $setting, Context $context): array
    {
        if ($setting instanceof Closure) {
            $isolated = clone $context;
            $isolated->state = clone $context->state;
            $setting = $this->evaluate($setting, $isolated);
        }

        if ($setting instanceof Arrayable) {
            $setting = $setting->toArray();
        }

        if (! is_array($setting)) {
            throw new LogicException('Toggle button colors, icons and tooltips must map option values to settings.');
        }

        return $setting;
    }

    /**
     * Resolves each configured value, or each enum option's own setting when nothing is configured.
     *
     * @param  array<array-key, mixed>  $setting
     * @param  Closure(mixed, ?UnitEnum): ?string  $resolve
     * @return array<string, string>
     */
    private function resolveEnumSetting(array $setting, Context $context, mixed $options, Closure $resolve): array
    {
        $result = [];

        if ($setting !== []) {
            foreach ($setting as $value => $item) {
                if (($resolved = $resolve($item, null)) !== null) {
                    $result[(string) $value] = $resolved;
                }
            }

            return $result;
        }

        $cases = EnumPresentation::cases($options);

        foreach ((($enum = $this->getEnum($context)) === null) ? [] : $enum::cases() as $case) {
            $cases[static::getEnumCaseValue($case)] ??= $case;
        }

        foreach (array_column($this->normalizeOptions($options), 'value') as $value) {
            if (isset($cases[$value]) && ($resolved = $resolve(null, $cases[$value])) !== null) {
                $result[$value] = $resolved;
            }
        }

        return $result;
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
                throw new LogicException('Toggle button option values cannot be empty.');
            }

            // Buttons have no room for an enum's descriptions.
            unset($option['description']);

            return $option;
        });
    }

    public function validate(): void
    {
        $this->validateOptions();

        if ($this->options instanceof Expression) {
            $this->options->mapResults($this->normalizeOptions(...));
        }
    }

    public function default(mixed $state): static
    {
        $this->hasDefault = true;

        return parent::default($state);
    }

    public function getDefault(Context $context): mixed
    {
        return ($this->hasDefault || ! $this->isMultiple($context)) ? parent::getDefault($context) : $this->fillValue($context, []);
    }

    /** @return string | list<mixed> | null */
    public function toBrowser(Context $context, mixed $value): string | array | null
    {
        if (! $this->isMultiple($context)) {
            // A list from a dynamic `multiple()` keeps its first choice, as in a select.
            return $this->toBrowserValue(is_array($value) && array_is_list($value) ? ($value[0] ?? null) : $value);
        }

        if ($value === null || $value === '') {
            return [];
        }

        $values = $value instanceof Traversable || (is_array($value) && array_is_list($value)) ? $value : [$value];
        $result = [];

        foreach ($values as $item) {
            $item = $this->toBrowserValue($item) ?? $item;

            if (! in_array($item, $result, strict: true)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    private function toBrowserValue(mixed $value): ?string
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
        if ($this->isMultiple($context)) {
            return $value ?? [];
        }

        return $value === '' ? null : $value;
    }

    /** Validation checks the text the browser holds, so each chosen value becomes its option's own value only afterwards. */
    public function submitValue(Context $context, mixed $value): mixed
    {
        if (is_string($value) || (is_array($value) && $value !== [])) {
            $values = $this->isBoolean ? ['1' => true, '0' => false] : $this->getOptionValues($context, $this->evaluateOptions($context));
            $convert = static fn (mixed $item): mixed => is_string($item) && array_key_exists($item, $values) ? $values[$item] : $item;
            $value = is_array($value) ? array_map($convert, $value) : $convert($value);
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
        return [app(ToggleButtonsValue::class, ['toggleButtons' => $this, 'context' => $context])];
    }

    protected function getInspectedSettings(Context $context): array
    {
        return [
            ...parent::getInspectedSettings($context),
            'multiple' => [$this->isMultiple, fn (): bool => $this->isMultiple($context)],
        ];
    }

    /** Lists fixed options. A required multiple choice needs at least one. */
    public function getJsonSchema(bool $isRequired): array
    {
        $values = $this->getFixedOptionValues();
        $value = ['type' => 'string', ...($values === null ? [] : ['enum' => $values])];

        if ($this->isMultiple === false) {
            return $value;
        }

        $schema = ['type' => 'array', 'items' => $value, 'uniqueItems' => true, ...($isRequired ? ['minItems' => 1] : [])];

        return $this->isMultiple === true ? $schema : ['anyOf' => [$value, $schema]];
    }

    public function getProps(Context $context): array
    {
        if (! $this->hasDisabledOptions() && $this->options instanceof Expression) {
            $context->prop('options', $this->options->mapResults($this->normalizeOptions(...)), $this);
        }

        $options = $this->evaluateOptions($context);

        return [
            ...parent::getProps($context),
            'options' => $this->disableOptions($context, $this->normalizeOptions($options), $this->getSiblingRepeaterItemValues($context)),
            'colors' => (object) $this->resolveColors($context, $options),
            'icons' => (object) $this->resolveIcons($context, $options),
            'tooltips' => (object) $this->getTooltips($context),
            'multiple' => $this->isMultiple($context),
            'inline' => $this->isInline($context),
            'grouped' => $this->isGrouped($context),
            'fullWidth' => $this->isFullWidth($context),
            'hiddenButtonLabels' => $this->areButtonLabelsHidden($context),
            'size' => $this->getSize($context),
            ...$this->getOptionGridProps($context),
        ];
    }
}
