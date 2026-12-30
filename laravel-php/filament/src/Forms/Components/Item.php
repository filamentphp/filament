<?php

namespace Filament\Forms\Components;

use Filament\Context;
use Filament\Schema;
use Filament\Schemas\Components\Component;

/** @internal */
class Item extends Component
{
    public function __construct(
        string $key,
        public protected(set) Field $field,
        public int $index,
    ) {
        $this->key = $key;
        $this->statePath = $key;
    }

    public function getType(): string
    {
        return $this->field->getItemType();
    }

    public function getIndex(): int
    {
        return $this->index;
    }

    public function getItemIdentity(): ?string
    {
        return $this->field->getItemIdentity();
    }

    public function getItemDataPath(): string
    {
        return $this->field->getItemDataPath();
    }

    public function getSlots(): array
    {
        return $this->field->getItemSlots((string) $this->getKey(), $this->index);
    }

    public function getSchema(?Context $context = null, array $parameters = []): Schema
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
        return [...$this->field->getItemProps($context), 'item' => $context->prop('item', $this->getKey())];
    }
}
