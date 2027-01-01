<?php

declare(strict_types=1);

namespace Filament\Tables;

use Closure;
use Filament\Resources\ListSelection;
use Filament\Resources\RecordList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** @internal The authorized table query before pagination. */
class TableQuery
{
    /**
     * @param  Builder<Model>  $query
     * @param  (Closure(Model): bool)|null  $selectable
     */
    public function __construct(
        public Builder $query,
        public ListSelection $selection,
        public Table $registeredTable,
        public RecordList $list,
        public ?string $listName,
        public ?string $tab,
        public ?Closure $selectable,
        public ?ColumnManager $manager,
    ) {}
}
