<?php

namespace Filament\Tests;

use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ProjectCategory extends Model {}

class SharedSchemaProject extends Model
{
    protected $table = 'projects';

    public $timestamps = false;
}

function sharedSchemaFields(string $operation): Schema
{
    return Schema::make()->components([
        TextInput::make('name'),
        TextInput::make('budget')
            ->disabled($operation !== 'create'),
        TextInput::make('status')
            ->hidden($operation === 'view'),
    ]);
}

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

it('varies one schema function between the create, edit and view pages and dialogs', function (bool $dialogs): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/shared-schema.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, name text, status text, budget integer)');
    DB::table('projects')->insert($case['project']);
    $this->actingAs(new GenericUser(['id' => 1]));
    $projects = Resource::make(SharedSchemaProject::class)->slug('projects')
        ->form(sharedSchemaFields('edit'))
        ->infolist(sharedSchemaFields('view'))
        ->actions([CreateAction::make()->schema(sharedSchemaFields('create')), EditAction::make(), ViewAction::make()]);
    $table = Table::make()->columns([TextColumn::make('name')]);
    $pages = ['index' => ListRecords::route('/')];

    if ($dialogs) {
        $pages['index']->headerActions([$projects->getAction('create')]);
        $table->recordActions([$projects->getAction('edit'), $projects->getAction('view')]);
    } else {
        $pages += ['create' => CreateRecord::route('/new'), 'edit' => EditRecord::route('/{record}/edit'), 'view' => ViewRecord::route('/{record}')];
    }

    Panel::make('admin')->resources([$projects->table($table)->pages($pages)])->register();

    foreach ($case['operations'] as $operation) {
        if (! $dialogs) {
            $form = $this->get($operation['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
        } elseif ($operation['operation'] === 'create') {
            $form = $this->postJson('/admin/projects', ['component' => 'headerActions.create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
                ->assertOk()->json('result.schema.0');
        } else {
            $form = $this->postJson('/admin/projects', [
                'component' => 'projects.recordActions-31.' . $operation['operation'], 'method' => 'prepareSurface',
                'arguments' => ['surface' => 'modal'], 'table' => ['component' => 'projects', 'key' => '1'],
            ])->assertOk()->json('result.schema.0');
        }

        $states = [];

        foreach ($case['fields'] as $index => $name) {
            $field = $form['schema'][$index];
            expect($field['key'])->toEndWith('.' . $name);
            $states[$name] = match (true) {
                $field['hidden'] ?? false => 'hidden',
                $field['props']['disabled'] ?? false => 'disabled',
                default => 'editable',
            };
        }

        expect($states)->toBe($operation['fields']);
    }
})->with(['pages' => false, 'dialogs' => true]);
