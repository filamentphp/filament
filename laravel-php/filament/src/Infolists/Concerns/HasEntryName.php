<?php

namespace Filament\Infolists\Concerns;

use ArrayAccess;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Concerns\HasName;
use Illuminate\Support\Arr;
use LogicException;

trait HasEntryName
{
    use HasName;

    protected string $defaultLabel;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isLabelHidden = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isLabelInline = null;

    public function __construct(protected string $name)
    {
        if (preg_match('/(?:\A|\.)[\p{Z}\x{0009}-\x{000D}\x{0085}]*(?:\.|\z)/u', $name) !== 0) {
            throw new LogicException('Entry names must not contain blank segments.');
        }

        $this->defaultLabel = static::generateDefaultLabel($name);

        if (static::isBlank($this->defaultLabel)) {
            throw new LogicException('An entry name must generate a nonblank label.');
        }
    }

    protected function getEntryPath(Context $context): string
    {
        $prefix = $context->getEntryScope()['path'] ?? '';

        return $prefix === '' ? $this->getName() : $prefix . '.' . $this->getName();
    }

    protected function getSubjectState(Context $context): mixed
    {
        $state = $context->getSubject();

        // Native array keys distinguish canonical list indices from literal map keys such as `01`.
        foreach (explode('.', $this->getEntryPath($context)) as $segment) {
            $state = (is_array($state) || $state instanceof ArrayAccess) && Arr::exists($state, $segment)
                ? $state[$segment]
                : ($state->{$segment} ?? null);
        }

        return $state;
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function inlineLabel(bool | Expression | Closure | null $condition = true): static
    {
        $this->isLabelInline = $condition;

        return $this;
    }

    protected static function isBlank(string $value): bool
    {
        return ! preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $value);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $valueProps
     * @return array<string, mixed>
     */
    protected function getEntryProps(Context $context, array $parameters, array $valueProps = []): array
    {
        $label = $this->label instanceof Expression ? $this->label->orIfBlank($this->defaultLabel) : $this->label;
        $label = $context->prop('label', $label, $this, $parameters);

        return [
            'label' => is_string($label) && ! static::isBlank($label) ? $label : $this->defaultLabel,
            ...$valueProps,
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder', $parameters),
            'hiddenLabel' => $this->evaluateBoolean($this->isLabelHidden, $context, 'hiddenLabel', $parameters),
            'inlineLabel' => $this->evaluateBoolean($this->isLabelInline ?? $context->getEntryScope()['inlineLabel'] ?? false, $context, 'inlineLabel', $parameters),
        ];
    }

    /**
     * @param  string | Expression<string | null> | Closure(mixed ...): (string | null) | null  $setting
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateText(string | Expression | Closure | null $setting, Context $context, string $name, array $parameters): ?string
    {
        $text = $context->prop($name, $setting, $this, $parameters);

        return $text === '' ? null : $text;
    }
}
