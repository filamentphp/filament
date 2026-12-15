<?php

namespace Filament\Schemas;

use Filament\Actions\ActionGroup;
use Filament\Actions\ActionTrigger;
use Filament\Context;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\IconButton;
use Filament\Schemas\Components\Link;
use Filament\Size;
use LogicException;

/** @internal */
class Slot extends Component
{
    protected bool $hasSmallActionTriggers = false;

    public function __construct(protected string $name, protected Component $owner)
    {
        if (! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $name)) {
            throw new LogicException('A slot name must start with a letter and contain only letters, digits, underscores or hyphens.');
        }

        $this->key($name)->statePath($name);
    }

    public function smallActionTriggers(): static
    {
        $this->hasSmallActionTriggers = true;

        return $this;
    }

    /** @param array<string, mixed> $parameters */
    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        $schema = parent::getSchema($context, $parameters);

        if (! $this->hasSmallActionTriggers) {
            return $schema;
        }

        $components = $schema->getComponents();

        foreach ($components as $index => $component) {
            if (! $component instanceof ActionTrigger) {
                continue;
            }

            // The same action can also appear outside this slot.
            $trigger = ($component instanceof ActionGroup || in_array($this->name, ['prefixActions', 'suffixActions'], true))
                ? IconButton::make()
                : Link::make();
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
