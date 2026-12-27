<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use LogicException;

class Inbox extends Component
{
    public static function make(): static
    {
        return app(static::class)->key('inbox');
    }

    /** @param list<Closure> $sources */
    public function sources(array $sources): static
    {
        return $this->schema(static function (Context $context, Inbox $component) use ($sources): array {
            $items = [];

            foreach ($sources as $source) {
                $itemsFromSource = $component->evaluate($source, $context);

                if (! is_iterable($itemsFromSource)) {
                    throw new LogicException('An inbox source must return an iterable of inbox items.');
                }

                foreach ($itemsFromSource as $item) {
                    if (! $item instanceof InboxItem) {
                        throw new LogicException('An inbox source must return inbox items.');
                    }

                    $key = $item->getKey();

                    if ($key === null || trim($key) === '' || str_contains($key, '.') || isset($items[$key])) {
                        throw new LogicException('Inbox items need distinct, non-empty keys without dots.');
                    }

                    $items[$key] = $item;
                }
            }

            return array_values($items);
        });
    }

    public function getType(): string
    {
        return 'inbox';
    }
}
