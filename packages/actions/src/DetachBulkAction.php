<?php

namespace Filament\Actions;

use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Actions\View\ActionsIconAlias;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Throwable;

class DetachBulkAction extends BulkAction
{
    use CanCustomizeProcess;

    public static function getDefaultName(): ?string
    {
        return 'detach';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('filament-actions::detach.multiple.label'));

        $this->modalHeading(static fn (DetachBulkAction $action): string => __('filament-actions::detach.multiple.modal.heading', ['label' => $action->getTitleCasePluralModelLabel()]));

        $this->modalSubmitActionLabel(__('filament-actions::detach.multiple.modal.actions.detach.label'));

        $this->successNotificationTitle(__('filament-actions::detach.multiple.notifications.detached.title'));

        $this->defaultColor('danger');

        $this->icon(FilamentIcon::resolve(ActionsIconAlias::DETACH_ACTION) ?? Heroicon::XMark);

        $this->requiresConfirmation();

        $this->modalIcon(FilamentIcon::resolve(ActionsIconAlias::DETACH_ACTION_MODAL) ?? Heroicon::OutlinedXMark);

        $this->action(static function (DetachBulkAction $action): void {
            $action->process(static function (DetachBulkAction $action, EloquentCollection | Collection | LazyCollection $records, Table $table): void {
                /** @var BelongsToMany $relationship */
                $relationship = $table->getRelationship();

                if (! $action->shouldFetchSelectedRecords()) {
                    $detachedRecordsCount = 0;

                    try {
                        if ($table->allowsDuplicates()) {
                            $pivotKeyName = app($relationship->getPivotClass())->getKeyName();
                            $pivotKeys = $action->getSelectedRecordsQuery()->toBase()->pluck('filament_pivot_key');

                            foreach ($pivotKeys->chunk(1000) as $pivotKeysChunk) {
                                $detachedRecordsCount += (clone $relationship)->wherePivotIn($pivotKeyName, $pivotKeysChunk)->detach();
                            }
                        } elseif (in_array($pivotKeyName = app($relationship->getPivotClass())->getKeyName(), $relationship->getPivotColumns(), true)) {
                            $pivotKeys = $action->getSelectedRecordsQuery()->toBase()
                                ->addSelect($relationship->qualifyPivotColumn($pivotKeyName) . ' as filament_pivot_key')
                                ->pluck('filament_pivot_key');

                            foreach ($pivotKeys->chunk(1000) as $pivotKeysChunk) {
                                if ($relationship->getPivotClass() === Pivot::class) {
                                    $detachedRecordsCount += (clone $relationship)->wherePivotIn($pivotKeyName, $pivotKeysChunk)->detach();

                                    continue;
                                }

                                foreach ($relationship->newPivotQuery()->whereIn($pivotKeyName, $pivotKeysChunk)->get() as $pivotRecord) {
                                    $detachedRecordsCount += (int) $relationship->newExistingPivot((array) $pivotRecord)->delete();
                                }
                            }

                            if ($detachedRecordsCount && ($relationship->getPivotClass() !== Pivot::class)) {
                                $relationship->touchIfTouching();
                            }
                        } elseif ($relationship->getRelatedKeyName() === $relationship->getRelated()->getKeyName()) {
                            $detachedRecordsCount = $relationship->detach($records);
                        } else {
                            // The selected records are identified by their primary keys, but
                            // `detach()` expects the values of the relationship's related key.
                            $relatedKeys = $action->getSelectedRecordsQuery()->toBase()
                                ->addSelect($relationship->getQualifiedRelatedKeyName() . ' as filament_related_key')
                                ->pluck('filament_related_key');

                            foreach ($relatedKeys->chunk(1000) as $relatedKeysChunk) {
                                $detachedRecordsCount += $relationship->detach($relatedKeysChunk);
                            }
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                    }

                    $action->reportBulkProcessingSuccessfulRecordsCount($detachedRecordsCount);

                    return;
                }

                $relationshipPivotAccessor = $relationship->getPivotAccessor();

                $isFirstException = true;

                $records->each(
                    static function (Model $record) use ($action, &$isFirstException, $relationship, $relationshipPivotAccessor, $table): void {
                        try {
                            $pivot = $record->getRelationValue($relationshipPivotAccessor);

                            // Without its key, a pivot row can only be deleted through the relationship,
                            // which keeps the relationship's pivot constraints.
                            $isDetached = ((! $table->allowsDuplicates()) && ($relationship->getPivotClass() === Pivot::class) && (! in_array($pivot->getKeyName(), $relationship->getPivotColumns(), true)))
                                ? $action->withDatabaseSavepoint(static fn (): mixed => $relationship->detach($record))
                                : $action->withDatabaseSavepoint(static fn (): mixed => $pivot->delete());

                            $isDetached || $action->reportBulkProcessingFailure();
                        } catch (Throwable $exception) {
                            throw_if($action->hasLostDatabaseTransaction(), $exception);

                            $action->reportBulkProcessingFailure();

                            if ($isFirstException) {
                                // Only report the first exception so as to not flood error logs. Even
                                // if Filament did not catch exceptions like this, only the first
                                // would be reported as the rest of the process would be halted.
                                report($exception);

                                $isFirstException = false;
                            }
                        }
                    },
                );
            });
        });

        $this->deselectRecordsAfterCompletion();
    }
}
