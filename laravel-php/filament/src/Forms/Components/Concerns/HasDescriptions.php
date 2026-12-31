<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Context;
use Filament\Contracts\HasDescription;
use Filament\Expression;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;
use ReflectionMethod;
use stdClass;

/** Supporting text below each option of a field that uses `HasOptions`. */
trait HasDescriptions
{
    /** @var array<array-key, string | array{html: string, plain: string}> | Expression<mixed> | Closure */
    protected array | Expression | Closure $descriptions = [];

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
        return $this->getConfiguredDescriptions($context) ?: $this->getInferredDescriptions($context);
    }

    /**
     * Descriptions that travel with the options, such as an enum's.
     *
     * @return array<array-key, string | array{html: string, plain: string}>
     */
    protected function getInferredDescriptions(Context $context): array
    {
        return array_column($this->normalizeOptions($this->evaluateOptions($context)), 'description', 'value');
    }

    /** @return array<array-key, string | array{html: string, plain: string}> */
    protected function getConfiguredDescriptions(Context $context): array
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

    /** Inferred descriptions travel with their options, so a browser expression can replace both together. */
    protected function getDescriptionsProp(Context $context): object
    {
        return (object) (new ReflectionMethod($this, 'getDescriptions')->getDeclaringClass()->name === self::class
            ? $this->getConfiguredDescriptions($context)
            : $this->getDescriptions($context));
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
            throw new LogicException('Option descriptions must map option values to text or HTML.');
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
}
