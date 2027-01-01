<?php

use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\SpatieTagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\SpatieTagsEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Attribute;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\SpatieLaravelTagsPlugin\Tests\Project;
use Filament\SpatieLaravelTagsPlugin\Types\AllTagTypes;
use Filament\Tables\Columns\SpatieTagsColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use Spatie\Tags\Tag;

use function Filament\Testing\page;

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));

    Panel::make('app')->resources([
        Resource::make(Project::class)
            ->attributes([Attribute::make('name'), Attribute::make('tags.name'), Attribute::make('tags.type')])
            ->relationships(['tags'])
            ->form(Schema::make()->components([
                TextInput::make('name')->required(),
                SpatieTagsInput::make('tags'),
                SpatieTagsInput::make('topics')->type('topic'),
            ]))
            ->infolist(Schema::make()->components([
                TextEntry::make('name'),
                SpatieTagsEntry::make('tags'),
                SpatieTagsEntry::make('topics')->type('topic'),
            ]))
            ->table(Table::make()->columns([
                TextColumn::make('name'),
                SpatieTagsColumn::make('tags'),
                SpatieTagsColumn::make('topics')->type('topic'),
            ]))
            ->actions([CreateAction::make(), EditAction::make()])
            ->pages([
                'index' => ListRecords::route('/'),
                'create' => CreateRecord::route('/create'),
                'view' => ViewRecord::route('/{record}'),
                'edit' => EditRecord::route('/{record}/edit'),
            ]),
    ])->register();
});

/** @return array<string, list<string>> */
function projectTagsByType(Project $project): array
{
    return $project->tags()->get()
        ->groupBy(static fn (Tag $tag): string => $tag->type ?? '')
        ->map(static fn ($tags): array => $tags->map(static fn (Tag $tag): string => $tag->name)->sort()->values()->all())
        ->sortKeys()
        ->all();
}

it('creates a project with untyped tags and `topic` tags', function (): void {
    Tag::findOrCreate('Research', 'topic');

    page($this, '/app/projects/create')
        ->assertOk()
        ->fillForm(['name' => 'Launch', 'tags' => ['Launch', 'Website'], 'topics' => ['Research', 'Design']])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect(projectTagsByType(Project::sole()))->toBe(['' => ['Launch', 'Website'], 'topic' => ['Design', 'Research']])
        ->and(Tag::where('type', 'topic')->count())->toBe(2);
});

it('edits the tags of each type without touching tags of other types', function (): void {
    $project = Project::query()->forceCreate(['name' => 'Launch']);
    $project->attachTags(['Marketing', 'Website']);
    $project->attachTags(['Research'], 'topic');
    $project->attachTags(['admin'], 'role');

    page($this, "/app/projects/{$project->id}/edit")
        ->assertOk()
        ->assertSchemaStateSet(['tags' => ['Marketing', 'Website'], 'topics' => ['Research']])
        ->fillForm(['tags' => ['Website', 'admin'], 'topics' => []])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect(projectTagsByType($project))->toBe(['' => ['Website', 'admin'], 'role' => ['admin']])
        ->and(Tag::where('type', 'role')->sole()->name)->toBe('admin')
        ->and(Tag::whereNull('type')->where('name->en', 'admin')->count())->toBe(1);
});

it('removes the right tag when the pivot table has its own key', function (): void {
    DatabaseSchema::drop('taggables');
    DatabaseSchema::create('taggables', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
        $table->morphs('taggable');
    });

    $project = Project::query()->forceCreate(['name' => 'Launch']);
    $role = Tag::findOrCreate('admin', 'role');
    $website = Tag::findOrCreate('Website');

    // The untyped tag's link shares its key with the role tag, and the role tag's link with no tag.
    DB::table('taggables')->insert([
        ['id' => $role->id, 'tag_id' => $website->id, 'taggable_type' => $project->getMorphClass(), 'taggable_id' => $project->id],
        ['id' => $role->id + $website->id + 100, 'tag_id' => $role->id, 'taggable_type' => $project->getMorphClass(), 'taggable_id' => $project->id],
    ]);

    page($this, "/app/projects/{$project->id}/edit")
        ->assertSchemaStateSet(['tags' => ['Website']])
        ->fillForm(['tags' => []])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect(projectTagsByType($project))->toBe(['role' => ['admin']]);
});

it('keeps a linked tag that has no name in the current locale', function (): void {
    $project = Project::query()->forceCreate(['name' => 'Launch']);
    $arabic = Tag::findOrCreate('تسويق', locale: 'ar');
    $project->attachTags([$arabic, 'Website']);

    page($this, "/app/projects/{$project->id}/edit")
        ->assertSchemaStateSet(['tags' => ['Website']])
        ->fillForm(['tags' => ['Website', 'Launch']])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect($project->tags()->pluck('tags.id')->sort()->values()->all())->toBe([$arabic->id, Tag::findFromString('Website')->id, Tag::findFromString('Launch')->id]);
});

it('reads and writes tags of every type when the field allows all types', function (): void {
    $project = Project::query()->forceCreate(['name' => 'Launch']);
    $project->attachTags(['Website', 'admin']);
    $project->attachTags(['Research'], 'topic');
    $project->attachTags(['admin'], 'role');
    Tag::findOrCreate('Design', 'topic');

    Panel::make('tags')->pages([Page::make('project')->content([
        Form::make('project')
            ->subject(static fn (): Project => $project)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([SpatieTagsInput::make('tags')->type(AllTagTypes::make())]),
    ])])->register();

    page($this, '/tags/project')
        ->assertSchemaStateSet(['project.tags' => ['Website', 'admin', 'Research']])
        ->fillForm(['project.tags' => ['Research', 'admin', 'Design', 'Launch']])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect(projectTagsByType($project))->toBe(['' => ['Launch', 'admin'], 'role' => ['admin'], 'topic' => ['Design', 'Research']]);
});

it("suggests only tags of the field's type", function (): void {
    Tag::findOrCreate(['Marketing', 'Website']);
    Tag::findOrCreate('Research', 'topic');
    Tag::findOrCreate('admin', 'role');

    page($this, '/app/projects/create')
        ->assertOk()
        ->assertFormFieldExists('tags', static fn (array $props): bool => $props['suggestions'] === ['Marketing', 'Website'])
        ->assertFormFieldExists('topics', static fn (array $props): bool => $props['suggestions'] === ['Research']);
});

it('shows only the tags of each type as badges in the table and on the view page', function (): void {
    $project = Project::query()->forceCreate(['name' => 'Launch']);
    $project->attachTags(['Marketing', 'Website']);
    $project->attachTags(['Research'], 'topic');
    $project->attachTags(['admin'], 'role');

    $list = page($this, '/app/projects')
        ->assertOk()
        ->assertTableColumnStateSet('tags', ['Marketing', 'Website'], record: $project)
        ->assertTableColumnStateSet('topics', ['Research'], record: $project);
    $cells = $list->response->json('props.page.schema.0.props.records.0.cells');
    expect($cells[1]['props']['badge'])->toBeTrue()
        ->and($cells[2]['props']['badge'])->toBeTrue()
        ->and($list->response->getContent())->not->toContain('"admin"');

    $view = page($this, "/app/projects/{$project->id}")->assertOk()->response;
    $entries = $view->json('props.page.schema');
    expect(array_column($entries[1]['props']['items'], 'text'))->toBe(['Marketing', 'Website'])
        ->and($entries[1]['props']['badge'])->toBeTrue()
        ->and(array_column($entries[2]['props']['items'], 'text'))->toBe(['Research'])
        ->and($entries[2]['props']['badge'])->toBeTrue()
        ->and($view->getContent())->not->toContain('"admin"');
});

it('shows the tags of an Eloquent subject', function (): void {
    $project = Project::query()->forceCreate(['name' => 'Launch']);
    $project->attachTags(['Website']);
    $project->attachTags(['admin'], 'role');

    Panel::make('tags')->pages([Page::make('project')->content([
        Section::make('Project')->subject(static fn (): Project => $project->load('tags'))->schema([
            SpatieTagsEntry::make('tags'),
            SpatieTagsEntry::make('roles')->type('role'),
            SpatieTagsEntry::make('all')->type(AllTagTypes::make()),
        ]),
    ])])->register();

    $entries = page($this, '/tags/project')->assertOk()->response->json('props.page.schema.0.schema');
    expect(array_column($entries[0]['props']['items'], 'text'))->toBe(['Website'])
        ->and(array_column($entries[1]['props']['items'], 'text'))->toBe(['admin'])
        ->and(array_column($entries[2]['props']['items'], 'text'))->toBe(['Website', 'admin']);
});
