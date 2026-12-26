<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Alignment;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\IconSize;
use Filament\Schema;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\HeadingLevel;
use Filament\Schemas\Slot;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

class Callout extends Component
{
    use HasIcon;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | Htmlable | Expression<string | null> | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Expression | Closure | null $description = null;

    /** @var HeadingLevel | Expression<HeadingLevel | string> | Closure(mixed ...): HeadingLevel */
    protected HeadingLevel | Expression | Closure $headingLevel = HeadingLevel::H2;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $status = null;

    protected bool $hasColor = false;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $iconColor = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $iconSize = null;

    /** @var list<Action | ActionGroup | Closure> */
    protected array $footerActions = [];

    /** @var list<Action | ActionGroup | Closure> */
    protected array $controlActions = [];

    /** @var Alignment | Expression<Alignment | string | null> | Closure(mixed ...): (Alignment | null) | null */
    protected Alignment | Expression | Closure | null $footerActionsAlignment = null;

    /** @param string | Htmlable | Expression<string | null> | Closure | null $heading */
    public function __construct(
        protected string | Htmlable | Expression | Closure | null $heading = null,
    ) {}

    /** @param string | Htmlable | Expression<string | null> | Closure | null $heading */
    public static function make(string | Htmlable | Expression | Closure | null $heading = null): static
    {
        return app(static::class, ['heading' => $heading]);
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $heading */
    public function heading(string | Htmlable | Expression | Closure | null $heading = null): static
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param HeadingLevel | Expression<HeadingLevel | string> | Closure $level */
    public function headingLevel(HeadingLevel | Expression | Closure $level): static
    {
        $this->headingLevel = $level;

        return $this;
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $description */
    public function description(string | Htmlable | Expression | Closure | null $description = null): static
    {
        $this->description = $description;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $status */
    public function status(string | Expression | Closure | null $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function danger(): static
    {
        return $this->status('danger');
    }

    public function info(): static
    {
        return $this->status('info');
    }

    public function success(): static
    {
        return $this->status('success');
    }

    public function warning(): static
    {
        return $this->status('warning');
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function color(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->hasColor = true;
        $this->color = $color;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function iconColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->iconColor = $color;

        return $this;
    }

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function iconSize(IconSize | string | Expression | Closure | null $size): static
    {
        $this->iconSize = $size;

        return $this;
    }

    /** @param list<Action | ActionGroup | Closure> $actions */
    public function actions(array $actions): static
    {
        return $this->footerActions($actions);
    }

    /** @param list<Action | ActionGroup | Closure> $actions */
    public function footerActions(array $actions): static
    {
        $this->footerActions = [...$this->footerActions, ...$actions];

        return $this;
    }

    /** @param Alignment | Expression<Alignment | string | null> | Closure | null $alignment */
    public function footerActionsAlignment(Alignment | Expression | Closure | null $alignment): static
    {
        $this->footerActionsAlignment = $alignment;

        return $this;
    }

    /** @param list<Action | ActionGroup | Closure> $actions */
    public function controlActions(array $actions): static
    {
        $this->controlActions = [...$this->controlActions, ...$actions];

        return $this;
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function footer(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        $this->footerActions = [];

        return $this->contentSlot('footer', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function controls(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        $this->controlActions = [];

        return $this->contentSlot('controls', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    protected function contentSlot(string $name, array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots[$name]);

            return $this;
        }

        return $this->slot($name, $components instanceof Closure
            ? static fn (Context $context, Callout $component): Schema => Slot::toContentSchema($component->evaluate($components, $context))
            : Slot::toContentSchema($components));
    }

    protected function assertCanUseSlot(string $name): void
    {
        if (! in_array($name, ['footer', 'controls'], true)) {
            throw new LogicException("Unsupported slot [{$name}] on [callout].");
        }
    }

    public function getSlots(): array
    {
        $slots = $this->slots;

        foreach (['footer' => $this->footerActions, 'controls' => $this->controlActions] as $name => $actions) {
            if (isset($slots[$name])) {
                $slots[$name] = clone $slots[$name];
            } elseif ($actions !== []) {
                $slot = app(Slot::class, ['name' => $name, 'owner' => $this]);
                $slot->schema($name === 'footer' ? $this->getFooterActionsSchema() : Schema::start([]));

                foreach ($actions as $action) {
                    $slot->appendActions($action instanceof Closure ? $action : [$action]);
                }

                $slots[$name] = $slot;
            } else {
                continue;
            }

            $slots[$name]->smallActionTriggers($name === 'controls' ? Button::make() : Link::make());
        }

        return array_values($slots);
    }

    /** @return Schema | Closure(Context): Schema */
    protected function getFooterActionsSchema(): Schema | Closure
    {
        $schema = static fn (Alignment | string | null $alignment): Schema => match (is_string($alignment) ? Alignment::from($alignment) : $alignment) {
            Alignment::End, Alignment::Right => Schema::end([]),
            Alignment::Center => Schema::center([]),
            Alignment::Between, Alignment::Justify => Schema::between([]),
            default => Schema::start([]),
        };

        return $this->footerActionsAlignment instanceof Closure || $this->footerActionsAlignment instanceof Expression
            ? fn (Context $context): Schema => $schema($this->evaluate($this->footerActionsAlignment, $context->inside('')))
            : $schema($this->footerActionsAlignment);
    }

    public function getType(): string
    {
        return 'callout';
    }

    public function getProps(Context $context): array
    {
        $props = [
            'heading' => $this->getTextProp($context, 'heading', $this->heading),
            'description' => $this->getTextProp($context, 'description', $this->description),
            ...$this->getIconProps($context, $this),
        ];

        if ($this->headingLevel !== HeadingLevel::H2) {
            $level = $context->prop('headingLevel', $this->headingLevel, $this);
            $level = $level instanceof HeadingLevel ? $level->value : $level;

            if (HeadingLevel::tryFrom($level) === null) {
                throw new LogicException("Unsupported callout heading level [{$level}].");
            }

            $props['headingLevel'] = $level;
        }

        if ($this->status !== null) {
            $status = $context->prop('status', $this->status, $this);
            $props['status'] = $status === '' ? null : $status;
        }

        if ($this->hasColor) {
            $color = $context->prop('color', $this->color, $this);
            $props['color'] = $color === null ? null : Color::resolveName($color, 'callout');
        }

        if ($this->iconColor !== null) {
            $color = $context->prop('iconColor', $this->iconColor, $this);
            $props['iconColor'] = $color === null ? null : Color::resolveName($color, 'callout icon');
        }

        if ($this->iconSize !== null) {
            $normalize = static function (mixed $size): ?string {
                $size = $size instanceof IconSize ? $size->value : $size;

                if (! in_array($size, [null, 'sm', 'md', 'lg'], true)) {
                    throw new LogicException(sprintf('Unsupported callout icon size [%s].', var_export($size, true)));
                }

                return $size;
            };
            $size = $this->iconSize instanceof Expression ? $this->iconSize->mapResults($normalize) : $this->iconSize;
            $props['iconSize'] = $normalize($context->prop('iconSize', $size, $this));
        }

        return $props;
    }

    /**
     * @param  string | Htmlable | Expression<string | null> | Closure | null  $setting
     * @return string | array{html: string, plain: string} | null
     */
    protected function getTextProp(Context $context, string $name, string | Htmlable | Expression | Closure | null $setting): string | array | null
    {
        if ($setting instanceof Expression) {
            $setting = $setting->mapResults(static fn (mixed $value): ?string => is_string($value) || ($value === null)
                ? $value
                : throw new LogicException("Callout {$name} expressions must return text."));
        }

        $value = $context->prop($name, $setting, $this);

        if (($value === null) || ($value === '')) {
            return null;
        }

        if (! is_string($value) && ! ($value instanceof Htmlable)) {
            throw new LogicException("The callout {$name} must be a string or an Htmlable.");
        }

        return Html::content($value);
    }
}
