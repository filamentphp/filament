<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;

trait CanBeLengthConstrained
{
    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $length = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $maxLength = null;

    /** @var int | Expression<int> | Closure(mixed ...): ?int | null */
    protected int | Expression | Closure | null $minLength = null;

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

    public function getLength(Context $context): ?int
    {
        // Settings read an isolated copy of the form state, as `Context::prop()` gives the other lengths.
        return static::positiveLength($this->evaluate($this->length, $this->length instanceof Closure ? $context->inside('') : $context));
    }

    public function getMaxLength(Context $context): ?int
    {
        return static::positiveLength($context->prop('maxLength', $this->maxLength, $this));
    }

    public function getMinLength(Context $context): ?int
    {
        return static::positiveLength($context->prop('minLength', $this->minLength, $this));
    }

    /**
     * Describes the text in a JSON Schema from the fixed lengths. Callbacks and expressions set no limit.
     *
     * @return array<string, mixed>
     */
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

    /**
     * Counts characters, or the digits of a number. A length that isn't positive sets no limit.
     *
     * @return list<string>
     */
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
}
