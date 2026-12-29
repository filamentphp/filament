<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use LogicException;

trait HasTabLabel
{
    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isLabelHidden = false;

    /** @param string | Htmlable | Expression<string | null> | Closure(mixed ...): (string | Htmlable | null) | null $label */
    public function __construct(
        protected string | Htmlable | Expression | Closure | null $label = null,
    ) {}

    /** @param string | Htmlable | Expression<string | null> | Closure | null $label */
    public static function make(string | Htmlable | Expression | Closure | null $label = null): static
    {
        return app(static::class, ['label' => $label]);
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $label */
    public function label(string | Htmlable | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    public function getKey(): ?string
    {
        $key = parent::getKey();

        if ($key !== null || ! is_string($this->label)) {
            return $key;
        }

        $slug = Str::slug(Str::transliterate($this->label, strict: true));
        $path = $this->getStatePath();

        return $slug === '' ? null : $slug . '::' . (filled($path) ? "{$path}::" : '') . $this->getType();
    }

    /** @return array<string, mixed> */
    protected function getLabelProps(Context $context): array
    {
        $label = $this->label;

        if ($label instanceof Expression) {
            $label = $label->mapResults(static fn (mixed $value): ?string => is_string($value) || $value === null
                ? $value
                : throw new LogicException('Tab label expressions must return strings or null.'));
        }

        $label = $context->prop('label', $label, $this);

        if ($label !== null && ! is_string($label) && ! ($label instanceof Htmlable)) {
            throw new LogicException('Tab labels must be a string, an Htmlable or null.');
        }

        return [
            'label' => $label === null ? null : Html::content($label),
            ...($this->isLabelHidden === false ? [] : ['hiddenLabel' => $this->evaluateBoolean($this->isLabelHidden, $context, 'hiddenLabel')]),
        ];
    }
}
