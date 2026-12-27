<?php

namespace Filament\Tests\Fixtures\Livewire;

use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PaginatedPostsReorderableTable extends PostsReorderableTable
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->filters([
                Filter::make('published')->query(static fn (Builder $query): Builder => $query->where('is_published', true)),
            ])
            ->paginated([3])
            ->defaultPaginationPageOption(3)
            ->paginatedWhileReordering();
    }
}
