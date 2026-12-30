<?php

namespace Filament\Tests;

use Filament\Panel;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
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

it('links only accessible index pages and translates the list breadcrumb on each visit', function (): void {
    $resource = Resource::make(ProjectCategory::class)->breadcrumb('Collections')->pages([
        'index' => ListRecords::route('/browse')->content(['Categories'])
            ->authorizeAccess(static fn (): Response => request()->has('restricted') ? Response::deny() : Response::allow()),
        'history' => Page::route('/{record}/history')->title('Activity'),
        'summary' => Page::route('/summary')->breadcrumbs([]),
    ]);
    Panel::make('admin')->resources([$resource])->register();

    $this->get('/admin/project-categories/11/history?restricted=1', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs', [['label' => 'Collections'], ['label' => 'Activity']]);
    $this->get('/admin/project-categories/summary', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.breadcrumbs');

    app()->setLocale('ar');
    $translations = $this->get('/admin/project-categories/browse', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs', [['label' => 'Collections', 'url' => '/admin/project-categories/browse'], ['label' => 'القائمة']])
        ->json('props.localization.translations');
    expect($translations['filament::components/breadcrumbs.label'])->toBe('مسار التصفح');
});

it('omits the link to a create index for a guest', function (): void {
    $resource = Resource::make(ProjectCategory::class)->pages([
        'index' => CreateRecord::route('/')->content(['Create']),
        'summary' => Page::route('/summary'),
    ]);
    Panel::make('admin')->resources([$resource])->register();

    $this->get('/admin/project-categories/summary', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs.0', ['label' => 'Project Categories']);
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
