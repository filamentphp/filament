<?php

namespace Filament\Actions;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\HasIcon;
use Illuminate\Support\Str;
use LogicException;

abstract class ActionTrigger extends Component
{
    use HasIcon;

    protected string | Expression | Closure $label;

    protected string | BackedEnum | Expression | Closure | null $color = null;

    protected string | bool $parentForm = true;

    public function parentForm(string | bool $form = true): static
    {
        $this->parentForm = $form;

        return $this;
    }

    /** @internal */
    public function getParentForm(?string $primary): ?string
    {
        return match ($this->parentForm) {
            true => $primary,
            false => null,
            default => $this->parentForm,
        };
    }

    public function __construct(string $key)
    {
        $this->key = $key;
        $this->label = Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab(Str::afterLast($key, '.'))));
    }

    public static function make(string $key): static
    {
        return app(static::class, ['key' => $key]);
    }

    /** @param string | Expression<string> | Closure $label */
    public function label(string | Expression | Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function color(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function validate(): void
    {
        if ($this->key === null || $this->key === '') {
            throw new LogicException('An action needs a key.');
        }
    }

    public function canMoveLocalItems(): bool
    {
        // Action callbacks receive the item's index, including when checking authorization.
        return false;
    }

    public function getProps(Context $context): array
    {
        $color = $context->prop('color', $this->color, $this);

        return [
            'label' => $context->prop('label', $this->label, $this),
            ...$this->getIconProps($context, $this),
            ...($this->color !== null ? ['color' => $color === null ? null : Color::resolveName($color, 'action')] : []),
            'disabled' => $this->isDisabled($context),
        ];
    }
}
