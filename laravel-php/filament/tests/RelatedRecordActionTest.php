<?php

namespace Filament\Tests\RelatedRecords;

use Filament\Actions\ActionFailed;
use Filament\Actions\Approval;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Agents\ResourceTools;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Http\JsonApi;
use Filament\Models\Contracts\HasTenants;
use Filament\Page as CustomPage;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Team extends Model
{
    public $timestamps = false;

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Member::class);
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
    DB::statement('create table member_team (team_id integer, member_id integer references members(id) on delete cascade)');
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

it('refuses agent write tools for an action that requires a parent', function (): void {
    $this->members->parentResource($this->teams)->attributes([Attribute::make('name')])->actions([CreateAction::make()]);
    Panel::make('admin')->resources([$this->teams, $this->members])->register();
    ResourceTools::make(['members' => ['list', 'create']])->getTools('admin');
})->throws(LogicException::class, "The [create] agent tool on [members] can't run an action that belongs to a parent resource.");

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
            ->mutateDataUsing(static fn (array $data) => ['name' => strtoupper($data['name']), 'team_id' => 12])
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
            ->after(static function (Team $ownerRecord, Member $record): void {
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
    ])->api(static fn (Api $api) => $api->create()->update()->delete());
    Panel::make('staff')->resources([$this->members, $this->teams])->register();
    $write = fn (string $method, string $path, array $data) => $this->call($method, '/api/staff/' . $path, server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode(['data' => ['type' => 'members', ...$data]]));
    $create = ['attributes' => $this->case['create']];
    $write('POST', 'members', $create)->assertMethodNotAllowed();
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
    ])->api(static fn (Api $api) => $api->create());
    Panel::make('staff')->resources([$this->teams, $this->members])->register();
    $this->call('POST', '/api/staff/teams/7/members', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode([
        'data' => ['type' => 'members', 'attributes' => $this->case['create']], 'meta' => ['requestId' => 'new-member'],
    ]))->assertCreated();
    $this->get('/api/staff/teams/7/members/actions/create/results/new-member')->assertOk()->assertJsonPath('meta.outcome', 'success');
    $this->get('/api/staff/teams/12/members/actions/create/results/new-member')->assertNotFound();
    $this->get('/api/staff/members/actions/create/results/new-member')->assertNotFound();
});
