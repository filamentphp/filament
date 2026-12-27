<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;

class BulkAction extends Action
{
    private readonly string $recordActionName;

    protected bool | Closure $shouldDeselectRecordsAfterCompletion = true;

    public function __construct(string $key)
    {
        parent::__construct($key);
        $this->recordActionName = $key;

        $this->action(static function (Context $context, BulkAction $action, array $data): array {
            [$resource, $selection] = $context->getTable()->resolveSelection($context);
            $results = $resource->getAction($action->getRecordActionName())->runBulk($selection, $data);

            // A setting cannot undo committed records or make their outcomes unknown.
            $clear = rescue(static fn (): bool => $context->evaluateBoolean($action->shouldDeselectRecordsAfterCompletion, $action), true);

            return ['bulkResults' => $results, 'deselectRecordsAfterCompletion' => $clear];
        });
    }

    /** @internal */
    public function getRecordActionName(): string
    {
        return $this->recordActionName;
    }

    public function deselectRecordsAfterCompletion(bool | Closure $condition = true): static
    {
        $this->shouldDeselectRecordsAfterCompletion = $condition;

        return $this;
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'bulk' => true];
    }
}
