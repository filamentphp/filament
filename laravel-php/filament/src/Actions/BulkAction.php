<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Schemas\Method;
use LogicException;

class BulkAction extends Action
{
    private readonly string $recordActionName;

    protected ?Method $selectionCallback = null;

    protected bool | Closure $shouldDeselectRecordsAfterCompletion = true;

    public function __construct(string $key)
    {
        parent::__construct($key);
        $this->recordActionName = $key;

        parent::action(static function (Context $context, BulkAction $action, array $data): array {
            [$resource, $selection] = $context->getTable()->resolveSelection($context);
            $name = $action->getRecordActionName();

            if ($action->selectionCallback !== null) {
                if ($resource !== null && in_array($name, $resource->getRegisteredActionNames(), true)) {
                    throw new LogicException("The bulk action cannot replace the registered action [{$name}].");
                }

                $results = $action->runBulkCallback($context, $action->selectionCallback, $resource, $selection, $data);
            } else {
                if ($resource === null) {
                    throw new LogicException("The bulk action [{$name}] needs an `action()` callback on a query table.");
                }

                $results = $resource->getAction($name)->runBulk($selection, $data);
            }

            // A setting cannot undo committed records or make their outcomes unknown.
            $clear = rescue(static fn (): bool => $context->evaluateBoolean($action->shouldDeselectRecordsAfterCompletion, $action), true);

            return ['bulkResults' => $results, 'deselectRecordsAfterCompletion' => $clear];
        });
    }

    public function action(string | Closure | Method | null $action): static
    {
        if (is_string($action) || ($action instanceof Method && ! $action->isWriting())) {
            throw new LogicException('Use a callback or a writing method for a bulk action.');
        }

        $this->selectionCallback = $action instanceof Closure ? Method::write($action) : $action;

        return $this;
    }

    /** @internal */
    public function getRecordActionName(): string
    {
        return $this->recordActionName;
    }

    /** @internal */
    public function hasBulkHandler(): bool
    {
        return $this->selectionCallback !== null;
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
