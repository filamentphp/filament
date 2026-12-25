<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait HasTextInputSettings
{
    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $length = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $maxLength = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $minLength = null;

    /** @var bool | string | Expression<string> | Closure(mixed ...): (bool | string | null) | null */
    protected bool | string | Expression | Closure | null $autocomplete = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReadOnly = false;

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

    /** @param bool | string | Expression<string> | Closure | null $autocomplete */
    public function autocomplete(bool | string | Expression | Closure | null $autocomplete = true): static
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function readOnly(bool | Expression | Closure $condition = true): static
    {
        $this->isReadOnly = $condition;

        return $this;
    }

    public function getPlaceholder(Context $context): ?string
    {
        return $this->evaluateText($this->placeholder, $context, 'placeholder');
    }

    public function getAutocomplete(Context $context): ?string
    {
        return static::onOff($context->prop('autocomplete', $this->autocomplete, $this));
    }

    public function isReadOnly(Context $context): bool
    {
        return $this->evaluateBoolean($this->isReadOnly, $context, 'readOnly');
    }

    public function getLength(Context $context): ?int
    {
        if ($this->length instanceof Closure) {
            $context = $context->inside('');
        }

        return static::positiveLength($this->evaluate($this->length, $context));
    }

    public function getMaxLength(Context $context): ?int
    {
        return static::positiveLength($context->prop('maxLength', $this->maxLength, $this));
    }

    public function getMinLength(Context $context): ?int
    {
        return static::positiveLength($context->prop('minLength', $this->minLength, $this));
    }

    /** @return array<string, mixed> */
    protected function getTextJsonSchema(bool $isRequired, ?string $format = null): array
    {
        $length = static::positiveLength($this->length);

        return array_filter([
            'type' => 'string',
            'format' => $format,
            // Empty optional text is submitted as `null`.
            'minLength' => $isRequired ? ($length ?? static::positiveLength($this->minLength) ?? 1) : null,
            'maxLength' => $length ?? static::positiveLength($this->maxLength),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return list<string> */
    protected function getLengthValidationRules(Context $context, bool $isNumber = false): array
    {
        if (($length = $this->getLength($context)) !== null) {
            return [$isNumber ? "digits:{$length}" : "size:{$length}"];
        }

        $rules = [];

        if (($maxLength = $this->getMaxLength($context)) !== null) {
            $rules[] = $isNumber ? "max_digits:{$maxLength}" : "max:{$maxLength}";
        }

        if (($minLength = $this->getMinLength($context)) !== null) {
            $rules[] = $isNumber ? "min_digits:{$minLength}" : "min:{$minLength}";
        }

        return $rules;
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

    protected static function toText(mixed $value): mixed
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => $value,
        };
    }
}
