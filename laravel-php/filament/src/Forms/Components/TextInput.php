<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Rules\NumberValue;
use Filament\Schema;
use LogicException;

class TextInput extends Field
{
    protected mixed $default = '';

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure $inputType = 'text';

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $prefix = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $suffix = null;

    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $maxLength = 0;

    /** @var array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null */
    protected array | Expression | Closure | null $datalist = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReadOnly = false;

    /** @var bool | string | Expression<string> | Closure(mixed ...): (bool | string | null) | null */
    protected bool | string | Expression | Closure | null $autocomplete = null;

    /** @var string | Expression<string> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $autocapitalize = null;

    /** @var string | Expression<string> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $inputMode = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isRevealable = false;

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

    public function schema(array | Schema | Closure $components): static
    {
        if ($components instanceof Closure || Schema::from($components)->getComponents() !== []) {
            throw new LogicException('A text input cannot contain child components. Put them in a section.');
        }

        return parent::schema($components);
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

        if (! in_array($type, ['text', 'email', 'password', 'tel', 'search', 'url', 'numeric', 'integer'], true)) {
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

    /** @param string | Expression<string> | Closure | null $text */
    public function prefix(string | Expression | Closure | null $text): static
    {
        $this->prefix = $text;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function suffix(string | Expression | Closure | null $text): static
    {
        $this->suffix = $text;

        return $this;
    }

    /** @param int | Expression<int> | Closure $length */
    public function maxLength(int | Expression | Closure $length): static
    {
        $this->maxLength = $length;

        return $this;
    }

    /** @param array<string> | Expression<list<string>> | Closure(mixed ...): ?array<string> | null $values */
    public function datalist(array | Expression | Closure | null $values): static
    {
        $this->datalist = $values;

        return $this;
    }

    /**
     * Lets the user focus and select the value but not change it. The field still validates and submits the value the browser sends, so it isn't authorization: use `disabled()` to keep the server's value.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function readOnly(bool | Expression | Closure $condition = true): static
    {
        $this->isReadOnly = $condition;

        return $this;
    }

    /**
     * Sets the HTML `autocomplete` token, such as `email` or `new-password`: `true` sends `on`, `false` sends `off`, and `null` leaves it to the browser.
     *
     * @param  bool | string | Expression<string> | Closure  $autocomplete
     */
    public function autocomplete(bool | string | Expression | Closure | null $autocomplete = true): static
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    /**
     * Sets how a phone's keyboard capitalizes: `none`, `sentences`, `words` or `characters`, or `null` to leave it to the browser.
     *
     * @param  string | Expression<string> | Closure  $autocapitalize
     */
    public function autocapitalize(string | Expression | Closure | null $autocapitalize): static
    {
        $this->autocapitalize = $autocapitalize;

        return $this;
    }

    /**
     * Sets which keyboard a phone shows, as the HTML `inputmode` attribute does, or `null` to leave it to the input type. It doesn't change what the field accepts.
     *
     * @param  string | Expression<string> | Closure  $mode
     */
    public function inputMode(string | Expression | Closure | null $mode): static
    {
        $this->inputMode = $mode;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function revealable(bool | Expression | Closure $condition = true): static
    {
        $this->isRevealable = $condition;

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
            'prefix' => $this->evaluateText($this->prefix, $context, 'prefix'),
            'suffix' => $this->evaluateText($this->suffix, $context, 'suffix'),
            'maxLength' => max(0, $context->prop('maxLength', $this->maxLength, $this)) ?: null,
            'readOnly' => $this->evaluateBoolean($this->isReadOnly, $context, 'readOnly'),
            'autocomplete' => match ($autocomplete = $context->prop('autocomplete', $this->autocomplete, $this)) {
                true => 'on',
                false => 'off',
                '' => null,
                default => $autocomplete,
            },
            'autocapitalize' => $this->evaluateKeyword($this->autocapitalize, $context, 'autocapitalize', ['none', 'sentences', 'words', 'characters']),
            'inputMode' => $this->evaluateKeyword($this->inputMode, $context, 'inputMode', ['none', 'text', 'decimal', 'numeric', 'tel', 'search', 'email', 'url']),
            'datalist' => array_map(strval(...), array_values($context->prop('datalist', $this->datalist, $this) ?? [])),
            'revealable' => $this->evaluateBoolean($this->isRevealable, $context, 'revealable'),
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

    /**
     * @param  string | Expression<string> | Closure(mixed ...): ?string | null  $value
     * @param  list<string>  $keywords
     */
    protected function evaluateKeyword(string | Expression | Closure | null $value, Context $context, string $prop, array $keywords): ?string
    {
        $keyword = $context->prop($prop, $value, $this);

        if (blank($keyword)) {
            return null;
        }

        if (! in_array($keyword, $keywords, true)) {
            throw new LogicException("Unsupported text input {$prop} [{$keyword}].");
        }

        return $keyword;
    }
}
