<?php

namespace Filament\Tests\Fixtures\Resources\Users\RelationManagers;

use Filament\Actions\AssociateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PostsWithJoinedAssociateQueryRelationManager extends RelationManager
{
    protected static string $relationship = 'posts';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->inverseRelationship('author')
            ->columns([
                TextColumn::make('title'),
            ])
            ->headerActions([
                AssociateAction::make()
                    ->recordSelectOptionsQuery(fn (Builder $query): Builder => $query
                        ->join('posts as other_posts', 'other_posts.author_id', '=', 'posts.author_id')
                        ->whereColumn('other_posts.id', '!=', 'posts.id')),
            ]);
    }
}
