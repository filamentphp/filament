<?php

namespace Filament\Tests\Fixtures\Resources\Posts\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tests\Fixtures\Resources\Posts\PostResource;

class ListPostsWithTabs extends ListRecords
{
    protected static string $resource = PostResource::class;

    public bool $shouldExcludeTabQueryWhenResolvingRecord = true;

    /**
     * @return array<CreateAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $published = Tab::make('Published')
            ->modifyQueryUsing(fn ($query) => $query->where('is_published', true));

        $draft = Tab::make('Draft')
            ->modifyQueryUsing(fn ($query) => $query->where('is_published', false));

        if ($this->shouldExcludeTabQueryWhenResolvingRecord) {
            $published->excludeQueryWhenResolvingRecord();
            $draft->excludeQueryWhenResolvingRecord();
        }

        return [
            'published' => $published,
            'draft' => $draft,
        ];
    }
}
