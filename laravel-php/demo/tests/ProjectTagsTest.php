<?php

use App\Models\Project;
use App\Models\ProjectBrief;
use App\Models\Task;
use App\Models\User;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\SpatieTagsInput;
use Filament\Infolists\Components\SpatieTagsEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Schemas\Components\Section;
use Filament\SpatieLaravelTagsPlugin\Types\AllTagTypes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Tags\Tag;

use function Filament\Testing\page;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    $this->seed();

    Task::query()->delete();
    ProjectBrief::query()->delete();
    Project::query()->delete();
    Tag::query()->delete();

    $this->actingAs(User::where('email', 'admin@example.com')->sole());
});

function taggedProject(): Project
{
    $admin = User::where('email', 'admin@example.com')->sole();
    $project = Project::query()->forceCreate(['name' => 'Launch', 'owner' => (string) $admin->id, 'organization_id' => $admin->organizations()->where('slug', 'north')->sole()->id]);
    $project->brief()->forceCreate(['summary' => 'Open the pier']);

    return $project;
}

/** @return array<string, list<string>> */
function projectTagsByType(Project $project): array
{
    return $project->tags()->get()
        ->groupBy(static fn (Tag $tag): string => $tag->type ?? '')
        ->map(static fn ($tags): array => $tags->map(static fn (Tag $tag): string => $tag->name)->sort()->values()->all())
        ->sortKeys()
        ->all();
}

it('creates a project with tags and topics', function (): void {
    Tag::findOrCreate('Research', 'topic');

    page($this, '/workspace/north/projects/create')
        ->assertOk()
        ->fillForm(['name' => 'Launch', 'brief.summary' => 'Open the pier', 'tags' => ['Launch', 'Website'], 'topics' => ['Research', 'Design']])
        ->submitForm()
        ->assertHasNoFormErrors();

    $project = Project::sole();

    expect(projectTagsByType($project))->toBe(['' => ['Launch', 'Website'], 'topic' => ['Design', 'Research']])
        ->and(Tag::where('type', 'topic')->count())->toBe(2);
});

it('edits the tags of each type without touching tags of other types', function (): void {
    $project = taggedProject();
    $project->attachTags(['Marketing', 'Website']);
    $project->attachTags(['Research'], 'topic');
    $project->attachTags(['admin'], 'role');

    page($this, "/workspace/north/projects/{$project->id}/edit")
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
    Schema::drop('taggables');
    Schema::create('taggables', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
        $table->morphs('taggable');
    });

    $project = taggedProject();
    $role = Tag::findOrCreate('admin', 'role');
    $website = Tag::findOrCreate('Website');

    // The untyped tag's link shares its key with the role tag, and the role tag's link with no tag.
    DB::table('taggables')->insert([
        ['id' => $role->id, 'tag_id' => $website->id, 'taggable_type' => $project->getMorphClass(), 'taggable_id' => $project->id],
        ['id' => $role->id + $website->id + 100, 'tag_id' => $role->id, 'taggable_type' => $project->getMorphClass(), 'taggable_id' => $project->id],
    ]);

    page($this, "/workspace/north/projects/{$project->id}/edit")
        ->assertSchemaStateSet(['tags' => ['Website']])
        ->fillForm(['tags' => []])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect(projectTagsByType($project))->toBe(['role' => ['admin']]);
});

it('keeps a linked tag that has no name in the current locale', function (): void {
    $project = taggedProject();
    $arabic = Tag::findOrCreate('تسويق', locale: 'ar');
    $project->attachTags([$arabic, 'Website']);

    page($this, "/workspace/north/projects/{$project->id}/edit")
        ->assertSchemaStateSet(['tags' => ['Website']])
        ->fillForm(['tags' => ['Website', 'Launch']])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect($project->tags()->pluck('tags.id')->sort()->values()->all())->toBe([$arabic->id, Tag::findFromString('Website')->id, Tag::findFromString('Launch')->id]);
});

it('reads and writes tags of every type when the field allows all types', function (): void {
    $project = taggedProject();
    $project->attachTags(['Website', 'admin']);
    $project->attachTags(['Research'], 'topic');
    $project->attachTags(['admin'], 'role');
    Tag::findOrCreate('Design', 'topic');

    Panel::make('tags')->pages([Page::make('project')->content([
        Form::make('project')
            ->subject(static fn (): Project => $project)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([SpatieTagsInput::make('tags')->type(AllTagTypes::make())]),
    ])])->canAccessPanel(true)->register();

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

    page($this, '/workspace/north/projects/create')
        ->assertOk()
        ->assertFormFieldExists('tags', static fn (array $props): bool => $props['suggestions'] === ['Marketing', 'Website'])
        ->assertFormFieldExists('topics', static fn (array $props): bool => $props['suggestions'] === ['Research']);
});

it('shows only the tags of each type as badges in the table and on the view page', function (): void {
    $project = taggedProject();
    $project->attachTags(['Marketing', 'Website']);
    $project->attachTags(['Research'], 'topic');
    $project->attachTags(['admin'], 'role');

    $list = $this->get('/workspace/north/projects/list')->assertOk();
    $cells = data_get(json_decode(json_encode($list->viewData('page')), true), 'props.page.schema.0.props.records.0.cells');
    expect(array_column($cells[1]['props']['items'], 'state'))->toBe(['Marketing', 'Website'])
        ->and($cells[1]['props']['badge'])->toBeTrue()
        ->and(array_column($cells[2]['props']['items'], 'state'))->toBe(['Research'])
        ->and($list->getContent())->not->toContain('"admin"');

    $view = $this->get("/workspace/north/projects/{$project->id}")->assertOk();
    $entries = data_get(json_decode(json_encode($view->viewData('page')), true), 'props.page.schema.0.schema.0.schema.0.schema');
    expect(array_column($entries[2]['props']['items'], 'text'))->toBe(['Marketing', 'Website'])
        ->and($entries[2]['props']['badge'])->toBeTrue()
        ->and(array_column($entries[3]['props']['items'], 'text'))->toBe(['Research'])
        ->and($view->getContent())->not->toContain('"admin"');
});

it('shows the tags of an Eloquent subject', function (): void {
    $project = taggedProject();
    $project->attachTags(['Website']);
    $project->attachTags(['admin'], 'role');

    Panel::make('tags')->pages([Page::make('project')->content([
        Section::make('Project')->subject(static fn (): Project => $project->load('tags'))->schema([SpatieTagsEntry::make('tags'), SpatieTagsEntry::make('roles')->type('role'), SpatieTagsEntry::make('all')->type(AllTagTypes::make())]),
    ])])->canAccessPanel(true)->register();

    $schema = data_get(json_decode(json_encode($this->get('/tags/project')->assertOk()->viewData('page')), true), 'props.page.schema.0.schema');
    expect(array_column($schema[0]['props']['items'], 'text'))->toBe(['Website'])
        ->and(array_column($schema[1]['props']['items'], 'text'))->toBe(['admin'])
        ->and(array_column($schema[2]['props']['items'], 'text'))->toBe(['Website', 'admin']);
});
