<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\HasAffixes;
use Filament\Forms\Rules\NumberValue;
use LogicException;

class TextInput extends Field
{
    use HasAffixes;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected mixed $default = '';

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure $inputType = 'text';

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $maxLength = 0;

    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $minLength = 0;

    /** @var array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null */
    protected array | Expression | Closure | null $datalist = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isRevealable = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCopyable = false;

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure | null $copyMessage = null;

    /** @var int | float | Expression<int | float> | Closure(mixed ...): (int | float) */
    protected int | float | Expression | Closure $copyMessageDuration = 2000;

    /** @var int | float | Expression<int | float> | Closure(mixed ...): (int | float | null) | null */
    protected int | float | Expression | Closure | null $minValue = null;

    /** @var int | float | Expression<int | float> | Closure(mixed ...): (int | float | null) | null */
    protected int | float | Expression | Closure | null $maxValue = null;

    /** @var int | float | Expression<int | float> | Closure(mixed ...): (int | float) */
    protected int | float | Expression | Closure $step = 1;

    /** The largest integer the browser holds exactly, 2⁵³ − 1. */
    public const int MAX_SAFE_INTEGER = 9007199254740991;

    /** The most significant digits a numeric input's value may have, which the browser holds exactly. */
    public const int MAX_SIGNIFICANT_DIGITS = 15;

    public function getType(): string
    {
        return 'text-input';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function hasLocalItemDefault(): bool
    {
        return is_string($this->inputType) && parent::hasLocalItemDefault();
    }

    /** @param string | Expression<string> | Closure $type */
    public function inputType(string | Expression | Closure $type): static
    {
        $this->inputType = $type;

        return $this;
    }

    public function getInputType(Context $context): string
    {
        $type = $this->evaluate($this->inputType, $context);

        if (! in_array($type, ['text', 'email', 'password', 'tel', 'url', 'numeric', 'integer'], true)) {
            throw new LogicException("Unsupported text input type [{$type}].");
        }

        return $type;
    }

    public function email(): static
    {
        return $this->inputType('email');
    }

    public function password(): static
    {
        return $this->inputType('password');
    }

    public function tel(): static
    {
        return $this->inputType('tel');
    }

    public function url(): static
    {
        return $this->inputType('url');
    }

    public function numeric(): static
    {
        return $this->inputType('numeric');
    }

    public function integer(): static
    {
        return $this->inputType('integer');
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

    /** @param int | float | Expression<int | float> | Closure $step */
    public function step(int | float | Expression | Closure $step): static
    {
        $this->step = $step;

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

    /** A step that isn't positive counts as `1`. */
    public function getStep(Context $context): int | float
    {
        return static::positiveStep($this->evaluate($this->step, $context));
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function placeholder(string | Expression | Closure | null $text): static
    {
        $this->placeholder = $text;

        return $this;
    }

    /** @param int | Expression<int> | Closure $length */
    public function maxLength(int | Expression | Closure $length): static
    {
        $this->maxLength = $length;

        return $this;
    }

    /** @param int | Expression<int> | Closure $length */
    public function length(int | Expression | Closure $length): static
    {
        return $this->minLength($length)->maxLength($length);
    }

    /** @param int | Expression<int> | Closure $length */
    public function minLength(int | Expression | Closure $length): static
    {
        $this->minLength = $length;

        return $this;
    }

    /** @param array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null $values */
    public function datalist(array | Expression | Closure | null $values): static
    {
        $this->datalist = $values;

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
     * @param  int | float | Expression<int | float> | Closure  $copyMessageDuration
     */
    public function copyable(
        bool | Expression | Closure $condition = true,
        string | Expression | Closure | null $copyMessage = null,
        int | float | Expression | Closure $copyMessageDuration = 2000,
    ): static {
        $this->isCopyable = $condition;
        $this->copyMessage = $copyMessage;
        $this->copyMessageDuration = $copyMessageDuration;

        return $this;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        if ($this->isNumber($context)) {
            return static::toNumber($value);
        }

        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => $value,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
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

    protected function getTypeRules(Context $context): array
    {
        return $this->isNumber($context)
            ? ['numeric', app(NumberValue::class, ['input' => $this, 'context' => $context])]
            : ['string'];
    }

    public function getRules(Context $context): array
    {
        $rules = parent::getRules($context);

        if ($this->isNumber($context)) {
            return $rules;
        }

        $minLength = $this->evaluate($this->minLength, $context);

        if ($minLength > 0) {
            $rules[] = 'min:' . $minLength;
        }

        $length = $this->evaluate($this->maxLength, $context);

        if ($length > 0) {
            $rules[] = 'max:' . $length;
        }

        return match ($this->getInputType($context)) {
            'email' => [...$rules, 'email'],
            'url' => [...$rules, 'url:http,https'],
            'tel' => [...$rules, 'regex:/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r .\/0-9]*$/D'],
            default => $rules,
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
        if ($this->inputType instanceof Expression) {
            $context->prop('type', $this->inputType, $this);
        }

        return [
            ...parent::getProps($context),
            'type' => $this->getInputType($context),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            ...$this->getAffixProps($context),
            'minLength' => max(0, $context->prop('minLength', $this->minLength, $this)) ?: null,
            'maxLength' => max(0, $context->prop('maxLength', $this->maxLength, $this)) ?: null,
            'datalist' => array_map(strval(...), array_values($context->prop('datalist', $this->datalist, $this) ?? [])),
            'revealable' => $this->evaluateBoolean($this->isRevealable, $context, 'revealable'),
            'copyable' => $this->evaluateBoolean($this->isCopyable, $context, 'copyable'),
            'copyMessage' => $this->evaluateText($this->copyMessage, $context, 'copyMessage'),
            'copyMessageDuration' => $context->prop('copyMessageDuration', $this->copyMessageDuration, $this),
            'minValue' => $context->prop('minValue', $this->minValue, $this),
            'maxValue' => $context->prop('maxValue', $this->maxValue, $this),
            'step' => static::positiveStep($context->prop('step', $this->step, $this)),
        ];
    }

    protected static function positiveStep(mixed $step): int | float
    {
        return (is_int($step) || is_float($step)) && $step > 0 && is_finite($step) ? $step : 1;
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
