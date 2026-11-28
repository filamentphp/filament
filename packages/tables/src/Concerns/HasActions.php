<?php

namespace Filament\Tables\Concerns;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Model;

trait HasActions
{
    /**
     * @deprecated Use the `callMountedAction()` method instead.
     *
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function callMountedTableAction(array $arguments = []): mixed
    {
        return $this->callMountedAction($arguments);
    }

    /**
     * @deprecated Use `mountAction()` instead.
     *
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function mountTableAction(string $name, ?string $record = null, array $arguments = []): mixed
    {
        return $this->mountAction($name, $arguments, context: [
            'table' => true,
            'recordKey' => $record,
        ]);
    }

    /**
     * @deprecated Use the `replaceMountedAction()` method instead.
     *
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function replaceMountedTableAction(string $name, ?string $record = null, array $arguments = []): void
    {
        $this->replaceMountedAction($name, $arguments, context: [
            'table' => true,
            'recordKey' => $record,
        ]);
    }

    /**
     * @deprecated Use `mountedActionShouldOpenModal()` instead.
     */
    #[Unexposed]
    public function mountedTableActionShouldOpenModal(?Action $mountedAction = null): bool
    {
        return $this->mountedActionShouldOpenModal($mountedAction);
    }

    /**
     * @deprecated Use `mountedActionHasSchema()` instead.
     */
    #[Unexposed]
    public function mountedTableActionHasForm(?Action $mountedAction = null): bool
    {
        return $this->mountedActionHasSchema($mountedAction);
    }

    /**
     * @deprecated Use `getMountedAction()` instead.
     */
    #[Unexposed]
    public function getMountedTableAction(): ?Action
    {
        return $this->getMountedAction();
    }

    /**
     * @deprecated Use `getMountedActionSchema()` instead.
     */
    #[Unexposed]
    public function getMountedTableActionForm(?Action $mountedAction = null): ?Schema
    {
        return $this->getMountedActionSchema(0, $mountedAction);
    }

    /**
     * @deprecated Use `getMountedAction()?->getRecord()` instead.
     *
     * @return Model | array<string, mixed> | null
     */
    #[Unexposed]
    public function getMountedTableActionRecord(): Model | array | null
    {
        return $this->getMountedAction()?->getRecord();
    }

    /**
     * @deprecated Use `unmountAction()` instead.
     */
    #[Exposed]
    public function unmountTableAction(bool $shouldCancelParentActions = true): void
    {
        $this->unmountAction(cancelParentActions: $shouldCancelParentActions ? null : false);
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     *
     * @return array<Action | ActionGroup>
     */
    protected function getTableActions(): array
    {
        return [];
    }

    /**
     * @deprecated Override the `table()` method to configure the table.
     */
    protected function getTableActionsColumnLabel(): ?string
    {
        return null;
    }
}
