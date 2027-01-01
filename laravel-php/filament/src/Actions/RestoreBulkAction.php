<?php

namespace Filament\Actions;

use Filament\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class RestoreBulkAction extends DeleteOrRestoreBulkAction
{
    protected const string TRANSLATION_KEY = 'filament-actions::restore.multiple';

    protected const string NOTIFICATION = 'restored';

    protected const Heroicon ICON = Heroicon::ArrowUturnLeft;

    protected const Heroicon MODAL_ICON = Heroicon::OutlinedArrowUturnLeft;

    protected const string SUBMIT_ACTION = 'restore';

    protected const string RECORD_ACTION = RestoreAction::class;

    public static function getDefaultName(): string
    {
        return 'restore';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key)
            ->color('gray');
    }

    protected static function isHiddenForTrashedFilter(?string $state): bool
    {
        return $state === null;
    }

    protected function writeQuery(Builder $query): int
    {
        /** @phpstan-ignore method.notFound (The trashed filter requires `SoftDeletes`.) */
        $count = $query->restore();

        return is_int($count) ? $count : 0;
    }
}
