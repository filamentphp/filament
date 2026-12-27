<?php

namespace Filament\Tests\Fixtures\Livewire;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Filament\Tests\Fixtures\Models\Post;
use Livewire\Attributes\Url;

class StateDependentColumnsTable extends PostsColumnManagerTable
{
    /**
     * @var array<string, mixed> | null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    public bool $hasDeferredFilters = false;

    public bool $persistsFiltersInSession = false;

    public bool $isTitleHidden = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(Post::query())
            ->columns([
                TextColumn::make('title')
                    ->label(fn (): string => $this->isTitleHidden ? 'Hidden title' : 'Title')
                    ->toggleable()
                    ->hidden(fn (): bool => $this->isTitleHidden),
                TextColumn::make('rating')
                    ->toggleable()
                    ->hidden(fn (Table $table): bool => $table->getFilter('mine')->getState()['isActive'] ?? false),
            ])
            ->filters([
                Filter::make('mine')
                    ->default(),
            ])
            ->deferFilters($this->hasDeferredFilters)
            ->persistFiltersInSession($this->persistsFiltersInSession)
            ->paginated(false);
    }
}
