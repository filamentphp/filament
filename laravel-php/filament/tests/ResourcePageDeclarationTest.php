<?php

namespace Filament\Tests;

use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class ProjectCategory extends Model {}

class ListProjectCategories extends ListRecords
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components(['Categories', $this->getResource()->getTable()]);
    }
}

it('resolves resource labels independently of the navigation label and page title', function (): void {
    $resource = Resource::make(ProjectCategory::class);
    $page = ListRecords::route('/')->registerOnResource($resource, 'index');

    expect($resource->getModelLabel())->toBe('project category')
        ->and($resource->getTitleCaseModelLabel())->toBe('Project Category')
        ->and($page->getTitle())->toBe('Project Categories')
        ->and($page->getNavigationLabel())->toBe('Project Categories');

    $resource->modelLabel('collection')->pluralModelLabel('all collections')->titleCaseModelLabel(false);

    expect($page->getTitle())->toBe('all collections')
        ->and($page->getNavigationLabel())->toBe('all collections');

    $resource->pluralModelLabel(null)->titleCaseModelLabel()->navigationLabel('Browse');

    expect($page->getTitle())->toBe('Collections')
        ->and($page->title('Overview')->getHeading())->toBe('Overview')
        ->and($page->getNavigationLabel())->toBe('Browse');
});

it('uses the declared route and navigation settings only on the resource index', function (): void {
    $resource = Resource::make(ProjectCategory::class)->navigationIcon('folder')->navigationGroup('Projects')->navigationSort(10);

    expect($resource->hasPage('index'))->toBeFalse();

    $resource->pages(['index' => ListRecords::route('/'), 'history' => Page::route('/{record}/history')]);
    $index = (clone $resource->getPages()['index'])->registerOnResource($resource, 'index');
    $history = (clone $resource->getPages()['history'])->registerOnResource($resource, 'history');

    expect($resource->hasPage('index'))->toBeTrue()
        ->and($index->getSlug())->toBe('project-categories')
        ->and($history->getRoutePath())->toBe('/{record}/history')
        ->and($history->getSlug())->toBe('project-categories/{record}/history')
        ->and($history->registerNavigation()->shouldRegisterNavigation())->toBeFalse()
        ->and($index->shouldRegisterNavigation())->toBeTrue()
        ->and($index->getActiveNavigationIcon())->toBe('folder')
        ->and($index->getNavigationGroup())->toBe('Projects')
        ->and($index->navigationSort(0)->getNavigationSort())->toBe(0)
        ->and($index->navigationSort(null)->getNavigationSort())->toBe(10);

    $resource->registerNavigation(false);

    expect($index->shouldRegisterNavigation())->toBeFalse();
});

it('allows fluent and class-based list content to replace the default resource table', function (): void {
    $resource = Resource::make(ProjectCategory::class);
    $page = ListRecords::route('/')->registerOnResource($resource, 'index');
    $custom = ListProjectCategories::route('/')->registerOnResource($resource, 'index');

    expect($page->getContent()->getComponents())->toHaveCount(1)
        ->and($page->getContent()->getComponents()[0])->toBeInstanceOf(Table::class)
        ->and($page->content([])->getContent()->getComponents())->toBeEmpty()
        ->and($custom->getContent()->getComponents())->toHaveCount(2)
        ->and($custom->getContent()->getComponents()[0])->toBeInstanceOf(Text::class)
        ->and($custom->getContent()->getComponents()[1]->getKey())->toBe('project-categories');
});
