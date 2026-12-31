<?php

namespace Filament\Actions;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Components\Badge;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\DropdownItem;
use Filament\Schemas\Components\IconButton;
use Filament\Schemas\Components\Link;
use Filament\Schemas\Components\Trigger;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Contracts\RendersDisabledState;
use Illuminate\Support\Str;
use LogicException;

abstract class ActionTrigger extends Component implements RendersDisabledState
{
    use HasIcon;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | Expression<string> | Closure(mixed ...): string */
    protected string | Expression | Closure $label;

    protected string | BackedEnum | Expression | Closure | null $color = null;

    protected string | bool $parentForm = true;

    /** @var array<string, mixed> */
    protected array $options = [];

    /** @var array<string, bool | Expression<bool> | Closure> */
    protected array $flags = [];

    protected ?Trigger $trigger = null;

    protected ?Trigger $defaultTrigger = null;

    /** @var list<Closure(Trigger): (Trigger | null | void)> */
    protected array $triggerCallbacks = [];

    protected bool $isInMenu = false;

    public function statePath(?string $path): static
    {
        throw new LogicException('Actions and action groups cannot set a state path.');
    }

    public function afterStateUpdated(?Closure $callback): static
    {
        throw new LogicException('Actions and action groups cannot register state update hooks.');
    }

    /** @internal
     * @return array{grow?: bool, growWhen?: array<string, mixed>}
     */
    public function getGrowthProps(Context $context): array
    {
        // Actions keep their natural width in a flex layout unless they opt in to growth.
        return $this->canGrow === null ? ['grow' => false] : parent::getGrowthProps($context);
    }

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

    protected function option(string $name, mixed $value): static
    {
        if ($value === null) {
            unset($this->options[$name]);
        } else {
            $this->options[$name] = $value;
        }

        return $this;
    }

    /** @internal */
    final public function opensFromUrl(): bool
    {
        return ($this->flags['openFromUrl'] ?? false) !== false;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    protected function flag(string $name, bool | Expression | Closure $condition): static
    {
        $this->flags[$name] = $condition;

        return $this;
    }

    /**
     * Replaces the trigger, or adds a callback that customizes the trigger the action ends up with when it
     * renders, after shortcuts such as `link()` and the default from the slot the action is in.
     *
     * @param  Trigger | (Closure(Trigger): (Trigger | null | void))  $trigger
     */
    public function trigger(Trigger | Closure $trigger): static
    {
        if ($trigger instanceof Closure) {
            $this->triggerCallbacks[] = $trigger;

            return $this;
        }

        $this->trigger = $trigger;
        $this->triggerCallbacks = [];

        return $this;
    }

    /** Sets the trigger a slot gives its actions. An explicit `trigger()` or shortcut wins regardless of order, and uses this trigger's size unless it sets its own. */
    public function defaultTrigger(?Trigger $trigger): static
    {
        $this->defaultTrigger = $trigger;

        return $this;
    }

    public function button(): static
    {
        $this->trigger = Button::make();

        return $this;
    }

    public function link(): static
    {
        $this->trigger = Link::make();

        return $this;
    }

    public function iconButton(): static
    {
        $this->trigger = IconButton::make();

        return $this;
    }

    /** Draws the trigger as a badge. A button's badge count is set on its trigger, such as `Button::make()->badge(3)`. */
    public function badge(): static
    {
        if (func_num_args() > 0) {
            throw new LogicException('`badge()` draws the trigger as a badge and takes no arguments. Set a badge count on the trigger, such as `trigger(fn (Button $button) => $button->badge(3))`.');
        }

        $this->trigger = Badge::make();

        return $this;
    }

    /** @internal Draws the trigger as a menu item, which wins over every other trigger. */
    public function inMenu(bool $condition = true): static
    {
        $this->isInMenu = $condition;

        return $this;
    }

    abstract protected function getBuiltInTrigger(): Trigger;

    /** @internal */
    public function getTrigger(): Trigger
    {
        $trigger = match (true) {
            $this->isInMenu => $this->trigger instanceof DropdownItem ? $this->trigger : ($this->defaultTrigger instanceof DropdownItem ? $this->defaultTrigger : DropdownItem::make()),
            default => $this->trigger ?? $this->defaultTrigger ?? $this->getBuiltInTrigger(),
        };
        $trigger = clone $trigger;

        if ((! $this->isInMenu) && ($this->trigger !== null) && ($this->defaultTrigger !== null)) {
            $trigger->defaultSizeFrom($this->defaultTrigger);
        }

        foreach ($this->triggerCallbacks as $callback) {
            $result = $callback($trigger);

            if ($result instanceof Trigger) {
                $trigger = $result;
            }
        }

        if ($this->isInMenu !== ($trigger instanceof DropdownItem)) {
            throw new LogicException($this->isInMenu ? 'An action in a dropdown menu must use a dropdown item trigger.' : 'A dropdown item trigger must be in an action group\'s dropdown menu.');
        }

        return $trigger;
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

    /**
     * The label for text the server renders, or `null` when only the browser can evaluate it.
     *
     * @internal
     */
    public function getServerLabel(Context $context): ?string
    {
        return $this->label instanceof Expression ? null : (string) $context->evaluate($this->label, $this);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function getTriggerProps(Context $context, bool $omitDefaultTrigger = false): array
    {
        $color = $context->prop('color', $this->color, $this);

        return [
            'label' => $context->prop('label', $this->label, $this),
            ...$this->getIconProps($context, $this),
            ...($this->color !== null ? ['color' => $color === null ? null : Color::resolveName($color, 'action')] : []),
            'disabled' => $this->isDisabled($context),
            ...($omitDefaultTrigger && $this->trigger === null && $this->defaultTrigger === null && ! $this->triggerCallbacks ? [] : $this->getTrigger()->getProps($context, $this)),
        ];
    }

    public function getProps(Context $context): array
    {
        $props = $this->getTriggerProps($context);

        foreach ($this->options as $name => $option) {
            $value = $context->prop($name, $option, $this);

            if ($name === 'successRedirectUrl' && $value === null) {
                continue;
            }

            $props[$name] = $name === 'arguments' ? (object) $value : $value;
        }

        foreach ($this->flags as $name => $condition) {
            $props[$name] = $this->evaluateBoolean($condition, $context, $name);
        }

        return $props;
    }
}
