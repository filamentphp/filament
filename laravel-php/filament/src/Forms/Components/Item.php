<?php

namespace Filament\Forms\Components;

use Filament\Context;
use Filament\Schema;
use Filament\Schema\Components\Component;

/** @internal */
class Item extends Component
{
    public function __construct(string $key, protected Field $field, protected int $index)
    {
        $this->key = $key;
        $this->statePath = $key;
    }

    public function getType(): string
    {
        return 'repeater-item';
    }

    public function getIndex(): int
    {
        return $this->index;
    }

    public function getItemIdentity(): ?string
    {
        return $this->field->getItemIdentity();
    }

    public function getSlots(): array
    {
        return $this->field->getItemSlots((string) $this->getKey(), $this->index);
    }

    public function getSchema(?Context $context = null): Schema
    {
        if ($context !== null) {
            $key = (string) $this->getKey();
            $context = $context->inside($key)->withItem($key, $this->index);
        }

        return $this->field->getItemSchema($context) ?? Schema::make();
    }

    /** `$context` is inside the item, as the tree renders it. */
    public function getProps(Context $context): array
    {
        $props = [...$this->field->getItemProps($context), 'item' => $this->getKey()];

        // Record-backed items aren't copied until the application defines how.
        if ($this->field->getItemIdentity() !== null) {
            $props['duplicable'] = $context->prop('duplicable', false);
        }

        return $props;
    }
}
