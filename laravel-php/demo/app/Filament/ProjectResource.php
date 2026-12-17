<?php

namespace App\Filament;

use DateTimeInterface;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ProjectResource extends Resource
{
    protected function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('owner', session('project-owner'));
    }

    public function configureTable(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->sortable(),
            TextColumn::make('updated_at')->label('Last updated')->formatStateUsing(static fn (DateTimeInterface $state): string => $state->format('M j, Y')),
        ])->defaultSort('name')->emptyStateHeading('Save a project on the Projects page to see it here.');
    }

    public function getLists(): array
    {
        return ['saved' => RecordList::make()->modifyQueryUsing(static fn (Builder $query, Request $request) => $query->whereKey($request->session()->get('project-id')))];
    }
}
