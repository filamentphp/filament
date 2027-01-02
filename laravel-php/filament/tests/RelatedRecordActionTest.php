<?php

namespace Filament\Tests\RelatedRecords;

use Filament\Actions\ActionFailed;
use Filament\Actions\Approval;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Agents\ResourceTools;
use Filament\Attribute as AttributeDefinition;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Http\JsonApi;
use Filament\Models\Contracts\HasTenants;
use Filament\Page as CustomPage;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Team extends Model
{
    public $timestamps = false;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class)->withPivot('id', 'role');
    }

    public function leads(): BelongsToMany
    {
        return $this->belongsToMany(Member::class)->withPivot('id', 'role')->wherePivot('role', '!=', 'viewer');
    }

    public function guests(): BelongsToMany
    {
        return $this->belongsToMany(Member::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    public function developers(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'member_team')->using(Skills::class)->withPivot('id', 'languages');
    }
}

/** Stores a list of languages on each link. */
class Skills extends Pivot
{
    public $incrementing = true;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['languages' => 'array'];
    }
}

class Member extends Model
{
    public $timestamps = false;

    public function peers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'peers', 'owner_id', 'peer_id');
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

class Organization extends Model {}

enum MembershipAttribute: string implements HasAttribute
{
    case Role = 'role';

    public function getAttribute(): AttributeDefinition
    {
        return AttributeDefinition::make($this)
            ->rules(['required', 'string'])
            ->options(['manager' => 'Manager', 'contributor' => 'Contributor', 'viewer' => 'Viewer'])
            ->authorizeView(static fn (GenericUser $user): Response => $user->id === 2 ? Response::deny() : Response::allow())
            ->authorizeUpdate(static fn (GenericUser $user, ?Team $record): Response => $user->id === 3 && $record?->id === 7 ? Response::deny('Role locked.') : Response::allow());
    }
}

enum SkillAttribute: string implements HasAttribute
{
    case Languages = 'languages';

    public function getAttribute(): AttributeDefinition
    {
        return AttributeDefinition::make($this)->options(['php' => 'PHP', 'go' => 'Go', 'rust' => 'Rust']);
    }
}

class Manager extends GenericUser implements HasTenants
{
    public function canAccessTenant(Model $tenant): bool
    {
        return in_array($tenant->getKey(), [1, 2], true);
    }

    public function getTenants(Panel $panel): array
    {
        return Organization::query()->whereKey([1, 2])->get()->all();
    }
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/related-record-actions.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table teams (id integer primary key)');
    DB::statement('create table members (id integer primary key, name text, team_id integer)');
    DB::statement('create table member_team (id integer primary key, team_id integer, member_id integer references members(id) on delete cascade, role text)');
    DB::table('teams')->insert([['id' => $this->case['parent']], ['id' => $this->case['otherParent']]]);
    $this->teams = Resource::make(Team::class);
    $this->members = Resource::make(Member::class)->form(Schema::start([TextInput::make('name')->required()]));
});

it('uses a standalone relationship and rejects a record that moved before submission', function (): void {
    $team = Team::findOrFail(7);
    $member = CreateAction::make()->relationship(static fn () => $team->reports())
        ->schema([TextInput::make('name')->required()])->run(data: ['name' => 'Ada']);

    expect($member->team_id)->toBe(7);
    EditAction::make()->record($member)->relationship($team->reports())->schema([TextInput::make('name')])->run(data: ['name' => 'Grace']);
    expect($member->refresh()->name)->toBe('Grace');

    $delete = DeleteAction::make()->record($member)->relationship($team->reports());
    DB::table('members')->where('id', $member->id)->update(['team_id' => 12]);
    expect(fn () => $delete->run())->toThrow(ModelNotFoundException::class)
        ->and($member->refresh()->team_id)->toBe(12);
});

it('creates and edits through a relationship on the owner connection', function (): void {
    config(['database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('archive')->statement('create table teams (id integer primary key)');
    DB::connection('archive')->statement('create table members (id integer primary key, name text, team_id integer)');
    $team = Team::on('archive')->forceCreate(['id' => 7]);
    $member = CreateAction::make()->relationship($team->reports())->schema([TextInput::make('name')])->run(data: ['name' => 'Ada']);
    EditAction::make()->record($member)->relationship($team->reports())->schema([TextInput::make('name')])->run(data: ['name' => 'Grace']);

    expect($team->reports()->sole()->name)->toBe('Grace')->and(Member::count())->toBe(0);
});

it('checks both model policies for standalone relationships, even with explicit action authorization', function (): void {
    Gate::policy(Team::class, (new class
    {
        public function view(GenericUser $user, Team $team): bool
        {
            return $team->id === 7;
        }
    })::class);
    Gate::policy(Member::class, (new class
    {
        public function delete(GenericUser $user, Member $member): bool
        {
            return $member->name !== 'Protected';
        }
    })::class);

    $team = Team::findOrFail(7);
    $create = CreateAction::make()->schema([TextInput::make('name')]);
    expect(fn () => $create->relationship(Team::findOrFail(12)->members())->run(data: ['name' => 'Denied']))->toThrow(AuthorizationException::class);
    $member = $create->relationship($team->members())->run(data: ['name' => 'Ada']);
    $delete = DeleteAction::make()->relationship($team->members())->record($member)->authorize(true);
    Member::whereKey($member)->update(['name' => 'Protected']);
    expect(fn () => $delete->run())->toThrow(AuthorizationException::class)
        ->and($team->members()->sole()->name)->toBe('Protected');
});

it('creates, edits and deletes standalone records without publishing an action', function (): void {
    $member = CreateAction::make()->model(Member::class)->schema([TextInput::make('name')])->run(data: ['name' => 'Ada']);
    EditAction::make()->record(static fn () => $member)->schema([TextInput::make('name')])->run(data: ['name' => 'Grace']);
    expect($member->refresh()->name)->toBe('Grace');
    expect(fn () => DeleteAction::make()->record($member)->authorize(false)->run())->toThrow(AuthorizationException::class);
    DeleteAction::make()->record($member)->run();
    expect($member->fresh())->toBeNull();
});

it('applies page defaults only to callbacks returning the resource model', function (): void {
    $team = Team::findOrFail(7);
    $member = Member::forceCreate(['id' => 7, 'name' => 'Ada']);
    $this->teams->pages([
        'index' => Page::route('/')->headerActions([
            EditAction::make('editMember')->record(static fn () => $member)->schema([TextInput::make('name')]),
            EditAction::make('editTeam')->record(static fn () => $team),
        ]),
        'edit' => Page::route('/{record}/edit'),
    ]);
    Panel::make('admin')->resources([$this->teams])->register();

    $this->get('/admin/teams', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.headerActions.0.props.surface', 'modal')
        ->assertJsonPath('props.page.headerActions.0.props.url', null)
        ->assertJsonPath('props.page.headerActions.1.props.url', url('/admin/teams/7/edit'));

    $this->teams->authorizeEditUsing(static fn (): bool => false);
    $this->get('/admin/teams', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.headerActions.1.hidden', true)
        ->assertJsonPath('props.page.headerActions.0.props.surface', 'modal');
});

it('requires a selected child even when the page record belongs to its own relationship', function (): void {
    DB::statement('create table peers (owner_id integer, peer_id integer)');
    $member = Member::forceCreate(['name' => 'Ada']);
    $member->peers()->attach($member);
    $this->members->pages(['edit' => EditRecord::route('/{record}/edit')->headerActions([
        DeleteAction::make('implicit')->relationship($member->peers()),
        DeleteAction::make('selected')->relationship($member->peers())->record($member),
    ])]);
    Panel::make('admin')->resources([$this->members])->register();
    $this->get('/admin/members/1/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.headerActions.0.hidden', true)
        ->assertJsonPath('props.page.headerActions.1.props.surface', 'modal');
});

it('resolves related inline form targets on each request', function (): void {
    $member = Member::forceCreate(['team_id' => 7, 'name' => 'Ada']);
    $owner = static fn () => Team::findOrFail(request()->integer('team'))->reports();
    Panel::make('admin')->pages([CustomPage::make('members')->content([
        CreateAction::make()->relationship($owner)->schema([TextInput::make('name')])->getForm(),
        EditAction::make()->relationship($owner)->record(static fn () => $member)->schema([TextInput::make('name')])->getForm(),
    ])])->register();
    $this->get('/admin/members?team=7', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.1.props.state.name', 'Ada');
    $this->postJson('/admin/members?team=7', ['component' => 'create', 'method' => 'submit', 'state' => ['name' => 'Bea']])->assertOk();
    expect(Member::where('name', 'Bea')->sole()->team_id)->toBe(7);
    $this->get('/admin/members?team=12', ['X-Inertia' => 'true'])->assertNotFound();
});

it('rejects a flat API endpoint for an action that requires a parent', function (): void {
    $this->members->parentResource($this->teams)->actions([DeleteAction::make()->api()]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
})->throws(LogicException::class, 'Enable the write on the related resource API');

it('refuses an agent tool write whose action belongs to a parent the tool has no argument for', function (): void {
    $this->members->attributes([Attribute::make('name')])->actions([CreateAction::make()->relationship(static fn () => Team::findOrFail(7)->reports())]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    ResourceTools::make(['members' => ['list', 'create']])->getTools('admin');
})->throws(LogicException::class, "The [create] agent tool on [members] can't run an action that belongs to a parent resource the tool has no argument for.");

it('refuses a parent argument that another agent tool argument already uses', function (): void {
    $this->members->parentResource($this->teams->asParent()->relationship('members')->inverseRelationship('page'))->attributes([Attribute::make('name')]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    ResourceTools::make(['members' => ['read']])->getTools('admin');
})->throws(LogicException::class, "The agent tools on [members] can't take the parent argument [page]");

it('uses the registered parent policy for a class declaration outside a panel request', function (): void {
    $teams = new class(Team::class) extends Resource {};
    $this->members->parentResource($teams::class)->actions([CreateAction::make()]);
    Panel::make('admin')->resources([$this->members, $teams])->register();

    $create = $this->members->getAction('create')->forParent(7);
    $teams->authorizeRecordUsing(static fn (): bool => false);
    expect(fn () => $create->run(data: $this->case['create']))->toThrow(AuthorizationException::class);

    $teams->authorizeRecordUsing(static fn (): bool => true);
    $create->run(data: $this->case['create']);
    expect(Team::findOrFail(7)->members()->sole()->name)->toBe('Ada');
});

it('does not keep an unscoped action alive when a parent is added', function (): void {
    $this->members->actions([CreateAction::make()]);
    $unscoped = $this->members->getAction('create');
    $scoped = $this->members->parentResource($this->teams)->getAction('create');

    expect(fn () => $unscoped->run(data: $this->case['create']))->toThrow(LogicException::class, 'no longer registered');
    $scoped->forParent(7)->run(data: $this->case['create']);
    expect(Team::findOrFail(7)->members()->sole()->name)->toBe('Ada');

    $this->members->parentResource(null)->getAction('create')->run(data: $this->case['edit']);
    expect(Member::count())->toBe(2);
});

it('runs the registered actions only for current members of the selected parent', function (): void {
    $case = $this->case;
    $team = Team::findOrFail($case['parent']);

    foreach ($case['relationships'] as $name) {
        $this->members->parentResource($this->teams->asParent()->relationship($name))->actions([
            CreateAction::make(),
            EditAction::make(),
            DeleteAction::make(),
        ]);
        $create = $this->members->getAction('create');
        $edit = $this->members->getAction('edit');
        $delete = $this->members->getAction('delete');
        expect(fn () => $create->run(data: $case['create']))->toThrow(ModelNotFoundException::class);
        $member = $create->forParent($team->id)->run(data: $case['create']);
        expect($team->{$name}()->sole()->name)->toBe($case['create']['name'])
            ->and(fn () => $edit->forParent($case['otherParent'])->run($member->id, $case['rejected']))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $delete->forParent($case['otherParent'])->run($member->id))->toThrow(ModelNotFoundException::class);
        $edit->forParent($team->id)->run($member->id, $case['edit']);
        expect($member->refresh()->name)->toBe($case['edit']['name']);
        $delete->forParent($team->id)->run($member->id);
        expect(Member::find($member->id))->toBeNull();

        $moved = $create->forParent($team->id)->run(data: $case['create']);

        if ($name === 'members') {
            $team->members()->detach($moved);
        } else {
            $moved->team_id = $case['otherParent'];
            $moved->save();
        }
        expect(fn () => $edit->forParent($team->id)->run($moved->id, $case['rejected']))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $delete->forParent($team->id)->run($moved->id))->toThrow(ModelNotFoundException::class)
            ->and($moved->refresh()->name)->toBe($case['create']['name']);
    }
});

it('checks the parent and each child permission independently and keeps custom saves in scope', function (): void {
    $this->members->parentResource($this->teams->asParent()->relationship('reports'))->actions([
        CreateAction::make()
            ->mutateDataUsing(static fn (array $data): array => ['name' => strtoupper($data['name']), 'team_id' => 12])
            ->using(static fn (array $data) => Member::forceCreate($data)),
        EditAction::make()
            ->using(static fn (Member $record) => $record->forceFill(['team_id' => 12])->save()),
        DeleteAction::make(),
    ]);
    $create = $this->members->getAction('create')->forParent(7);
    $edit = $this->members->getAction('edit')->forParent(7);
    $delete = $this->members->getAction('delete')->forParent(7);
    $this->members->authorizeCreateUsing(static fn () => false);
    expect(fn () => $create->run(data: ['name' => 'Ada']))->toThrow(AuthorizationException::class);
    $this->members->authorizeCreateUsing(static fn () => true);
    $member = $create->run(data: ['name' => 'Ada']);
    expect($member->name)->toBe('ADA')->and($member->team_id)->toBe(7)
        ->and(fn () => $edit->run($member->id, ['name' => 'Move']))->toThrow(ModelNotFoundException::class)
        ->and($member->refresh()->team_id)->toBe(7);
    $this->members->authorizeEditUsing(static fn () => false)->authorizeDeleteUsing(static fn () => false);
    expect(fn () => $edit->run($member->id, ['name' => 'Denied']))->toThrow(AuthorizationException::class)
        ->and(fn () => $delete->run($member->id))->toThrow(AuthorizationException::class);
    $this->teams->authorizeRecordUsing(static fn () => false);
    expect(fn () => $create->run(data: ['name' => 'Denied']))->toThrow(AuthorizationException::class)
        ->and(Member::count())->toBe(1);
});

it('rechecks permission when `before()` changes the related record', function (): void {
    $member = Member::forceCreate(['name' => 'Ada', 'team_id' => 7]);
    $allowed = static fn (Member $record): bool => $record->name === 'Ada';
    $change = static fn (Member $record) => Member::whereKey($record)->update(['name' => 'Bea']);
    $this->members->parentResource($this->teams->asParent()->relationship('reports'))->authorizeEditUsing($allowed)->authorizeDeleteUsing($allowed)->actions([
        EditAction::make()->before($change),
        DeleteAction::make()->before($change),
    ]);
    expect(fn () => $this->members->getAction('edit')->forParent(7)->run($member->id, ['name' => 'Grace']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->members->getAction('delete')->forParent(7)->run($member->id))->toThrow(AuthorizationException::class)
        ->and(Member::sole()->name)->toBe('Ada');
});

it('only requests and reads approval for current members of the selected parent', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    $member = Member::forceCreate(['name' => 'Ada']);
    $team = Team::findOrFail(7);
    $team->members()->attach($member);
    $delete = $this->members->parentResource($this->teams)->actions([
        DeleteAction::make()
            ->requiresApproval(Approval::make()->authorizeRequestUsing(static fn (): bool => true)),
    ])->getAction('delete');

    expect(fn () => $delete->forParent(12)->requestApproval($member->id))->toThrow(NotFoundHttpException::class);
    $request = $delete->forParent(7)->requestApproval($member->id);
    Team::findOrFail(12)->members()->attach($member);
    expect(fn () => $delete->forParent(12)->getApproval()->round($request->id))->toThrow(NotFoundHttpException::class);
    $team->members()->detach($member);
    expect(fn () => $delete->forParent(7)->getApproval()->round($request->id))->toThrow(NotFoundHttpException::class);
});

it('scopes a retry and its result to the parent', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $create = $this->members->parentResource($this->teams->asParent()->relationship('reports'))->actions([
        CreateAction::make()
            ->retryable()->authorizeResultUsing(static fn (): bool => true),
    ])->getAction('create');

    $create->forParent(7)->attempt(null, ['name' => 'Ada'], 'new-member');
    $create->forParent(7)->attempt(null, ['name' => 'Ada'], 'new-member');
    expect(Member::sole()->team_id)->toBe(7)
        ->and(fn () => $create->forParent(12)->result('new-member'))->toThrow(NotFoundHttpException::class);
});

it('keeps children of a shared parent within the current tenant', function (): void {
    $this->actingAs(new Manager(['id' => 1]));
    $tenancy = json_decode(file_get_contents(__DIR__ . '/../../../conformance/tenancy.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::table('organizations')->insert($tenancy['organizations']);
    DB::statement('alter table members add column organization_id integer');
    $member = Member::forceCreate(['name' => 'Ada', 'organization_id' => 1]);
    Team::findOrFail(7)->members()->attach($member);
    $this->members->parentResource($this->teams)->actions([
        CreateAction::make(),
        EditAction::make(),
    ]);
    $this->teams->scopeToTenant(false)->pages(['view' => Page::route('/{record}')->headerActions([
        $this->members->getAction('create'),
        $this->members->getAction('edit')->subject($member),
    ])]);
    Panel::make('staff')->tenant(Organization::class)->resources([$this->teams, $this->members])->register();
    $open = ['component' => 'headerActions.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $north = $this->get('/staff/1/teams/7', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($north, $open)->assertOk()->assertJsonPath('result.schema.0.props.state.name', 'Ada');
    $south = $this->get('/staff/2/teams/7', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($south, $open)->assertNotFound();
    $this->postJson($south, ['component' => 'headerActions.create', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Bea'], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('result.completion.close', true);
    expect(Team::findOrFail(7)->members()->where('name', 'Bea')->sole()->organization_id)->toBe(2);
});

it('keeps nested agent tools inside the tenant of their parent', function (): void {
    $this->actingAs(new Manager(['id' => 1]));
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::table('organizations')->insert([['id' => 1, 'slug' => 'north'], ['id' => 2, 'slug' => 'south']]);
    DB::statement('alter table teams add column organization_id integer');
    DB::table('teams')->where('id', 7)->update(['organization_id' => 1]);
    DB::table('teams')->where('id', 12)->update(['organization_id' => 2]);
    Member::forceCreate(['team_id' => 7, 'name' => 'Ada']);
    Member::forceCreate(['team_id' => 12, 'name' => 'Bea']);
    $this->members->parentResource($this->teams->asParent()->relationship('reports'))
        ->scopeToTenant(false)->attributes([Attribute::make('name')])->actions([CreateAction::make()])->api(Api::make()->create());
    Panel::make('staff')->tenant(Organization::class)->resources([$this->teams, $this->members])->register();

    foreach ([1 => '7', 2 => '12'] as $tenant => $team) {
        $tools = collect(ResourceTools::make(['members' => ['list', 'create']])->getTools('staff', Organization::findOrFail($tenant)))->keyBy(static fn (Tool $tool): string => $tool->name());
        $call = static fn (string $tool, array $arguments): array => json_decode((string) $tools[$tool]->handle(new ToolRequest($arguments)), true, flags: JSON_THROW_ON_ERROR);
        expect($call('members_list', ['team' => $team])['data'])->toHaveCount(1);
        $otherTeam = $team === '7' ? '12' : '7';
        expect($call('members_list', ['team' => $otherTeam])['errors'][0]['status'])->toBe('404')
            ->and($call('members_create', ['team' => $otherTeam, 'attributes' => ['name' => 'Outside']])['errors'][0]['status'])->toBe('404')
            ->and(Member::where('name', 'Outside')->exists())->toBeFalse();
    }
});

it('keeps a single parent link when the form also selects the parent', function (): void {
    $create = $this->members->parentResource($this->teams)->actions([
        CreateAction::make()->schema([
            TextInput::make('name'),
            Select::make('teams')->multiple()->relationship('teams', 'id')->authorizeOptionUsing(static fn (): bool => true),
        ]),
    ])->getAction('create');

    $member = $create->forParent(7)->run(data: ['name' => 'Ada', 'teams' => ['7', '12']]);
    expect($member->teams()->orderBy('teams.id')->pluck('teams.id')->all())->toBe([7, 12]);
});

it('keeps a single link when `using()` creates through a many-to-many relationship', function (): void {
    $create = $this->members->parentResource($this->teams)->actions([
        CreateAction::make()
            ->using(static fn (BelongsToMany $relationship, array $data) => $relationship->save((new Member)->forceFill($data))),
    ])->getAction('create');

    $member = $create->forParent(7)->run(data: ['name' => 'Ada']);
    expect(Team::findOrFail(7)->members()->sole()->is($member))->toBeTrue();

    $reuse = $this->members->actions([
        CreateAction::make()
            ->using(static fn () => $member),
    ])->getAction('create');
    expect(fn () => $reuse->forParent(7)->run(data: ['name' => 'Bea']))->toThrow(ActionFailed::class)
        ->and(fn () => $reuse->forParent(12)->run(data: ['name' => 'Bea']))->toThrow(ActionFailed::class)
        ->and(Team::findOrFail(12)->members()->exists())->toBeFalse();
});

it('rolls back the new record and its link when the after hook fails', function (): void {
    $create = $this->members->parentResource($this->teams)->actions([
        CreateAction::make()
            ->after(static function (Team $ownerRecord, Member $record): never {
                expect($ownerRecord->members()->sole()->is($record))->toBeTrue();

                throw new ActionFailed('Rejected');
            }),
    ])->getAction('create');
    expect(fn () => $create->forParent(7)->run(data: ['name' => 'Ada']))->toThrow(ActionFailed::class)
        ->and(Member::count())->toBe(0)->and(DB::table('member_team')->count())->toBe(0);
});

it('rolls back a related write if either resource leaves its scope', function (): void {
    $this->members->parentResource($this->teams->asParent()->relationship('reports'))->modifyQueryUsing(static fn (Builder $query) => $query->where('name', '!=', 'Hidden'))->actions([
        CreateAction::make(),
        EditAction::make()
            ->after(static fn (Team $ownerRecord) => $ownerRecord->delete()),
        DeleteAction::make()
            ->after(static fn (Team $ownerRecord) => $ownerRecord->delete()),
    ]);
    $create = $this->members->getAction('create')->forParent(7);
    expect(fn () => $create->run(data: ['name' => 'Hidden']))->toThrow(ModelNotFoundException::class)
        ->and(Member::count())->toBe(0);
    $member = $create->run(data: ['name' => 'Ada']);
    expect(fn () => $this->members->getAction('edit')->forParent(7)->run($member->id, ['name' => 'Bea']))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->members->getAction('delete')->forParent(7)->run($member->id))->toThrow(ModelNotFoundException::class)
        ->and(Team::findOrFail(7)->reports()->sole()->name)->toBe('Ada');
});

it('does not replace a related subject with the same key on another connection', function (): void {
    config(['database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('archive')->statement('create table members (id integer primary key, name text, team_id integer)');
    $archived = Member::on('archive')->forceCreate(['team_id' => 7, 'name' => 'Archived']);
    $local = Member::forceCreate(['id' => $archived->id, 'team_id' => 7, 'name' => 'Ada']);
    expect($archived->is($local))->toBeFalse();
    $this->members->parentResource($this->teams->asParent()->relationship('reports'))->actions([DeleteAction::make()]);
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([
        $this->members->getAction('delete')->subject($archived),
    ])]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    $url = $this->get('/admin/teams/7', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $response = $this->postJson($url, ['component' => 'headerActions.delete', 'method' => 'action', 'arguments' => (object) []]);
    expect(Member::sole()->name)->toBe('Ada')->and(Member::on('archive')->sole()->name)->toBe('Archived');
    $response->assertOk()->assertJsonPath('outcome', 'failure');
});

it('binds the parent page separately from the child and rejects a move while editing', function (): void {
    $member = Member::forceCreate(['team_id' => 7, 'name' => 'Ada']);
    $this->members->parentResource($this->teams->asParent()->relationship('reports'))->actions([
        CreateAction::make(),
        EditAction::make(),
    ]);
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([
        $this->members->getAction('create'),
        $this->members->getAction('edit')->subject($member),
    ])]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    $url = $this->get('/admin/teams/7', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $submit = ['method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Grace'], 'arguments' => (object) [],
    ]]];
    $this->postJson($url, ['component' => 'headerActions.create', ...$submit])->assertOk()->assertJsonPath('result.completion.close', true);
    expect(Member::where('name', 'Grace')->sole()->team_id)->toBe(7);
    $open = ['component' => 'headerActions.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $submit['arguments']['request']['editBaseline'] = $this->postJson($url, $open)->assertOk()->assertJsonPath('result.schema.0.props.state.name', 'Ada')->json('result.schema.0.props.editBaseline');
    Member::whereKey($member->getKey())->update(['team_id' => 12]);
    $this->postJson($url, ['component' => 'headerActions.edit', ...$submit])->assertNotFound();
    expect($member->refresh()->name)->toBe('Ada');
});

it('exposes only nested resource writes for a scoped action', function (string $relationship): void {
    $this->members->parentResource($this->teams->asParent()->relationship($relationship))->attributes([Attribute::make('name')])->actions([
        CreateAction::make()
            ->mutateDataUsing(static fn (array $data): array => ['name' => strtoupper($data['name'])]),
        EditAction::make(),
        DeleteAction::make(),
    ])->api(static fn (Api $api): Api => $api->create()->update()->delete());
    Panel::make('staff')->resources([$this->members, $this->teams])->register();
    $write = fn (string $method, string $path, array $data) => $this->call($method, '/api/staff/' . $path, server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode(['data' => ['type' => 'members', ...$data]]));
    $create = ['attributes' => $this->case['create']];
    $write('POST', 'members', $create)->assertNotFound();
    $this->teams->authorizeRecordUsing(static fn () => false);
    $write('POST', 'teams/7/members', $create)->assertForbidden();
    $this->teams->authorizeRecordUsing(static fn () => true);
    $write('POST', 'teams/7/members', $create)->assertCreated();
    $member = Team::findOrFail(7)->{$relationship}()->sole();
    expect($member->name)->toBe('ADA');
    $edit = ['id' => (string) $member->id, 'attributes' => $this->case['edit']];

    foreach (['PATCH', 'DELETE'] as $method) {
        $document = ['meta' => ['readIdentifier' => 'stale']];

        if ($method === 'PATCH') {
            $document['data'] = ['type' => 'members', ...$edit];
        }

        foreach ([12 => 404, 7 => 409] as $team => $status) {
            $this->call($method, "/api/staff/teams/{$team}/members/{$member->id}", server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode($document))->assertStatus($status);
        }
    }
    $write('PATCH', "teams/12/members/{$member->id}", $edit)->assertNotFound();
    $write('PATCH', "teams/7/members/{$member->id}", $edit)->assertOk();
    expect($member->refresh()->name)->toBe('Bea');
    $this->delete("/api/staff/teams/12/members/{$member->id}")->assertNotFound();
    $this->delete("/api/staff/teams/7/members/{$member->id}")->assertOk();
    expect(Member::count())->toBe(0);
})->with(['reports', 'members']);

it('only returns a related action receipt under its original parent', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $this->members->parentResource($this->teams->asParent()->relationship('reports'))->attributes([Attribute::make('name')])->actions([
        CreateAction::make()->retryable()->authorizeResultUsing(static fn (): bool => true),
    ])->api(static fn (Api $api): Api => $api->create());
    Panel::make('staff')->resources([$this->teams, $this->members])->register();
    $this->call('POST', '/api/staff/teams/7/members', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode([
        'data' => ['type' => 'members', 'attributes' => $this->case['create']], 'meta' => ['requestId' => 'new-member'],
    ]))->assertCreated();
    $this->get('/api/staff/teams/7/members/actions/create/results/new-member')->assertOk()->assertJsonPath('meta.outcome', 'success');
    $this->get('/api/staff/teams/12/members/actions/create/results/new-member')->assertNotFound();
    $this->get('/api/staff/members/actions/create/results/new-member')->assertNotFound();
});

it('keeps a member’s role separate on each team when creating and editing', function (): void {
    $pivot = $this->case['pivot'];
    $this->members->parentResource($this->teams)->actions([
        CreateAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->schema([TextInput::make('name')->required(), Select::fromPivotAttribute(MembershipAttribute::Role)]),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->schema([TextInput::make('name')->required(), Select::fromPivotAttribute(MembershipAttribute::Role)]),
    ]);
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail($this->case['otherParent'])->members()->attach($member, ['role' => $pivot['create']['role']]);
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([
        $this->members->getAction('create'),
        $this->members->getAction('edit')->subject($member),
    ])]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();

    $url = $this->get('/admin/teams/' . $this->case['otherParent'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $open = $this->postJson($url, ['component' => 'headerActions.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertOk()
        ->assertJsonPath('result.schema.0.props.state', ['name' => 'Ada', 'pivot.role' => $pivot['create']['role']]);
    $this->postJson($url, ['component' => 'headerActions.edit', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Bea', 'pivot.role' => $pivot['edit']['role']], 'arguments' => (object) [], 'editBaseline' => $open->json('result.schema.0.props.editBaseline'),
    ]]])->assertOk()->assertJsonPath('result.completion.close', true);

    $url = $this->get('/admin/teams/' . $this->case['parent'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'headerActions.create', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Cy', 'pivot.role' => $pivot['create']['role']], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('result.completion.close', true);
    $created = $this->members->getAction('create')->forParent($this->case['otherParent'])->run(data: ['name' => 'Dee', 'pivot.role' => $pivot['edit']['role']]);

    expect(DB::table('member_team')->orderBy('id')->get(['team_id', 'member_id', 'role'])->map(static fn (object $row): array => (array) $row)->all())->toBe([
        ['team_id' => $this->case['otherParent'], 'member_id' => $member->id, 'role' => $pivot['edit']['role']],
        ['team_id' => $this->case['parent'], 'member_id' => Member::where('name', 'Cy')->sole()->id, 'role' => $pivot['create']['role']],
        ['team_id' => $this->case['otherParent'], 'member_id' => $created->id, 'role' => $pivot['edit']['role']],
    ])->and($member->refresh()->name)->toBe('Bea');
});

it('creates and edits a list of languages on each link with a checkbox list and a casting pivot model', function (): void {
    DB::statement('alter table member_team add column languages text');
    $schema = static fn (): array => [TextInput::make('name')->required(), CheckboxList::fromPivotAttribute(SkillAttribute::Languages)];
    $this->members->parentResource($this->teams->asParent()->relationship('developers')->inverseRelationship('teams'))->actions([
        CreateAction::make()->allowPivotAttributes([SkillAttribute::Languages])->schema($schema()),
        EditAction::make()->allowPivotAttributes([SkillAttribute::Languages])->schema($schema()),
    ]);
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail(7)->developers()->attach($member, ['languages' => ['rust']]);
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([
        $this->members->getAction('create'),
        $this->members->getAction('edit')->subject($member),
    ])]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();

    $url = $this->get('/admin/teams/7', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $open = $this->postJson($url, ['component' => 'headerActions.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertOk()
        ->assertJsonPath('result.schema.0.props.state', ['name' => 'Ada', 'pivot.languages' => ['rust']])
        ->assertJsonPath('result.schema.0.schema.1.props.options', [['value' => 'php', 'label' => 'PHP'], ['value' => 'go', 'label' => 'Go'], ['value' => 'rust', 'label' => 'Rust']]);
    $this->postJson($url, ['component' => 'headerActions.edit', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Ada', 'pivot.languages' => ['go', 'php']], 'arguments' => (object) [], 'editBaseline' => $open->json('result.schema.0.props.editBaseline'),
    ]]])->assertOk()->assertJsonPath('result.completion.close', true);
    $this->postJson($url, ['component' => 'headerActions.create', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Cy', 'pivot.languages' => ['php', 'go']], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('result.completion.close', true);
    $this->postJson($url, ['component' => 'headerActions.create', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Dee', 'pivot.languages' => ['cobol']], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('result.errors', ['pivot.languages' => 'The selected languages is invalid.']);

    expect(DB::table('member_team')->orderBy('id')->pluck('languages', 'member_id')->all())->toBe([
        $member->id => '["go","php"]',
        Member::where('name', 'Cy')->sole()->id => '["php","go"]',
    ])->and(Member::where('name', 'Dee')->exists())->toBeFalse();
});

it('rejects an invalid role without saving the member or its link', function (): void {
    $this->members->parentResource($this->teams)->actions([
        CreateAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
    ]);
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail(7)->members()->attach($member, ['role' => 'manager']);
    $create = $this->members->getAction('create')->forParent(7);
    $edit = $this->members->getAction('edit')->forParent(7);

    foreach ($this->case['pivot']['invalid'] as $values) {
        $input = ['name' => 'Bea', ...array_combine(array_map(static fn (string $name): string => "pivot.{$name}", array_keys($values)), $values)];
        expect(static fn () => $create->run(data: $input))->toThrow(ValidationException::class)
            ->and(static fn () => $edit->run($member->id, $input))->toThrow(ValidationException::class);
    }

    $failing = EditAction::make()->relationship(Team::findOrFail(7)->members())->record($member)
        ->allowPivotAttributes([MembershipAttribute::Role])
        ->after(static fn (): never => throw new ActionFailed('Rejected'));
    expect(static fn () => $failing->run(data: ['name' => 'Bea', 'pivot.role' => 'contributor']))->toThrow(ActionFailed::class);

    expect(Member::pluck('name')->all())->toBe(['Ada'])
        ->and(DB::table('member_team')->pluck('role')->all())->toBe(['manager']);
});

it('hides or locks the role for a caller who may not see or change it', function (int $userId): void {
    $this->actingAs(new GenericUser(['id' => $userId]));
    $schema = [TextInput::make('name')->required(), Select::fromPivotAttribute(MembershipAttribute::Role)];
    $this->members->parentResource($this->teams)->actions([
        CreateAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->schema($schema),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->schema($schema),
    ]);
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail(7)->members()->attach($member, ['role' => 'manager']);
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([
        $this->members->getAction('create'),
        $this->members->getAction('edit')->subject($member),
    ])]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    $url = $this->get('/admin/teams/7', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $submit = static fn (string $action, array $state, ?string $baseline = null): array => ['component' => "headerActions.{$action}", 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [], ...($baseline === null ? [] : ['editBaseline' => $baseline]),
    ]]];

    $this->postJson($url, ['component' => 'headerActions.create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertOk()
        ->assertJsonPath('result.schema.0.schema.1.' . ($userId === 2 ? 'hidden' : 'props.disabled'), true);
    $this->postJson($url, $submit('create', ['name' => 'Bea', 'pivot.role' => 'contributor']))->assertOk()->assertJsonStructure(['result' => ['errors' => ['pivot.role']]]);
    $open = $this->postJson($url, ['component' => 'headerActions.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertOk()
        ->assertJsonPath('result.schema.0.schema.1.' . ($userId === 2 ? 'hidden' : 'props.disabled'), true)
        ->assertJsonPath('result.schema.0.props.state', ['name' => 'Ada', ...($userId === 2 ? [] : ['pivot.role' => 'manager'])]);
    $baseline = $open->json('result.schema.0.props.editBaseline');
    $this->postJson($url, $submit('edit', ['name' => 'Bea', 'pivot.role' => 'contributor'], $baseline))->assertOk()->assertJsonStructure(['result' => ['errors' => ['pivot.role']]]);
    expect(Member::pluck('name')->all())->toBe(['Ada'])
        ->and(DB::table('member_team')->pluck('role')->all())->toBe(['manager'])
        ->and(fn () => $this->members->getAction('edit')->forParent(7)->run($member->id, ['name' => 'Bea', 'pivot.role' => 'contributor']))->toThrow(ValidationException::class);

    $this->postJson($url, $submit('edit', ['name' => 'Cy', ...($userId === 2 ? [] : ['pivot.role' => 'manager'])], $baseline))->assertOk()->assertJsonPath('result.completion.close', true);
    $this->postJson($url, $submit('create', ['name' => 'Dee']))->assertOk()->assertJsonPath('result.completion.close', true);
    expect($member->refresh()->name)->toBe('Cy')
        ->and(DB::table('member_team')->orderBy('id')->pluck('role')->all())->toBe(['manager', null]);
})->with(['cannot view' => 2, 'cannot update' => 3]);

it('writes roles through `data.meta.pivot` on the nested API', function (): void {
    $this->members->parentResource($this->teams)->attributes([Attribute::make('name')])->actions([
        CreateAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
    ])->api(static fn (Api $api): Api => $api->create()->update());
    Panel::make('staff')->resources([$this->members, $this->teams])->register();
    $write = fn (string $method, string $path, array $data) => $this->call($method, '/api/staff/teams/' . $path, server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode(['data' => ['type' => 'members', ...$data]]));
    $pivot = $this->case['pivot'];

    foreach ($pivot['invalid'] as $values) {
        $write('POST', '7/members', ['attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $values]])->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/meta/pivot/' . array_key_first($values));
    }

    $write('POST', '7/members', ['attributes' => ['name' => 'Ada', 'pivot' => $pivot['create']]])->assertUnprocessable()
        ->assertJsonPath('errors.0.source.pointer', '/data/attributes/pivot');
    $write('POST', '7/members', ['attributes' => ['name' => 'Ada', ...$pivot['create']]])->assertUnprocessable()
        ->assertJsonPath('errors.0.source.pointer', '/data/attributes/role');
    $write('POST', '7/members', ['attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $pivot['create'], 'role' => 'manager']])->assertBadRequest();
    expect(Member::count())->toBe(0);

    $write('POST', '7/members', ['attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $pivot['create']]])->assertCreated();
    $member = Team::findOrFail(7)->members()->sole();
    Team::findOrFail(12)->members()->attach($member, $pivot['create']);

    foreach ($pivot['invalid'] as $values) {
        $write('PATCH', "12/members/{$member->id}", ['id' => (string) $member->id, 'attributes' => ['name' => 'Bea'], 'meta' => ['pivot' => $values]])->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/meta/pivot/' . array_key_first($values));
    }

    expect($member->refresh()->name)->toBe('Ada');
    $write('PATCH', "12/members/{$member->id}", ['id' => (string) $member->id, 'attributes' => ['name' => 'Bea'], 'meta' => ['pivot' => $pivot['edit']]])->assertOk();
    $write('PATCH', "7/members/{$member->id}", ['id' => (string) $member->id, 'attributes' => ['name' => 'Cy']])->assertOk();

    $this->actingAs(new GenericUser(['id' => 3]));
    $write('PATCH', "7/members/{$member->id}", ['id' => (string) $member->id, 'attributes' => ['name' => 'Dee'], 'meta' => ['pivot' => $pivot['edit']]])->assertUnprocessable()
        ->assertJsonPath('errors.0.source.pointer', '/data/meta/pivot/role')
        ->assertJsonPath('errors.0.detail', 'Role locked.');

    expect($member->refresh()->name)->toBe('Cy')
        ->and(DB::table('member_team')->orderBy('team_id')->pluck('role', 'team_id')->all())->toBe([7 => $pivot['create']['role'], 12 => $pivot['edit']['role']]);
});

it('reads each team’s role for a member through `meta.pivot` on the nested API', function (): void {
    $read = $this->case['pivot']['read'];
    $this->members->parentResource($this->teams->asParent()->relationship('members')->allowPivotAttributes([MembershipAttribute::Role]))->attributes([Attribute::make('name')])->api();
    Panel::make('staff')->openApi()->resources([$this->members, $this->teams])->register();
    $member = Member::forceCreate(['name' => 'Ada']);
    Member::forceCreate(['name' => 'Bea']);

    foreach ($read['links'] as $link) {
        Team::findOrFail($link['parent'])->members()->attach($member, $link['pivot']);
    }

    // A later link to the same team doesn't replace the first link's role.
    Team::findOrFail($read['links'][0]['parent'])->members()->attach($member, ['role' => 'viewer']);
    $get = fn (string $path) => $this->getJson("/api/staff/teams/{$path}", ['Accept' => JsonApi::MEDIA_TYPE])->assertOk();

    foreach ($read['links'] as $link) {
        $get("{$link['parent']}/members")->assertJsonCount(1, 'data')->assertJsonPath('data.0.meta.pivot', $link['pivot']);
        $get("{$link['parent']}/members/{$member->id}?fields[members]=")->assertJsonPath('data.attributes', [])->assertJsonPath('data.meta.pivot', $link['pivot']);
    }

    $schema = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/teams/{team}/members.get.responses.200.content')[JsonApi::MEDIA_TYPE]['schema'];
    expect($schema['properties']['data']['items']['properties']['meta']['properties']['pivot'])->toMatchArray(['type' => 'object', 'additionalProperties' => false])
        ->and($schema['properties']['data']['items']['properties']['meta']['properties']['pivot']['properties']['role']['enum'])->toContain('manager', 'contributor', 'viewer');

    $this->actingAs(new GenericUser(['id' => $read['hiddenFrom']]));

    foreach ($read['links'] as $link) {
        $get("{$link['parent']}/members")->assertJsonPath('data.0.id', (string) $member->id)->assertJsonMissingPath('data.0.meta.pivot');
        $get("{$link['parent']}/members/{$member->id}")->assertJsonMissingPath('data.meta.pivot');
    }
});

it('reads a role only from links that the relationship’s pivot constraints keep', function (): void {
    $members = Resource::make(Member::class)
        ->parentResource($this->teams->asParent()->relationship('leads')->allowPivotAttributes([MembershipAttribute::Role]))
        ->attributes([Attribute::make('name')])
        ->api();
    Panel::make('staff')->resources([$members, $this->teams])->register();
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail(12)->members()->attach($member, ['role' => 'viewer']);
    Team::findOrFail(12)->members()->attach($member, ['role' => 'manager']);

    $this->getJson("/api/staff/teams/12/members/{$member->id}", ['Accept' => JsonApi::MEDIA_TYPE])->assertOk()->assertJsonPath('data.meta.pivot', ['role' => 'manager']);
});

it('returns the saved link’s role from nested API writes', function (): void {
    $pivot = $this->case['pivot'];
    $this->members->parentResource($this->teams->asParent()->relationship('members')->allowPivotAttributes([MembershipAttribute::Role]))->attributes([Attribute::make('name')])->actions([
        CreateAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
    ])->api(static fn (Api $api): Api => $api->create()->update());
    Panel::make('staff')->resources([$this->members, $this->teams])->register();
    $write = fn (string $method, string $path, array $data) => $this->call($method, '/api/staff/teams/' . $path, server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode(['data' => ['type' => 'members', ...$data]]));

    $write('POST', '7/members', ['attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $pivot['create']]])->assertCreated()
        ->assertJsonPath('data.meta.pivot', $pivot['create']);
    $member = Team::findOrFail(7)->members()->sole();
    Team::findOrFail(12)->members()->attach($member, $pivot['create']);
    $write('PATCH', "12/members/{$member->id}", ['id' => (string) $member->id, 'attributes' => ['name' => 'Bea'], 'meta' => ['pivot' => $pivot['edit']]])->assertOk()
        ->assertJsonPath('data.meta.pivot', $pivot['edit']);
});

it('reads each team’s role for a member through nested agent tools as the nested API does', function (): void {
    $read = $this->case['pivot']['read'];
    $this->members->parentResource($this->teams->asParent()->relationship('members')->allowPivotAttributes([MembershipAttribute::Role]))->attributes([Attribute::make('name')])->api();
    Panel::make('staff')->resources([$this->members, $this->teams])->register();
    $member = Member::forceCreate(['name' => 'Ada']);
    $outsider = Member::forceCreate(['name' => 'Bea']);

    foreach ($read['links'] as $link) {
        Team::findOrFail($link['parent'])->members()->attach($member, $link['pivot']);
    }

    $tools = collect(ResourceTools::make(['members' => ['read', 'list']])->getTools('staff'))->keyBy(static fn (Tool $tool): string => $tool->name());
    $call = static fn (Tool $tool, array $arguments): array => json_decode((string) $tool->handle(new ToolRequest($arguments)), true, flags: JSON_THROW_ON_ERROR);
    $get = fn (string $path): array => $this->getJson("/api/staff/teams/{$path}", ['Accept' => JsonApi::MEDIA_TYPE])->json();

    expect(array_keys(new ObjectSchema($tools['members_read']->schema(new JsonSchemaTypeFactory))->toSchema()['properties']))->toBe(['team', 'key', 'fields'])
        ->and(new ObjectSchema($tools['members_list']->schema(new JsonSchemaTypeFactory))->toSchema()['properties']['team'])->toEqual(['type' => 'string', 'description' => 'The key of the team this member belongs to.']);

    // The same tools read under one team, then another, then the first again.
    foreach ([...$read['links'], $read['links'][0]] as $link) {
        $team = (string) $link['parent'];
        expect($call($tools['members_list'], ['team' => $team]))->toBe($get("{$team}/members"))
            ->and($call($tools['members_list'], ['team' => $team])['data'][0]['meta']['pivot'])->toBe($link['pivot'])
            ->and($call($tools['members_read'], ['team' => $team, 'key' => (string) $member->id, 'fields' => ['members' => []]]))->toBe($get("{$team}/members/{$member->id}?fields[members]="));
    }

    $this->teams->authorizeRecordUsing(static fn (Team $record): bool => $record->id !== $read['links'][1]['parent']);

    foreach ([['7', $outsider->id, '404'], ['99', $member->id, '404'], ['12', $member->id, '403']] as [$team, $key, $status]) {
        expect($call($tools['members_read'], ['team' => $team, 'key' => (string) $key]))->toBe($get("{$team}/members/{$key}"))
            ->and($get("{$team}/members/{$key}")['errors'][0]['status'])->toBe($status);
    }

    expect($call($tools['members_read'], ['team' => '7/', 'key' => (string) $member->id]))->toBe(['errors' => [['status' => '404', 'title' => 'Not Found']]])
        ->and($call($tools['members_list'], []))->toBe(['errors' => [['status' => '404', 'title' => 'Not Found']]])
        ->and($call($tools['members_list'], ['team' => 7]))->toBe(['errors' => [['status' => '400', 'title' => 'Bad Request']]]);

    // A page that verified its own team keeps it on the request, which a tool call under another team must not reuse.
    $this->teams->authorizeRecordUsing(static fn (): bool => true);
    request()->attributes->set('filament.parentRecords', [spl_object_id($this->members) => Team::findOrFail($read['links'][0]['parent'])]);
    $list = ResourceTools::make(['members' => ['list']])->getTools('staff')[0];
    expect($call($list, ['team' => (string) $read['links'][1]['parent']])['data'][0]['meta']['pivot'])->toBe($read['links'][1]['pivot']);
});

it('creates and edits a member’s role on one team through nested agent tools as the nested API does', function (): void {
    $pivot = $this->case['pivot'];
    $this->members->parentResource($this->teams->asParent()->relationship('members')->allowPivotAttributes([MembershipAttribute::Role]))->attributes([Attribute::make('name')])->actions([
        CreateAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
    ])->api(static fn (Api $api): Api => $api->create()->update());
    Panel::make('staff')->resources([$this->members, $this->teams])->register();
    $tools = static fn () => collect(ResourceTools::make(['members' => ['create', 'update']])->getTools('staff'))->keyBy(static fn (Tool $tool): string => $tool->name());
    $call = fn (string $tool, array $arguments): array => json_decode((string) $tools()[$tool]->handle(new ToolRequest($arguments)), true, flags: JSON_THROW_ON_ERROR);
    $write = fn (string $method, string $path, array $data): array => $this->call($method, '/api/staff/teams/' . $path, server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode(['data' => ['type' => 'members', ...$data]]))->json();
    $schema = new ObjectSchema($tools()['members_create']->schema(new JsonSchemaTypeFactory))->toSchema();

    expect(array_keys($schema['properties']))->toBe(['team', 'attributes', 'meta'])
        ->and($schema['required'])->toContain('team', 'attributes')
        ->and($schema['properties']['meta']['properties']['pivot']['properties']['role']['enum'])->toContain('manager', 'contributor', 'viewer')
        ->and(array_keys(new ObjectSchema($tools()['members_update']->schema(new JsonSchemaTypeFactory))->toSchema()['properties']))->toBe(['team', 'key', 'attributes', 'meta']);

    foreach ($pivot['invalid'] as $values) {
        expect($call('members_create', ['team' => '7', 'attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $values]]))
            ->toBe($write('POST', '7/members', ['attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $values]]));
    }

    expect($call('members_create', ['team' => '7', 'attributes' => ['name' => 'Ada', 'pivot' => $pivot['create']]])['errors'][0]['source']['pointer'])->toBe('/data/attributes/pivot');

    foreach ([['pivot' => 'manager'], ['pivot' => ['manager']], ['pivot' => $pivot['create'], 'role' => 'manager']] as $meta) {
        expect($call('members_create', ['team' => '7', 'attributes' => ['name' => 'Ada'], 'meta' => $meta]))->toEqual(['meta' => ['outcome' => 'rejected'], 'errors' => [['status' => '400', 'title' => 'Bad Request']]]);
    }

    expect($call('members_create', ['attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $pivot['create']]])['errors'][0]['status'])->toBe('404')
        ->and(Member::count())->toBe(0);

    $created = $call('members_create', ['team' => '7', 'attributes' => ['name' => 'Ada'], 'meta' => ['pivot' => $pivot['create']]]);
    $member = Team::findOrFail(7)->members()->sole();
    expect($created['meta']['outcome'])->toBe('success')
        ->and($created['data']['meta']['pivot'])->toBe($pivot['create']);
    Team::findOrFail(12)->members()->attach($member, $pivot['create']);
    $update = static fn (string $team, array $meta = [], string $name = 'Bea'): array => ['team' => $team, 'key' => (string) $member->id, 'attributes' => ['name' => $name], ...($meta === [] ? [] : ['meta' => $meta])];

    expect($call('members_update', $update('12', ['pivot' => $pivot['edit']]))['data']['meta']['pivot'])->toBe($pivot['edit'])
        ->and($call('members_update', $update('7', name: 'Cy'))['meta']['outcome'])->toBe('success')
        ->and(DB::table('member_team')->orderBy('team_id')->pluck('role', 'team_id')->all())->toBe([7 => $pivot['create']['role'], 12 => $pivot['edit']['role']]);

    $outsider = Member::forceCreate(['name' => 'Dee']);
    expect($call('members_update', [...$update('12'), 'key' => (string) $outsider->id]))->toBe($write('PATCH', "12/members/{$outsider->id}", ['id' => (string) $outsider->id, 'attributes' => ['name' => 'Bea']]));

    $this->actingAs(new GenericUser(['id' => 3]));
    expect($call('members_update', $update('7', ['pivot' => $pivot['edit']], 'Dee')))
        ->toBe($write('PATCH', "7/members/{$member->id}", ['id' => (string) $member->id, 'attributes' => ['name' => 'Dee'], 'meta' => ['pivot' => $pivot['edit']]]))
        ->and($call('members_update', $update('7', ['pivot' => $pivot['edit']], 'Dee'))['errors'][0])->toMatchArray(['detail' => 'Role locked.', 'source' => ['pointer' => '/data/meta/pivot/role']]);

    $this->teams->authorizeRecordUsing(static fn (Team $record): bool => $record->id !== 12);
    expect($call('members_update', $update('12', ['pivot' => $pivot['create']], 'Dee'))['errors'][0]['status'])->toBe('403')
        ->and($member->refresh()->name)->toBe('Cy')
        ->and(DB::table('member_team')->orderBy('team_id')->pluck('role', 'team_id')->all())->toBe([7 => $pivot['create']['role'], 12 => $pivot['edit']['role']]);
});

it('allows readable pivot attributes only on declared columns of a many-to-many relationship', function (): void {
    $register = static function (string $panel, string $relationship, array $attributes): void {
        $teams = Resource::make(Team::class);
        $members = Resource::make(Member::class)->parentResource($teams->asParent()->relationship($relationship)->allowPivotAttributes([MembershipAttribute::Role])->allowPivotAttributes($attributes));
        Panel::make($panel)->resources([$teams, $members])->register();
    };

    expect(static fn () => $register('reports', 'reports', [MembershipAttribute::Role]))->toThrow(LogicException::class, 'Pivot attributes require a many-to-many relationship.')
        ->and(static fn () => $register('guests', 'guests', [MembershipAttribute::Role]))->toThrow(LogicException::class, 'Declare a non-key pivot column [role] using `withPivot()`.')
        ->and(fn () => $this->teams->asParent()->allowPivotAttributes([MembershipAttribute::Role, MembershipAttribute::Role]))->toThrow(LogicException::class, 'Invalid or duplicate pivot attribute [role].')
        ->and(fn () => Panel::make('source')->resources([$this->teams, Resource::fromSource(DataSource::make('members')->records(static fn (Team $parentRecord): array => []))->parentResource($this->teams->asParent()->allowPivotAttributes([MembershipAttribute::Role]))])->register())->toThrow(LogicException::class, 'Pivot attributes require a many-to-many relationship.');

    // An empty list clears the attributes.
    $register('staff', 'reports', []);
});

it('only writes pivot values that the action allows on a many-to-many relationship', function (): void {
    $schema = [TextInput::make('name'), Select::fromPivotAttribute(MembershipAttribute::Role)];
    $this->members->parentResource($this->teams)->actions([
        CreateAction::make()
            ->schema($schema),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role]),
    ]);
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail(7)->members()->attach($member, ['role' => 'manager']);
    $attach = AttachAction::make()->relationship('members', 'name')
        ->authorizeOptionUsing(static fn (): bool => true)
        ->allowPivotAttributes([MembershipAttribute::Role]);
    $attach->schema([$attach->getRecordSelect(), Select::fromPivotAttribute(MembershipAttribute::Role)]);
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([$attach])]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    $url = $this->get('/admin/teams/12', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->withoutExceptionHandling();
    $actions = [
        'no allowed attributes' => fn () => $this->members->getAction('create')->forParent(7)->run(data: ['name' => 'Bea']),
        'attach' => fn () => $this->postJson($url, ['component' => 'headerActions.attach', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']]),
        'not related' => static fn () => CreateAction::make()->model(Member::class)->schema($schema)->run(data: ['name' => 'Bea']),
    ];

    foreach ($actions as $action) {
        expect($action)->toThrow(LogicException::class, 'Allow pivot attribute [pivot.role] on the action using `allowPivotAttributes()`.');
    }

    expect(fn () => $this->members->getAction('edit')->allowPivotAttributes([]))->toThrow(LogicException::class, 'Configure the pivot attributes on the action definition.');

    $create = CreateAction::make()->relationship(Team::findOrFail(7)->reports())->allowPivotAttributes([MembershipAttribute::Role]);
    expect(static fn () => $create->run(data: ['name' => 'Ada']))->toThrow(LogicException::class, 'many-to-many')
        ->and(static fn () => CreateAction::make()->model(Member::class)->allowPivotAttributes([MembershipAttribute::Role])->run(data: ['name' => 'Ada']))->toThrow(LogicException::class, 'many-to-many')
        ->and(Member::pluck('name')->all())->toBe(['Ada'])
        ->and(DB::table('member_team')->count())->toBe(1);
});

it('keeps a direct role out when its field is hidden or disabled', function (string $state): void {
    $schema = [TextInput::make('name'), Select::fromPivotAttribute(MembershipAttribute::Role)->{$state}()];
    $this->members->parentResource($this->teams)->actions([
        CreateAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->schema($schema),
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->schema($schema),
    ]);
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail(7)->members()->attach($member, ['role' => 'manager']);

    // Without the role, the attribute's `required` rule rejects the new link.
    expect(fn () => $this->members->getAction('create')->forParent(7)->run(data: ['name' => 'Bea', 'pivot.role' => 'manager']))->toThrow(ValidationException::class);
    $this->members->getAction('edit')->forParent(7)->run($member->id, ['name' => 'Cy', 'pivot.role' => 'contributor']);

    expect(Member::pluck('name')->all())->toBe(['Cy'])
        ->and(DB::table('member_team')->pluck('role')->all())->toBe(['manager']);
})->with(['hidden', 'disabled']);

it('keeps a concurrent role change and reports a conflicting one when editing a member', function (): void {
    $this->members->parentResource($this->teams)->actions([
        EditAction::make()
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->schema([TextInput::make('name')->required(), Select::fromPivotAttribute(MembershipAttribute::Role)]),
    ]);
    $member = Member::forceCreate(['name' => 'Ada']);
    Team::findOrFail(7)->members()->attach($member, ['role' => 'manager']);
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([$this->members->getAction('edit')->subject($member)])]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    $url = $this->get('/admin/teams/7', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $open = fn (): string => $this->postJson($url, ['component' => 'headerActions.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertOk()
        ->json('result.schema.0.props.editBaseline');
    $save = fn (string $baseline, array $state) => $this->postJson($url, ['component' => 'headerActions.edit', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [], 'editBaseline' => $baseline,
    ]]])->assertOk();

    // Another editor changes the role after the form opens. Renaming the member keeps their role, as with a record attribute.
    $baseline = $open();
    DB::table('member_team')->update(['role' => 'contributor']);
    $save($baseline, ['name' => 'Bea', 'pivot.role' => 'manager'])->assertJsonPath('result.completion.close', true);
    expect($member->refresh()->name)->toBe('Bea')
        ->and(DB::table('member_team')->pluck('role')->all())->toBe(['contributor']);

    $baseline = $open();
    DB::table('member_team')->update(['role' => 'viewer']);
    $save($baseline, ['name' => 'Cy', 'pivot.role' => 'manager'])->assertJsonPath('result.conflict.fields.0.path', 'pivot.role')
        ->assertJsonMissingPath('result.completion');
    expect($member->refresh()->name)->toBe('Bea')
        ->and(DB::table('member_team')->pluck('role')->all())->toBe(['viewer']);
});
