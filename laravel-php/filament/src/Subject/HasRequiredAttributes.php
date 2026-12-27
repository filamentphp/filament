<?php

namespace Filament\Subject;

use Closure;
use Filament\Context;
use Filament\Schemas\Components\Component;
use LogicException;

trait HasRequiredAttributes
{
    /** @var list<string> | Closure | null */
    protected array | Closure | null $requiredAttributes = null;

    /** @param list<string> | Closure | null $attributes */
    public function requires(array | Closure | null $attributes): static
    {
        $this->requiredAttributes = $attributes;

        return $this;
    }

    /** @return list<string> | null */
    public function getRequiredAttributes(Context $context): ?array
    {
        $attributes = $context->evaluate(
            $this->requiredAttributes,
            $this instanceof Component ? $this : null,
            $this instanceof Component ? [] : ['column' => $this],
        );

        if ($attributes === null) {
            return null;
        }

        if (! is_array($attributes) || ! array_is_list($attributes)) {
            throw new LogicException('Required attributes must be a list of names.');
        }

        $names = [];

        foreach ($attributes as $name) {
            if (! is_string($name) || blank($name)) {
                throw new LogicException('Each required attribute needs a non-empty name.');
            }

            $names[] = $name;
        }

        return $names;
    }
}
