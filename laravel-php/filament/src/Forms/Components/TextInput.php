<?php

namespace Filament\Forms\Components;

use Brick\Math\BigDecimal;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\HasAffixes;
use Filament\Forms\Rules\NumberValue;
use Illuminate\Support\Facades\Validator;
use LogicException;

class TextInput extends Field
{
    use HasAffixes;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = '';

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure $type = 'text';

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $length = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $maxLength = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $minLength = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $inputMode = null;

    /** @var bool | string | Expression<string> | Closure(mixed ...): (bool | string | null) | null */
    protected bool | string | Expression | Closure | null $autocomplete = null;

    /** @var bool | string | Expression<string> | Closure(mixed ...): (bool | string | null) | null */
    protected bool | string | Expression | Closure | null $autocapitalize = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReadOnly = false;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $telRegex = null;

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

    /** The message shown after copying unless `copyable()` sets another. */
    public const string DEFAULT_COPY_MESSAGE = 'Copied';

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

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /**
     * Sets both the minimum and maximum length.
     *
     * @param  int | Expression<int> | Closure | null  $length
     */
    public function length(int | Expression | Closure | null $length): static
    {
        $this->length = $length;
        $this->maxLength = $length;
        $this->minLength = $length;

        return $this;
    }

    /** @param int | Expression<int> | Closure | null $length */
    public function maxLength(int | Expression | Closure | null $length): static
    {
        $this->maxLength = $length;

        return $this;
    }

    /** @param int | Expression<int> | Closure | null $length */
    public function minLength(int | Expression | Closure | null $length): static
    {
        $this->minLength = $length;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $mode */
    public function inputMode(string | Expression | Closure | null $mode): static
    {
        $this->inputMode = $mode;

        return $this;
    }

    /** @param bool | string | Expression<string> | Closure | null $autocomplete */
    public function autocomplete(bool | string | Expression | Closure | null $autocomplete = true): static
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    /** @param bool | string | Expression<string> | Closure | null $autocapitalize */
    public function autocapitalize(bool | string | Expression | Closure | null $autocapitalize = true): static
    {
        $this->autocapitalize = $autocapitalize;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function readOnly(bool | Expression | Closure $condition = true): static
    {
        $this->isReadOnly = $condition;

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
            return $this->hasStateCleanup() ? $value : static::toNumber($value);
        }

        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => $value,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        if (is_string($value) && $this->hasStateCleanup() && $this->isNumber($context)) {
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

        $number = static fn (mixed $value): int | float | null => (is_int($value) || is_float($value)) ? $value : null;

        if (in_array($type, ['numeric', 'integer'], true)) {
            $schema = ['type' => $type === 'integer' ? 'integer' : 'number', 'minimum' => $number($this->minValue), 'maximum' => $number($this->maxValue)];
        } else {
            $length = static::positiveLength($this->length);
            $schema = [
                'type' => 'string',
                'format' => ['email' => 'email', 'url' => 'uri'][$type] ?? null,
                // Empty optional text is submitted as `null`.
                'minLength' => $isRequired ? ($length ?? static::positiveLength($this->minLength) ?? 1) : null,
                'maxLength' => $length ?? static::positiveLength($this->maxLength),
            ];
        }

        return array_filter($schema, static fn (mixed $value): bool => $value !== null);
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

    /**
     * Counts characters, or the digits of a number. A length that isn't positive sets no limit.
     *
     * @return list<string | Closure>
     */
    protected function getLengthRules(Context $context): array
    {
        $isNumber = $this->isNumber($context);

        if (($length = static::positiveLength($this->evaluate($this->length, $context))) !== null) {
            return [$isNumber ? $this->digitRule($context, "digits:{$length}") : "size:{$length}"];
        }

        $rules = [];

        if (($maxLength = static::positiveLength($this->evaluate($this->maxLength, $context))) !== null) {
            $rules[] = $isNumber ? $this->digitRule($context, "max_digits:{$maxLength}") : "max:{$maxLength}";
        }

        if (($minLength = static::positiveLength($this->evaluate($this->minLength, $context))) !== null) {
            $rules[] = $isNumber ? $this->digitRule($context, "min_digits:{$minLength}") : "min:{$minLength}";
        }

        return $rules;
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
            ...($this->getInputType($context) === 'tel' ? ['regex' => 'The :attribute field must be a valid phone number.'] : []),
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
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            ...$this->getAffixProps($context),
            'maxLength' => static::positiveLength($context->prop('maxLength', $this->maxLength, $this)),
            'minLength' => static::positiveLength($context->prop('minLength', $this->minLength, $this)),
            'inputMode' => $this->evaluateText($this->inputMode, $context, 'inputMode'),
            'autocomplete' => static::onOff($context->prop('autocomplete', $this->autocomplete, $this)),
            'autocapitalize' => static::onOff($context->prop('autocapitalize', $this->autocapitalize, $this)),
            'readOnly' => $this->evaluateBoolean($this->isReadOnly, $context, 'readOnly'),
            'datalist' => array_map(strval(...), array_values($context->prop('datalist', $this->datalist, $this) ?? [])),
            'revealable' => $this->evaluateBoolean($this->isRevealable, $context, 'revealable'),
            'copyable' => $this->evaluateBoolean($this->isCopyable, $context, 'copyable'),
            'copyMessage' => $this->evaluateText($this->copyMessage, $context, 'copyMessage') ?? static::DEFAULT_COPY_MESSAGE,
            'minValue' => $context->prop('minValue', $this->minValue, $this),
            'maxValue' => $context->prop('maxValue', $this->maxValue, $this),
            'step' => static::positiveStep($context->prop('step', $this->step, $this)),
        ];
    }

    protected static function positiveLength(mixed $length): ?int
    {
        return is_int($length) && $length > 0 ? $length : null;
    }

    /** `true` and `false` become `on` and `off`, as in the HTML attribute. */
    protected static function onOff(mixed $value): ?string
    {
        return match ($value) {
            true => 'on',
            false => 'off',
            default => is_string($value) && $value !== '' ? $value : null,
        };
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
