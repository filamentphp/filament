<?php

namespace Filament\Actions;

use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Actions\View\ActionsIconAlias;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class DetachAction extends Action
{
    use CanCustomizeProcess;

    public static function getDefaultName(): ?string
    {
        return 'detach';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('filament-actions::detach.single.label'));

        $this->modalHeading(static fn (DetachAction $action): string => __('filament-actions::detach.single.modal.heading', ['label' => $action->getRecordTitle()]));

        $this->modalSubmitActionLabel(__('filament-actions::detach.single.modal.actions.detach.label'));

        $this->successNotificationTitle(__('filament-actions::detach.single.notifications.detached.title'));

        $this->defaultColor('danger');

        $this->icon(FilamentIcon::resolve(ActionsIconAlias::DETACH_ACTION) ?? Heroicon::XMark);

        $this->requiresConfirmation();

        $this->modalIcon(FilamentIcon::resolve(ActionsIconAlias::DETACH_ACTION_MODAL) ?? Heroicon::OutlinedXMark);

        $this->action(static function (DetachAction $action): void {
            $result = $action->process(static function (Model $record, Table $table): bool {
                /** @var BelongsToMany $relationship */
                $relationship = $table->getRelationship();

                if ($table->allowsDuplicates()) {
                    return (bool) $record->getRelationValue($relationship->getPivotAccessor())->delete();
                }

                $pivot = $record->getRelationValue($relationship->getPivotAccessor());

                if (in_array($pivot->getKeyName(), $relationship->getPivotColumns(), true)) {
                    $result = (bool) $pivot->delete();

                    if ($result) {
                        $relationship->touchIfTouching();
                    }

                    return $result;
                }

                return (bool) $relationship->detach($record);
            });

            if ($result === false) {
                $action->failure();

                return;
            }

            $action->success();
        });
    }
}
