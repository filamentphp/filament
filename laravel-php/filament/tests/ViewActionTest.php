<?php

namespace Viewing;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use LogicException;

class Project extends Model
{
    public $timestamps = false;

    protected $hidden = ['internal'];

    protected $casts = ['archived' => 'boolean'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function child(): HasOne
    {
        return $this->hasOne(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function dependencies(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'dependencies', 'project_id', 'dependency_id');
    }
}

enum ProjectAttribute: string implements HasAttribute
{
    case Cost = 'cost';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)->authorizeView(static fn (?Project $record): Response => $record?->name === 'Atlas' ? Response::deny() : Response::allow());
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/view-action.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement("create table projects (id integer primary key, name text, notes text, cost text, internal text default 'internal value', archived integer default 0)");
    DB::table('projects')->insert($this->case['project']);
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->projects = Resource::make(Project::class)->recordTitleAttribute('name')->actions([ViewAction::make()])
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->form(Schema::make()->components([
            TextInput::make('name')->disabled(false)->submittedWhenDisabled(),
            TextInput::make('notes'),
            TextInput::fromAttribute(ProjectAttribute::Cost),
            TextInput::make('internal'),
        ]));
    $this->open = ['component' => 'view', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
});

it('checks the resource scope before showing a query table row', function (): void {
    $this->projects->modifyQueryUsing(static fn (Builder $query) => $query->where('name', 'Atlas'))
        ->infolist(Schema::make()->components([TextEntry::make('notes')]));
    $table = Table::make()->query(Project::query())->columns([TextColumn::make('name')])
        ->recordActions([$this->projects->getAction('view')])->recordAction('view');
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$table])])->register();
    $row = $this->postJson('/app/details', ['component' => 'table', 'method' => 'getRecords'])->assertOk()->json('result.records.0');
    $open = [...$this->open, 'component' => $row['recordAction'], 'table' => ['component' => 'table', 'key' => $row['key']]];
    $this->postJson('/app/details', $open)->assertOk()->assertJsonPath('result.schema.0.props.state', 'Ready for review');
    DB::table('projects')->update(['name' => 'Orion']);
    $this->postJson('/app/details', $open)->assertNotFound();
});

it('reloads the subject, fills only readable fields and refuses a forged submission', function (): void {
    $record = Project::findOrFail(1);
    $record->name = 'Stale';
    $view = $this->projects->getAction('view')->subject($record);
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    app()->setLocale('ar');
    $this->get('/app/details', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.label', 'عرض');
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.heading', 'عرض Atlas')
        ->assertJsonPath('result.schema.1.schema.0.props.label', 'إغلاق');
    app()->setLocale('en');
    $this->get('/app/details', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.label', $this->case['label'])
        ->assertSee($this->case['heading'])->assertDontSee('Ready for review');
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state', ['name' => 'Atlas', 'notes' => 'Ready for review', 'internal' => ''])
        ->assertJsonPath('result.schema.0.schema.0.props.disabled', true)
        ->assertJsonPath('result.schema.0.schema.1.props.disabled', true)
        ->assertJsonPath('result.schema.1.schema.0.props.label', $this->case['close'])
        ->assertJsonCount(1, 'result.schema.1.schema')->assertDontSee('private amount');

    foreach (['surface', 'applySurface'] as $method) {
        $this->postJson('/app/details', [
            'component' => 'view', 'method' => $method,
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
                'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Forged'], 'arguments' => (object) [],
            ]],
        ])->assertForbidden();
    }

    expect($record->fresh()->name)->toBe('Atlas');
    $this->projects->authorizeRecordUsing(static fn (): bool => false);
    $this->postJson('/app/details', $this->open)->assertStatus($this->case['denied']);
});

it('prefers entries and offers the registered edit action', function (): void {
    $allowed = true;
    $this->projects->infolist(Schema::make()->components([
        TextEntry::make('notes'),
        TextEntry::fromAttribute(ProjectAttribute::Cost),
        TextEntry::make('summary'),
        Action::make('history')->url(static fn (Project $subject): string => '/history/' . $subject->getKey()),
    ]))
        ->actions([
            ViewAction::make()->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'notes' => strtoupper($data['notes']), 'summary' => "Project: {$data['name']}"]),
            EditAction::make()
                ->authorize(static function () use (&$allowed): bool {
                    return $allowed;
                }),
        ]);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1));
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.type', 'text-entry')
        ->assertJsonPath('result.schema.0.props.state', 'READY FOR REVIEW')
        ->assertJsonPath('result.schema.2.props.state', 'Project: Atlas')
        ->assertJsonPath('result.schema.3.props.url', '/history/1')
        ->assertJsonMissing(['type' => 'form'])->assertJsonMissing(['disabled' => true])
        ->assertJsonPath('result.schema.4.schema.0.props.label', 'Edit')
        ->assertJsonPath('result.schema.4.schema.0.props.cancelParentActions', 'view')
        ->assertDontSee('private amount');

    DB::table('projects')->update(['name' => 'Orion']);
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.heading', 'View Orion')->assertJsonPath('result.schema.2.props.state', 'Project: Orion');
    $openEdit = ['component' => 'view', 'method' => 'surface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'footer.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'], 'state' => (object) [],
    ]]];
    $this->postJson('/app/details', $openEdit)->assertOk()->assertSee('Edit Orion')->assertSee('Ready for review');

    $allowed = false;
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.4.schema.0.hidden', true);
    $allowed = true;
    $this->projects->authorizeEditUsing(static fn (): bool => false);
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.4.schema.0.hidden', true);
    $this->postJson('/app/details', $openEdit)->assertNotFound();
});

it('detects a boolean cast for an icon entry in the modal', function (): void {
    $this->projects->infolist(Schema::make()->components([IconEntry::make('archived')]));
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1));
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.type', 'icon-entry')
        ->assertJsonPath('result.schema.0.props.boolean', true)
        ->assertJsonPath('result.schema.0.props.state', false);
});

it('keeps the record available to callbacks and filters related values after mutation', function (): void {
    DB::statement('alter table projects add column parent_id integer');
    DB::table('projects')->update(['parent_id' => 2]);
    DB::table('projects')->insert(['id' => 2, 'name' => 'Orion']);
    DB::table('projects')->insert(['id' => 3, 'parent_id' => 1, 'name' => 'Nova']);
    $this->projects->relationships(['parent', 'child']);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))
        ->schema([
            Select::make('parent_id')->relationship('parent', 'name')
                ->authorizeOptionUsing(static fn (Project $record): bool => $record->name === 'Orion')
                ->label(static fn (Project $subject): string => "Parent of {$subject->name}"),
            TextEntry::make('parent.name')->label(static fn (Project $subject): string => "Account for {$subject->name}"),
            TextEntry::make('parent.internal'),
            Section::make('Child')->relationship('child')->schema([
                TextInput::make('name')->helperText(static fn (Project $subject): string => "Project #{$subject->id}"),
            ]),
        ])
        ->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'parent.internal' => 'Restored']);
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.schema.0.props.label', 'Parent of Atlas')
        ->assertJsonPath('result.schema.0.props.state.parent_id', '2')
        ->assertJsonPath('result.schema.0.schema.1.props.label', 'Account for Atlas')
        ->assertJsonPath('result.schema.0.schema.1.props.state', 'Orion')
        ->assertJsonPath('result.schema.0.schema.3.schema.0.props.helperText', 'Project #3')
        ->assertSee('Nova')
        ->assertDontSee('Restored')->assertDontSee('internal value');

    DB::table('projects')->where('id', 2)->update(['name' => 'Restricted']);
    $this->projects->relationships(['parent']);
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.0.props.state.parent_id', null)
        ->assertDontSee('Nova')->assertDontSee('Project #3');

    $this->projects->relationships(['child'])->attributes([ResourceAttribute::make('child.name')->readable(false)]);
    $this->postJson('/app/details', $this->open)->assertOk()->assertDontSee('Nova')->assertDontSee('Project #3');
});

it('shows only readable repeater fields and authorized linked options', function (): void {
    DB::statement('alter table projects add column parent_id integer');
    DB::statement('create table dependencies (project_id integer, dependency_id integer)');
    DB::table('projects')->insert([
        ['id' => 27, 'parent_id' => 1, 'name' => 'Nova', 'notes' => 'Confidential'],
        ['id' => 42, 'parent_id' => 1, 'name' => 'Iris', 'notes' => 'Confidential'],
    ]);
    DB::table('dependencies')->insert([['project_id' => 1, 'dependency_id' => 27], ['project_id' => 1, 'dependency_id' => 42]]);
    $this->projects->relationships(['children', 'dependencies'])->form(Schema::make()->components([
        Repeater::make('children')->relationship()->schema([
            TextInput::make('name')->helperText(static fn (Project $subject): string => "Child: {$subject->name}"),
            TextInput::make('notes'),
            TextInput::make('internal'),
        ]),
        Select::make('dependencies')->multiple()->relationship('dependencies', 'name')
            ->authorizeOptionUsing(static fn (Project $record): bool => $record->name === 'Nova'),
    ]))->attributes([
        ResourceAttribute::make('children.name'),
        ResourceAttribute::make('children.notes')->readable(false),
        ResourceAttribute::make('children.internal'),
        ResourceAttribute::make('dependencies.id'),
    ]);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1));
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $response = $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state.dependencies', ['27'])
        ->assertSee('Child: Iris')->assertDontSee('Confidential')->assertDontSee('internal value');
    expect($response->json('result.schema.0.props.state'))->toMatchArray(['children.0.name' => 'Nova', 'children.1.name' => 'Iris'])
        ->not->toContain(42, '42');

    DB::table('projects')->update(['parent_id' => null]);
    $this->projects->relationships(['children']);
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state.dependencies', [])
        ->assertJsonPath('result.schema.0.props.state.children', []);
});

it('fills the preview from the surrounding draft instead of mutating the record data', function (): void {
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))
        ->mutateRecordDataUsing(static fn (): never => throw new LogicException('Unexpected mutation'))
        ->fillForm(['name' => Expression::state('title'), 'internal' => 'Restored']);
    Panel::make('app')->resources([$this->projects])->pages([
        Page::make('details')->content([Form::make('settings')->schema([TextInput::make('title'), $view])]),
    ])->register();
    $this->postJson('/app/details', [...$this->open, 'component' => 'settings.view', 'state' => ['title' => 'Draft']])
        ->assertOk()->assertJsonPath('result.schema.0.props.state.name', 'Draft')->assertDontSee('Restored');
});

it('uses a disabled form only when a dynamic section contains fields', function (): void {
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))->schema([
        Section::make('Details')->schema(static fn (Project $subject): array => [
            $subject->name === 'Atlas' ? TextEntry::make('notes') : TextInput::make('notes'),
        ]),
        Section::make('Hidden')->hidden()->schema(static fn (): never => throw new LogicException('Unexpected hidden schema')),
    ]);
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonMissing(['type' => 'form'])->assertSee('Ready for review');
    DB::table('projects')->update(['name' => 'Orion']);
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.0.props.state.notes', 'Ready for review')
        ->assertJsonPath('result.schema.0.schema.0.schema.0.props.disabled', true);
});

it('keeps title and transformed data within declared resource access', function (): void {
    $this->projects->attributes([
        ResourceAttribute::make('name')->readable(false),
        ResourceAttribute::fromAttribute(ProjectAttribute::Cost),
        ResourceAttribute::make('notes'),
    ]);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))
        ->schema(static fn (Project $record): array => [TextInput::make('name'), TextInput::make('cost'), TextInput::make('id'), TextInput::make('description')->attribute('notes')])
        ->mutateRecordDataUsing(static function (array $data, Project $record): array {
            expect($data)->toBe(['notes' => 'Ready for review']);

            return ['name' => 'Restored', 'cost' => 'Restored', 'id' => $record->id, 'notes' => 'Updated'];
        });
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->get('/app/details', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Atlas');
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state', ['name' => '', 'cost' => '', 'id' => '', 'description' => 'Updated']);
});
