<?php

declare(strict_types=1);

namespace Filament\Actions;

use Filament\Context;
use Filament\Schemas\Components\Component;

/** @internal A position in the footer for an action owned by a local form. */
class FooterAction extends Component
{
    public function __construct(
        protected string $form,
        ActionTrigger $action,
    ) {
        $this->key($action->getKey());

        // Only the local form has the state for the action's callbacks and expressions.
        if (! $action->hasDynamicGridPlacement(includeExpressions: true)) {
            $this->columnSpan = $action->columnSpan;
            $this->columnStart = $action->columnStart;
            $this->columnOrder = $action->columnOrder;
            $this->isGridContainer = $action->isGridContainer;
        }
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
