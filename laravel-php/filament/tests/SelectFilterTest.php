<?php

namespace Filament\Tests\SelectFilter;

use Filament\Page;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

enum Status: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Draft = 'draft';
}

class Client extends Model {}

class Tag extends Model {}

class Project extends Model
{
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }
}

beforeEach(function (): void {
    DB::statement('create table clients (id integer primary key, name text, hidden boolean)');
    DB::statement('create table tags (id integer primary key, name text)');
    DB::statement('create table projects (id integer primary key, name text, status text, client_id integer)');
    DB::statement('create table project_tag (project_id integer, tag_id integer)');
    DB::table('clients')->insert([
        ['id' => 1, 'name' => 'Acme', 'hidden' => false],
        ['id' => 2, 'name' => 'Globex', 'hidden' => false],
        ['id' => 3, 'name' => 'Initech', 'hidden' => true],
    ]);
    DB::table('tags')->insert([['id' => 1, 'name' => 'Urgent'], ['id' => 2, 'name' => 'Internal']]);
    DB::table('projects')->insert([
        ['id' => 11, 'name' => 'Oak', 'status' => 'open', 'client_id' => 1],
        ['id' => 12, 'name' => 'Ash', 'status' => 'closed', 'client_id' => 2],
        ['id' => 13, 'name' => 'Elm', 'status' => 'draft', 'client_id' => 3],
        ['id' => 14, 'name' => 'Fir', 'status' => 'open', 'client_id' => null],
    ]);
    DB::table('project_tag')->insert([['project_id' => 11, 'tag_id' => 1], ['project_id' => 12, 'tag_id' => 2], ['project_id' => 14, 'tag_id' => 1]]);
});

/** @param list<SelectFilter> $filters */
function registerProjects(array $filters): void
{
    $table = Table::make()->key('projects')->query(Project::query())->columns([TextColumn::make('name'), TextColumn::make('status')])
        ->filters($filters);
    Panel::make('admin')->pages([Page::make('projects')->content([$table])])->register();
}

function readProjects(mixed $test, array $filters): mixed
{
    return $test->postJson('/admin/projects', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => $filters]]);
}

function client(): SelectFilter
{
    return SelectFilter::make('client')
        ->relationship('client', 'name', hasEmptyOption: true)
        ->authorizeOptionUsing(static fn (Client $record): bool => ! $record->hidden);
}

it('matches records with any chosen option of a `multiple()` filter', function (): void {
    registerProjects([SelectFilter::make('status')->multiple()->options(['open' => 'Open', 'closed' => 'Closed', 'draft' => 'Draft'])]);

    readProjects($this, ['status' => ['open', 'closed']])->assertOk()
        ->assertJsonPath('result.records.*.key', ['11', '12', '14'])
        ->assertJsonPath('result.appliedFilters.status', ['open', 'closed'])
        ->assertJsonPath('result.filters.0.props.multiple', true)
        ->assertJsonPath('result.filters.0.props.placeholder', 'All');
    readProjects($this, ['status' => ['open', 'archived']])->assertUnprocessable();
    readProjects($this, ['status' => 'open'])->assertUnprocessable();
});

it('accepts several cases of an enum in a `multiple()` filter', function (): void {
    registerProjects([SelectFilter::make('status')->multiple()->options(Status::class)]);

    readProjects($this, ['status' => ['closed', 'draft']])->assertOk()
        ->assertJsonPath('result.records.*.key', ['12', '13']);
    readProjects($this, ['status' => ['Closed']])->assertUnprocessable();
});

it('filters by authorized related records and records without one', function (): void {
    registerProjects([
        client()->multiple(),
        SelectFilter::make('tags')->relationship('tags', 'name')->authorizeOptionUsing(static fn (): bool => true),
    ]);

    readProjects($this, ['client' => ['2', '__empty']])->assertOk()
        ->assertJsonPath('result.records.*.key', ['12', '14'])
        ->assertJsonPath('result.filters.0.props.optionLabels', ['2' => 'Globex', '__empty' => 'None']);
    readProjects($this, ['client' => ['1']])->assertOk()->assertJsonPath('result.records.*.key', ['11']);
    readProjects($this, ['client' => ['3']])->assertUnprocessable();
    readProjects($this, ['tags' => '1'])->assertOk()->assertJsonPath('result.records.*.key', ['11', '14']);
    readProjects($this, ['tags' => '__empty'])->assertUnprocessable();
});

it('searches and pages relationship options through the table', function (): void {
    registerProjects([client()->searchable()->optionsLimit(2)->emptyRelationshipOptionLabel('No client')]);
    $search = fn (?string $search, int $page = 1) => $this->postJson('/admin/projects', [
        'component' => 'projects', 'method' => 'searchTableFilterOptions',
        'arguments' => ['filter' => 'client', 'method' => 'optionsPage', 'arguments' => ['search' => $search, 'page' => $page]],
    ]);

    $search(null)->assertOk()->assertJsonPath('result.options', []);
    $search('i')->assertOk()->assertJsonPath('result.options.*.label', ['No client'])->assertJsonPath('result.hasMore', false);
    $search('o')->assertOk()->assertJsonPath('result.options.*.label', ['No client', 'Globex'])->assertJsonPath('result.hasMore', false);
    $search('ME')->assertOk()->assertJsonPath('result.options.*.label', ['Acme'])->assertJsonPath('result.hasMore', false);
    $this->postJson('/admin/projects', ['component' => 'projects', 'method' => 'searchTableFilterOptions', 'arguments' => ['filter' => 'status', 'method' => 'optionsPage']])->assertNotFound();
});

it('pages one option at a time with the empty option on its own first page', function (): void {
    registerProjects([client()->searchable()->preload()->optionsLimit(1)]);
    $page = fn (int $page) => $this->postJson('/admin/projects', [
        'component' => 'projects', 'method' => 'searchTableFilterOptions',
        'arguments' => ['filter' => 'client', 'method' => 'optionsPage', 'arguments' => ['search' => null, 'page' => $page]],
    ]);

    $page(1)->assertOk()->assertJsonPath('result.options.*.label', ['None'])->assertJsonPath('result.hasMore', true);
    $page(2)->assertOk()->assertJsonPath('result.options.*.label', ['Acme'])->assertJsonPath('result.hasMore', true);
    $page(3)->assertOk()->assertJsonPath('result.options.*.label', ['Globex'])->assertJsonPath('result.hasMore', false);
});

it('validates a resource list\'s select filters in the API and describes them in OpenAPI', function (): void {
    $projects = Resource::make(Project::class)->slug('projects')
        ->attributes([Attribute::make('name'), Attribute::make('status')])
        ->list(RecordList::make()->filters([
            SelectFilter::make('status')->multiple()->options(['open' => 'Open', 'closed' => 'Closed']),
            client()->multiple(),
        ]))->api(Api::make());
    Panel::make('staff')->openApi()->resources([$projects])->pages([])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->get('/api/staff/projects?filter[status][]=open&filter[status][]=closed')->assertOk()->assertJsonPath('meta.total', 3);
    $this->get('/api/staff/projects?filter[status]=open')->assertBadRequest();
    $this->get('/api/staff/projects?filter[client][]=1&filter[client][]=__empty')->assertOk()->assertJsonPath('data.*.id', ['11', '14']);
    $this->get('/api/staff/projects?filter[client][]=3')->assertBadRequest();

    $parameters = collect($this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/projects.get.parameters'))->keyBy('name');
    expect($parameters['filter[status][]']['schema'])->toBe(['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['open', 'closed']]])
        ->and($parameters['filter[client][]']['schema'])->toBe(['type' => 'array', 'items' => ['type' => 'string']]);
});
