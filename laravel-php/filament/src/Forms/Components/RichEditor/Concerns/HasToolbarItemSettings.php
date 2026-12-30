<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\RichEditor;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Concerns\HasName;
use LogicException;

trait HasToolbarItemSettings
{
    use HasIcon;
    use HasName;

    protected RichEditor $editor;

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraAttributes = [];

    public function editor(RichEditor $editor): static
    {
        $this->editor = $editor;

        return $this;
    }

    public function getEditor(): RichEditor
    {
        return $this->editor;
    }

    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Expression<TValue> | Closure(mixed ...): TResult  $value
     * @return ($value is Closure ? TResult : TValue)
     */
    protected function evaluate(mixed $value, Context $context): mixed
    {
        return ($value instanceof Closure ? $context->inside('') : $context)->evaluate($value, $this->editor ?? null, [static::EVALUATION_IDENTIFIER => $this]);
    }

    public function getIcon(Context $context): ?string
    {
        $icon = $this->evaluate($this->icon, $context);

        if ($icon instanceof BackedEnum) {
            $icon = $icon->value;
        }

        if ($icon !== null && ! is_string($icon)) {
            throw new LogicException('An icon must be a string or a string-backed enum.');
        }

        return $icon === '' ? null : $icon;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraAttributes = [];
        }

        $this->extraAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, string | true> */
    public function getExtraAttributes(Context $context): array
    {
        $attributes = [];

        foreach ($this->extraAttributes as $registration) {
            foreach ($this->evaluate($registration, $context) as $name => $value) {
                if ($name === 'class' && is_string($value) && is_string($attributes[$name] ?? null)) {
                    $value = "{$attributes[$name]} {$value}";
                }

                if ($value === null || $value === false) {
                    unset($attributes[$name]);
                } else {
                    $attributes[$name] = $value === true ? true : (string) $value;
                }
            }
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    protected function getToolbarItemProps(Context $context): array
    {
        $icon = $this->getIcon($context);
        $attributes = $this->getExtraAttributes($context);

        return [
            ...($icon === null ? [] : ['icon' => $icon]),
            ...($attributes === [] ? [] : ['extraAttributes' => (object) $attributes]),
        ];
    }
}
