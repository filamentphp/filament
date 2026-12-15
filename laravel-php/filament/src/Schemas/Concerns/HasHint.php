<?php

namespace Filament\Schemas\Concerns;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Slot;
use LogicException;

trait HasHint
{
    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $hint = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $hintIcon = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $hintIconTooltip = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $hintColor = null;

    /** @var list<Action | ActionGroup | Closure> */
    protected array $hintActions = [];

    /** @param string | Expression<string> | Closure | null $hint */
    public function hint(string | Expression | Closure | null $hint): static
    {
        $this->hint = $hint;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function hintColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->hintColor = $color instanceof Expression ? $color->orIfNull('gray') : $color;

        return $this;
    }

    /**
     * @param  string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null  $icon
     * @param  string | Expression<string> | Closure | null  $tooltip
     */
    public function hintIcon(string | BackedEnum | Expression | Closure | null $icon, string | Expression | Closure | null $tooltip = null): static
    {
        $this->hintIcon = $icon;

        if (func_num_args() >= 2) {
            $this->hintIconTooltip($tooltip);
        }

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $tooltip */
    public function hintIconTooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->hintIconTooltip = $tooltip;

        return $this;
    }

    public function hintAction(Action | ActionGroup | Closure $action): static
    {
        return $this->hintActions([$action]);
    }

    /** @param list<Action | ActionGroup | Closure> $actions */
    public function hintActions(array $actions): static
    {
        $this->hintActions = [...$this->hintActions, ...$actions];

        return $this;
    }

    /** An entry without a key has no key to prefix its action keys, so its name does instead. */
    protected function getActionSlotKey(string $slot): string
    {
        return ($this->getKey() === null ? "{$this->getName()}." : '') . "@{$slot}";
    }

    protected function getHintActionsSlot(): ?Slot
    {
        if ($this->hintActions === []) {
            return null;
        }

        return app(Slot::class, ['name' => 'hintActions', 'owner' => $this])
            ->key($this->getActionSlotKey('hintActions'))
            ->statePath('')
            ->smallActionTriggers()
            ->schema(function (Context $context): array {
                $actions = [];

                foreach ($this->hintActions as $action) {
                    $action = $this->evaluate($action, $context->forComponent($this));

                    if ($action !== null) {
                        $actions[] = $action;
                    }
                }

                return $actions;
            });
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{hint?: string | null, hintIcon?: string | null, hintIconTooltip?: string | null, hintColor?: string}
     */
    protected function getHintProps(Context $context, array $parameters = []): array
    {
        $props = [];

        if ($this->hint !== null) {
            $props['hint'] = $this->evaluateText($this->hint, $context, 'hint', $parameters);
        }

        if ($this->hintIcon !== null) {
            $icon = $context->prop('hintIcon', $this->hintIcon, $this, $parameters);
            $icon = $icon instanceof BackedEnum ? $icon->value : $icon;

            if ($icon !== null && ! is_string($icon)) {
                throw new LogicException('A hint icon must be a string or a string-backed enum.');
            }

            $props['hintIcon'] = $icon;
        }

        if ($this->hintIconTooltip !== null) {
            $props['hintIconTooltip'] = $this->evaluateText($this->hintIconTooltip, $context, 'hintIconTooltip', $parameters);
        }

        if ($this->hintColor !== null) {
            $props['hintColor'] = Color::resolveName($context->prop('hintColor', $this->hintColor, $this, $parameters) ?? 'gray', 'text');
        }

        return $props;
    }
}
