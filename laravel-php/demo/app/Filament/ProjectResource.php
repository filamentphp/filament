<?php

namespace App\Filament;

use App\Actions\RenameProject;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Components\EmptyState;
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

    public function getActions(): array
    {
        return [
            Action::make('rename')
                ->schema([TextInput::make('name')->required()->maxLength(100)])
                ->action(RenameProject::class),
        ];
    }

    public function configureTable(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->sortable(),
            TextColumn::make('updated_at')->label('Last updated')->formatStateUsing(static fn (DateTimeInterface $state): string => $state->format('M j, Y')),
        ])->defaultSort('name')->emptyState(static fn (EmptyState $emptyState): EmptyState => $emptyState
            ->heading('No saved project yet')
            ->icon(Heroicon::OutlinedFolderOpen)
            ->description('Save a project to see it here.')
            ->footer(Action::make('createProject')->icon(Heroicon::Plus)->url('/admin/projects')));
    }

    public function getLists(): array
    {
        return ['saved' => RecordList::make()->modifyQueryUsing(static fn (Builder $query, Request $request) => $query->whereKey($request->session()->get('project-id')))];
    }
}
