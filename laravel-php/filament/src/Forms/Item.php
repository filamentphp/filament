<?php

namespace Filament\Laravel\Forms;

use Filament\Laravel\Context;
use Filament\Laravel\Schema\Component;

/** @internal */
class Item extends Component
{
    public function __construct(string $key, protected Field $field)
    {
        $this->key = $key;
        $this->statePath = $key;
    }

    public function getType(): string
    {
        return 'repeater-item';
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
