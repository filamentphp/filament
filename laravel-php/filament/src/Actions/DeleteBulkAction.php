<?php

namespace Filament\Actions;

use Illuminate\Database\Eloquent\Builder;

class DeleteBulkAction extends DeleteOrRestoreBulkAction
{
    public static function getDefaultName(): string
    {
        return 'delete';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key)
            ->color('danger');
    }

    protected static function isHiddenForTrashedFilter(?string $state): bool
    {
        return $state === '0';
    }

    protected function writeQuery(Builder $query): int
    {
        $count = $query->delete();

        return is_int($count) ? $count : 0;
    }
}
