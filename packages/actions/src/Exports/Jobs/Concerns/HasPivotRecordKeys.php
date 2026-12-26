<?php

declare(strict_types=1);

namespace Filament\Actions\Exports\Jobs\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait HasPivotRecordKeys
{
    /**
     * Tables with `allowDuplicates()` select the pivot key of each row, since duplicates share the key of their related record.
     */
    protected function getQualifiedPivotKeyName(Builder $query): ?string
    {
        foreach ($query->getQuery()->columns ?? [] as $column) {
            if (is_string($column) && str_ends_with($column, ' as filament_pivot_key')) {
                return (string) str($column)->beforeLast(' as ');
            }
        }

        return null;
    }
}
