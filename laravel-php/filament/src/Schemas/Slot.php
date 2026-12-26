<?php

namespace Filament\Schemas;

use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\ActionTrigger;
use Filament\Context;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\IconButton;
use Filament\Schemas\Components\Link;
use Filament\Size;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

/** @internal */
class Slot extends Component
{
    protected Button | IconButton | Link | null $smallActionTrigger = null;

    /** @var list<list<Component> | Closure(Context): list<Component> | Closure(mixed ...): (list<Component> | Component | Schema | null)> */
    protected array $additionalActions = [];

    public function __construct(
        protected string $name,
        protected Component $owner,
        public bool $allowsFields = true,
    ) {
        if (! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $name)) {
            throw new LogicException('A slot name must start with a letter and contain only letters, digits, underscores or hyphens.');
        }

        $this->key($name)->statePath($name);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null $components */
    public static function toContentSchema(array | Schema | Component | string | Htmlable | null $components): Schema
    {
        if ($components instanceof Schema) {
            return $components;
        }

        return Schema::make()->components(static::toContentComponents($components));
    }

    /**
     * @param  list<Component | string | Htmlable> | Component | string | Htmlable | null  $components
     * @return list<Component | string | Htmlable>
     */
    public static function toContentComponents(array | Component | string | Htmlable | null $components): array
    {
        return is_array($components) ? $components : ($components === null ? [] : [$components]);
    }

    public function smallActionTriggers(Button | IconButton | Link | null $trigger = null): static
    {
        $this->smallActionTrigger = $trigger ?? (in_array($this->name, ['prefixActions', 'suffixActions'], true)
            ? IconButton::make()
            : Link::make());

        return $this;
    }

    /** @param list<Component> | Closure(Context): list<Component> | Closure(mixed ...): (list<Component> | Component | Schema | null) $actions */
    public function appendActions(array | Closure $actions): void
    {
        $this->additionalActions[] = $actions;
    }

    public function needsFieldIndex(): bool
    {
        return $this->name === 'suffixActions' && $this->additionalActions !== [];
    }

    public function hasDynamicSchema(): bool
    {
        return parent::hasDynamicSchema() || array_any($this->additionalActions, static fn ($actions): bool => $actions instanceof Closure);
    }

    /** @param array<string, mixed> $parameters */
    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        $schema = parent::getSchema($context, $parameters);

        if ($this->smallActionTrigger === null) {
            return $schema;
        }

        $components = $schema->getComponents();

        foreach ($this->additionalActions as $actions) {
            if ($actions instanceof Closure) {
                if ($context === null) {
                    continue;
                }

                $actions = $this->evaluate($actions, $context->forComponent($this->owner)->inside(''), $parameters);
            }

            array_push($components, ...($actions instanceof Schema ? $actions->getComponents() : static::toContentComponents($actions)));
        }

        foreach ($components as $index => $component) {
            if (! $component instanceof ActionTrigger) {
                continue;
            }

            // The same action can also appear outside this slot.
            $trigger = $component instanceof ActionGroup ? IconButton::make() : clone $this->smallActionTrigger;
            $components[$index] = (clone $component)->defaultTrigger($trigger->size(Size::Small));
        }

        return (clone $schema)->components($components);
    }

    public function getType(): string
    {
        return 'slot';
    }

    public function getProps(Context $context): array
    {
        return ['slot' => $this->name];
    }

    public function evaluate(mixed $value, Context $context, array $parameters = []): mixed
    {
        return $this->owner->evaluate($value, $context, $parameters);
    }
}
