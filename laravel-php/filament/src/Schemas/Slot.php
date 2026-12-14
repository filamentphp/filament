<?php

namespace Filament\Schemas;

use Filament\Context;
use Filament\Schemas\Components\Component;
use LogicException;

/** @internal */
class Slot extends Component
{
    public function __construct(protected string $name, protected Component $owner)
    {
        if (! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $name)) {
            throw new LogicException('A slot name must start with a letter and contain only letters, digits, underscores or hyphens.');
        }

        $this->key($name)->statePath($name);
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
