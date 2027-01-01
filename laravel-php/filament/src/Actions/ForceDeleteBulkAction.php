<?php

namespace Filament\Actions;

use Illuminate\Database\Eloquent\Builder;

class ForceDeleteBulkAction extends DeleteOrRestoreBulkAction
{
    protected const string TRANSLATION_KEY = 'filament-actions::force-delete.multiple';

    protected const string RECORD_ACTION = ForceDeleteAction::class;

    public static function getDefaultName(): string
    {
        return 'forceDelete';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key)
            ->color('danger');
    }

    protected static function isHiddenForTrashedFilter(?string $state): bool
    {
        return $state === null;
    }

    protected function writeQuery(Builder $query): int
    {
        $count = $query->forceDelete();

        return is_int($count) ? $count : 0;
    }
}
