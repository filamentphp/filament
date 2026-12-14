<?php

namespace Filament\Schemas;

use Filament\Context;
use Filament\Schemas\Components\ActionTrigger;
use Filament\Schemas\Components\Component;

/** @internal A position in the footer for an action owned by a local form. */
class FooterAction extends Component
{
    public function __construct(protected string $form, ActionTrigger $action)
    {
        $this->key($action->getKey());
        $this->columnSpan = $action->getColumnSpan();
    }

    public function getType(): string
    {
        return 'footer-action';
    }

    public function getProps(Context $context): array
    {
        return ['form' => $this->form, 'action' => "{$this->form}.modalFooter.{$this->key}"];
    }
}
