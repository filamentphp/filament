<?php

namespace Filament\Forms\Components;

use Brick\Math\BigDecimal;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeAutocompleted;
use Filament\Forms\Components\Concerns\CanBeLengthConstrained;
use Filament\Forms\Components\Concerns\CanBeReadOnly;
use Filament\Forms\Components\Concerns\HasAffixes;
use Filament\Forms\Components\Concerns\HasPlaceholder;
use Filament\Forms\Components\TextInput\Mask;
use Filament\Forms\Rules\NumberValue;
use Filament\Localization;
use Illuminate\Support\Facades\Validator;
use LogicException;

class TextInput extends Field
{
    use CanBeAutocompleted;
    use CanBeLengthConstrained;
    use CanBeReadOnly;
    use HasAffixes;
    use HasPlaceholder;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = '';

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure $type = 'text';

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $inputMode = null;

    /** @var bool | string | Expression<string> | Closure(mixed ...): (bool | string | null) | null */
    protected bool | string | Expression | Closure | null $autocapitalize = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $telRegex = null;

    /** @var string | Mask | Expression<string> | Closure(mixed ...): (string | Mask | null) | null */
    protected string | Mask | Expression | Closure | null $mask = null;

    /** @var array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null */
    protected array | Expression | Closure | null $datalist = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isRevealable = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCopyable = false;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $copyMessage = null;

    /** @var int | float | Expression<int | float> | Closure(mixed ...): (int | float | null) | null */
    protected int | float | Expression | Closure | null $minValue = null;

    /** @var int | float | Expression<int | float> | Closure(mixed ...): (int | float | null) | null */
    protected int | float | Expression | Closure | null $maxValue = null;

    /** @var int | float | Expression<int | float> | Closure(mixed ...): (int | float | null) | null */
    protected int | float | Expression | Closure | null $step = null;

    /** The largest integer the browser holds exactly, 2⁵³ − 1. */
    public const int MAX_SAFE_INTEGER = 9007199254740991;

    /** The most significant digits a numeric input's value may have, which the browser holds exactly. */
    public const int MAX_SIGNIFICANT_DIGITS = 15;

    /** The pattern a `tel()` input's value must match unless `telRegex()` replaces it. */
    public const string DEFAULT_TEL_REGEX = '/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r .\/0-9]*$/D';

    public function getType(): string
    {
        return 'text-input';
    }

    public function showsConflictValues(Context $context): bool
    {
        return $this->getInputType($context) !== 'password';
    }

    public function canPreserveValue(Context $context): bool
    {
        return $this->getInputType($context) !== 'password';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function hasLocalItemDefault(): bool
    {
        return is_string($this->type) && parent::hasLocalItemDefault();
    }

    /** @param string | Expression<string> | Closure $type */
    public function type(string | Expression | Closure $type): static
    {
        $this->type = $type;

        return $this;
    }

    /** One of `text`, `email`, `password`, `tel`, `url`, `numeric` or `integer`. */
    public function getInputType(Context $context): string
    {
        $type = $this->evaluate($this->type, $context);

        if (! in_array($type, ['text', 'email', 'password', 'tel', 'url', 'numeric', 'integer'], true)) {
            throw new LogicException("Unsupported text input type [{$type}].");
        }

        return $type;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function email(bool | Expression | Closure $condition = true): static
    {
        return $this->typeWhen('email', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function integer(bool | Expression | Closure $condition = true): static
    {
        return $this->typeWhen('integer', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function currentPassword(bool | Expression | Closure $condition = true, ?string $guard = null): static
    {
        return $this->rule(filled($guard) ? "current_password:{$guard}" : 'current_password', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function numeric(bool | Expression | Closure $condition = true): static
    {
        return $this->typeWhen('numeric', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function password(bool | Expression | Closure $condition = true): static
    {
        return $this->typeWhen('password', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function tel(bool | Expression | Closure $condition = true): static
    {
        return $this->typeWhen('tel', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function url(bool | Expression | Closure $condition = true): static
    {
        return $this->typeWhen('url', $condition);
    }

    /** Sets the type to `$type` while `$condition` is true, and to `text` otherwise. */
    protected function typeWhen(string $type, bool | Expression | Closure $condition): static
    {
        if ($condition instanceof Expression) {
            $condition->assertBooleanResult();
        }

        return $this->type(match (true) {
            $condition instanceof Expression => Expression::when($condition, then: $type, otherwise: 'text'),
            $condition instanceof Closure => static fn (TextInput $component, Context $context): string => $component->evaluateBoolean($condition, $context) ? $type : 'text',
            default => $condition ? $type : 'text',
        });
    }

    /** @param int | float | Expression<int | float> | Closure | null $value */
    public function minValue(int | float | Expression | Closure | null $value): static
    {
        $this->minValue = $value;

        return $this;
    }

    /** @param int | float | Expression<int | float> | Closure | null $value */
    public function maxValue(int | float | Expression | Closure | null $value): static
    {
        $this->maxValue = $value;

        return $this;
    }

    /** @param int | float | string | Expression<int | float> | Closure | null $interval `'any'` or `null` for no step. */
    public function step(int | float | string | Expression | Closure | null $interval): static
    {
        if (is_string($interval) && $interval !== 'any') {
            throw new LogicException("A text input's step() must be a number, 'any' or null, not [{$interval}].");
        }

        $this->step = $interval === 'any' ? null : $interval;

        return $this;
    }

    public function isNumber(Context $context): bool
    {
        return in_array($this->getInputType($context), ['numeric', 'integer'], true);
    }

    public function getMinValue(Context $context): int | float | null
    {
        return $this->evaluate($this->minValue, $context);
    }

    public function getMaxValue(Context $context): int | float | null
    {
        return $this->evaluate($this->maxValue, $context);
    }

    /** The step that `step()` sets, or `null` without one or when it isn't positive. */
    public function getStep(Context $context): int | float | null
    {
        return static::positiveStep($this->evaluate($this->step, $context));
    }

    /** @param string | Expression<string> | Closure | null $mode */
    public function inputMode(string | Expression | Closure | null $mode): static
    {
        $this->inputMode = $mode;

        return $this;
    }

    /** @param bool | string | Expression<string> | Closure | null $autocapitalize */
    public function autocapitalize(bool | string | Expression | Closure | null $autocapitalize = true): static
    {
        $this->autocapitalize = $autocapitalize;

        return $this;
    }

    public function telRegex(string | Closure | null $regex): static
    {
        $this->telRegex = $regex;

        return $this;
    }

    public function getTelRegex(Context $context): string
    {
        $regex = $this->evaluate($this->telRegex, $context) ?? static::DEFAULT_TEL_REGEX;

        if ($this->telRegex instanceof Closure) {
            $this->validateTelRegex($regex);
        }

        return $regex;
    }

    /** @param string | Mask | Expression<string> | Closure | null $mask A pattern such as `(999) 999-9999`, where `9` takes a digit, `a` a letter and `*` either, or a registered dynamic mask. */
    public function mask(string | Mask | Expression | Closure | null $mask): static
    {
        $this->mask = $mask;

        return $this;
    }

    /** @return string | array{name: string, arguments?: array<string, mixed>} | null */
    public function getMask(Context $context): string | array | null
    {
        $mask = $context->prop('mask', $this->mask, $this);

        return match (true) {
            $mask instanceof Mask => $mask->jsonSerialize(),
            is_string($mask) && $mask !== '' => $mask,
            default => null,
        };
    }

    /** A numeric input that cleans up or masks its text holds the text, which the server converts. It reads the setting, so a closure or expression that resolves to no mask still holds text, which the browser shows in a text box. */
    protected function holdsText(): bool
    {
        return $this->hasStateCleanup() || ! in_array($this->mask, [null, ''], true);
    }

    /** @param array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null $options */
    public function datalist(array | Expression | Closure | null $options): static
    {
        $this->datalist = $options;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function revealable(bool | Expression | Closure $condition = true): static
    {
        $this->isRevealable = $condition;

        return $this;
    }

    /**
     * @param  bool | Expression<bool> | Closure  $condition
     * @param  string | Expression<string> | Closure | null  $copyMessage
     */
    public function copyable(
        bool | Expression | Closure $condition = true,
        string | Expression | Closure | null $copyMessage = null,
    ): static {
        $this->isCopyable = $condition;
        $this->copyMessage = $copyMessage;

        return $this;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        if ($this->isNumber($context)) {
            return $this->holdsText() ? $value : static::toNumber($value);
        }

        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => $value,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        if (is_string($value) && $this->holdsText() && $this->isNumber($context)) {
            $number = static::toNumber($value);

            // Never accept a rounded amount when converting formatted decimal text.
            if ((is_int($number) || is_float($number)) && BigDecimal::of(trim($value))->isEqualTo(static::formatNumber($number))) {
                return $number;
            }
        }

        return $value === '' ? null : $value;
    }

    /** A numeric input submits its number as decimal text, such as `"19.99"`, and an integer input as an integer. */
    public function submitValue(Context $context, mixed $value): mixed
    {
        $value = match (true) {
            ! (is_int($value) || is_float($value)) => $value,
            $this->getInputType($context) === 'numeric' => static::formatNumber($value),
            $this->getInputType($context) === 'integer' => (int) $value,
            default => $value,
        };

        return parent::submitValue($context, $value);
    }

    public function validate(): void
    {
        if (is_string($this->telRegex)) {
            $this->validateTelRegex($this->telRegex);
        }
    }

    protected function validateTelRegex(string $regex): void
    {
        if (@preg_match($regex, '') === false) {
            throw new LogicException("A text input's telRegex() [{$regex}] isn't a valid PHP regular expression.");
        }
    }

    protected function getTypeRules(Context $context): array
    {
        return $this->isNumber($context)
            ? ['numeric', app(NumberValue::class, ['input' => $this, 'context' => $context])]
            : ['string'];
    }

    /** A number for a numeric input and text otherwise, with fixed bounds. Required text needs at least one character. */
    public function getJsonSchema(bool $isRequired): array
    {
        $type = static::fixedSetting($this->type);

        if (! is_string($type)) {
            return [];
        }

        if (! in_array($type, ['numeric', 'integer'], true)) {
            return $this->getTextJsonSchema($isRequired, ['email' => 'email', 'url' => 'uri'][$type] ?? null);
        }

        $number = static fn (mixed $value): int | float | null => (is_int($value) || is_float($value)) ? $value : null;

        return array_filter([
            'type' => $type === 'integer' ? 'integer' : 'number',
            'minimum' => $number($this->minValue),
            'maximum' => $number($this->maxValue),
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function getRules(Context $context): array
    {
        $rules = [...parent::getRules($context), ...$this->getLengthRules($context)];

        return match ($this->getInputType($context)) {
            'email' => [...$rules, 'email'],
            'url' => [...$rules, 'url:http,https'],
            'tel' => [...$rules, 'regex:' . $this->getTelRegex($context)],
            default => $rules,
        };
    }

    /** @return list<string | Closure> */
    protected function getLengthRules(Context $context): array
    {
        if (! $this->isNumber($context)) {
            return $this->getLengthValidationRules($context);
        }

        return array_map(fn (string $rule): Closure => $this->digitRule($context, $rule), $this->getLengthValidationRules($context, isNumber: true));
    }

    protected function digitRule(Context $context, string $rule): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($context, $rule): void {
            // The native digit rules cast floats to strings at PHP's configured precision.
            $validator = Validator::make(
                ['value' => is_float($value) ? static::formatNumber($value) : $value],
                ['value' => $rule],
                $this->getValidationMessages($context),
                ['value' => $this->getValidationAttribute($context)],
            );

            if ($validator->fails()) {
                $fail($validator->errors()->first('value'));
            }
        };
    }

    public function getValidationMessages(Context $context): array
    {
        return [
            ...($this->getInputType($context) === 'tel' ? ['regex' => Localization::get('filament-forms::validation.tel')] : []),
            ...parent::getValidationMessages($context),
        ];
    }

    public function getProps(Context $context): array
    {
        if ($this->type instanceof Expression) {
            $context->prop('type', $this->type, $this);
        }

        $type = $this->getInputType($context);

        return [
            ...parent::getProps($context),
            'type' => $type,
            ...($this->hasStateCleanup() ? ['hasStateCleanup' => true] : []),
            'mask' => $this->getMask($context),
            'placeholder' => $this->getPlaceholder($context),
            ...$this->getAffixProps($context),
            'maxLength' => $this->getMaxLength($context),
            'minLength' => $this->getMinLength($context),
            'inputMode' => $this->evaluateText($this->inputMode, $context, 'inputMode'),
            'autocomplete' => $this->getAutocomplete($context),
            'autocapitalize' => static::onOff($context->prop('autocapitalize', $this->autocapitalize, $this)),
            'readOnly' => $this->isReadOnly($context),
            'datalist' => array_map(strval(...), array_values($context->prop('datalist', $this->datalist, $this) ?? [])),
            'revealable' => $this->evaluateBoolean($this->isRevealable, $context, 'revealable'),
            'copyable' => $this->evaluateBoolean($this->isCopyable, $context, 'copyable'),
            'copyMessage' => $this->evaluateText($this->copyMessage, $context, 'copyMessage') ?? Localization::get('filament-forms::components.text_input.actions.copy.message'),
            'minValue' => $context->prop('minValue', $this->minValue, $this),
            'maxValue' => $context->prop('maxValue', $this->maxValue, $this),
            'step' => static::positiveStep($context->prop('step', $this->step, $this)),
        ];
    }

    protected static function positiveStep(mixed $step): int | float | null
    {
        return (is_int($step) || is_float($step)) && $step > 0 && is_finite($step) ? $step : null;
    }

    /** A filled value as the number the input holds: decimal text such as `"-19.99"` becomes one and empty text `null`; anything else stays as it is, so it fails validation. */
    protected static function toNumber(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $text = trim($value);

        if (! is_finite((float) $text)) {
            return $value;
        }

        return match (true) {
            $text === '' => null,
            (bool) preg_match('/^-?\d+(\.\d+)?$/D', $text) => str_contains($text, '.') ? (float) $text : (filter_var(ltrim($text, '-0') ?: '0', FILTER_VALIDATE_INT) === false ? (float) $text : (int) $text),
            default => $value,
        };
    }

    /** The shortest decimal text that reads back as `$number`, without an exponent, such as `"19.9"`. */
    public static function formatNumber(int | float $number): string
    {
        if (is_int($number)) {
            return (string) $number;
        }

        $text = json_encode($number, JSON_THROW_ON_ERROR);

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?e([+-]\d+)$/D', $text, $matches)) {
            return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
        }

        [, $sign, $whole, $fraction, $exponent] = $matches;
        $digits = $whole . rtrim($fraction, '0');
        $point = strlen($whole) + (int) $exponent;

        return $sign . match (true) {
            $point <= 0 => '0.' . str_repeat('0', -$point) . $digits,
            $point >= strlen($digits) => $digits . str_repeat('0', $point - strlen($digits)),
            default => substr($digits, 0, $point) . '.' . substr($digits, $point),
        };
    }
}
