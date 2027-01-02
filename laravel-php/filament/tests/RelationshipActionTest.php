<?php

namespace Filament\Tests\RelationshipAction;

use Filament\Actions\ActionFailed;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DissociateAction;
use Filament\Attribute;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Http\JsonApi;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Filament\Subject\SubjectScope;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;

class Team extends Model
{
    public $timestamps = false;

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class)->withPivot('id', 'role');
    }

    public function reviewers(): BelongsToMany
    {
        return $this->members()->using(Membership::class)->withPivot('status')->withPivotValue('role', 'reviewer');
    }

    public function editors(): BelongsToMany
    {
        return $this->members()->wherePivot('role', 'editor');
    }

    public function writers(): BelongsToMany
    {
        return $this->members()->where('member_team.role', 'writer');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Member::class);
    }
}

class Member extends Model
{
    public $timestamps = false;
}

enum MembershipStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
}

class Membership extends Pivot
{
    protected $casts = ['status' => MembershipStatus::class];
}

enum MembershipAttribute: string implements HasAttribute
{
    case Role = 'role';
    case Status = 'status';

    public function getAttribute(): Attribute
    {
        if ($this === self::Status) {
            return Attribute::make($this);
        }

        return Attribute::make($this)
            ->rules(['required', 'string'])
            ->options(['manager' => 'Manager', 'contributor' => 'Contributor'])
            ->authorizeView(static fn (GenericUser $user): Response => $user->id === 2 ? Response::deny() : Response::allow())
            ->authorizeUpdate(static fn (GenericUser $user, ?Team $record): Response => $user->id === 3 && $record?->id === 1 ? Response::deny('Role locked.') : Response::allow());
    }
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/relationship-actions.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table teams (id integer primary key)');
    DB::statement('create table members (id integer primary key, name text, active boolean, allowed boolean, team_id integer)');
    DB::statement('create table member_team (id integer primary key, member_id integer, team_id integer, role text, status text)');
    DB::table('teams')->insert([['id' => 1], ['id' => 2]]);
    DB::table('members')->insert($this->case['members']);
    Team::findOrFail(1)->members()->attach($this->case['linked']);
    $this->teams = Resource::make(Team::class);
    $this->canLink = static fn (Team $subject, $ownerRecord, Member $record): bool => $subject === $ownerRecord && $subject->id === 1 && $record->allowed;
    $this->attach = AttachAction::make()->relationship('members', 'name')->authorizeOptionUsing($this->canLink)
        ->recordSelectOptionsQuery(static fn (Builder $query): Builder => $query->where('active', true))
        ->multiple()->preloadRecordSelect()->recordSelect(fn (Select $select): Select => $select->optionsLimit($this->case['limit']));
});

it('validates the role for every attachment and keeps it scoped to the team', function (): void {
    $pivot = $this->case['pivot'];
    $attach = $this->attach->allowPivotAttributes([MembershipAttribute::Role])
        ->authorizeOptionUsing(static fn (Member $record): bool => (bool) $record->allowed);
    $attach->schema([$attach->getRecordSelect(), Select::fromAttribute(MembershipAttribute::Role)])->api();
    $this->teams->actions([$attach])->api();
    Panel::make('admin')->resources([$this->teams])->pages([])->register();
    $action = $this->teams->getAction('attach');

    foreach ($pivot['invalid'] as $input) {
        expect(static fn () => $action->run(1, $input))->toThrow(ValidationException::class);
    }

    $headers = ['Accept' => JsonApi::MEDIA_TYPE, 'Content-Type' => JsonApi::MEDIA_TYPE];
    $this->postJson('/api/admin/teams/1/actions/attach', ['meta' => ['input' => $pivot['invalid'][0]]], $headers)
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/meta/input/role');
    $this->postJson('/api/admin/teams/1/actions/attach', ['meta' => ['input' => $pivot['firstTeam']]], $headers)->assertOk();
    $action->run(2, $pivot['secondTeam']);

    expect(DB::table('member_team')->where('member_id', 4)->orderBy('team_id')->pluck('role')->all())->toBe(['manager', 'contributor'])
        ->and(DB::table('member_team')->where('member_id', 5)->value('role'))->toBe('manager')
        ->and(DB::table('member_team')->where('member_id', 1)->value('role'))->toBeNull();
});

it('rejects a forged role in the modal and API without adding any links', function (int $userId): void {
    $this->actingAs(new GenericUser(['id' => $userId]));
    $attach = $this->attach->allowPivotAttributes([MembershipAttribute::Role]);
    $attach->schema([$attach->getRecordSelect(), Select::fromAttribute(MembershipAttribute::Role)])->api();
    $this->teams->actions([$attach])->api();
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([$this->teams->getAction('attach')])]);
    Panel::make('admin')->resources([$this->teams])->register();

    $headers = ['Accept' => JsonApi::MEDIA_TYPE, 'Content-Type' => JsonApi::MEDIA_TYPE];
    $this->postJson('/api/admin/teams/1/actions/attach', ['meta' => ['input' => $this->case['pivot']['firstTeam']]], $headers)
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/meta/input/role');

    $url = $this->get('/admin/teams/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'headerActions.attach', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.0.schema.1.' . ($userId === 2 ? 'hidden' : 'props.disabled'), true);
    $this->postJson($url, ['component' => 'headerActions.attach', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => $this->case['pivot']['firstTeam'], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonStructure(['result' => ['errors' => ['role']]]);
    expect(DB::table('member_team')->count())->toBe(1);
})->with(['cannot view' => 2, 'cannot update' => 3]);

it('rechecks pivot access after `before()` even when the caller can attach', function (int $userId): void {
    $action = $this->teams->actions([$this->attach->allowPivotAttributes([MembershipAttribute::Role])])->getAction('attach')
        ->before(fn () => $this->actingAs(new GenericUser(['id' => $userId])));

    expect(fn () => $action->run(1, $this->case['pivot']['firstTeam']))->toThrow(ValidationException::class)
        ->and(DB::table('member_team')->count())->toBe(1);
})->with(['cannot view' => 2, 'cannot update' => 3]);

it('checks every choice before attaching and preserves existing members', function (bool $standalone): void {
    $attach = $standalone
        ? $this->attach->record(Team::findOrFail(1))
        : $this->teams->actions([$this->attach])->getAction('attach');
    $member = Member::findOrFail($this->case['visibleButForbidden']);
    expect(Resource::make(Member::class)->canView($member))->toBeTrue();

    foreach ($this->case['invalid'] as $keys) {
        expect(static fn () => $attach->run(1, ['recordId' => $keys]))->toThrow(ValidationException::class);
    }
    expect(DB::table('member_team')->pluck('member_id')->all())->toBe([1])
        ->and($attach->run(1, ['recordId' => $this->case['valid']]))->toBeTrue()
        ->and(DB::table('member_team')->pluck('member_id')->all())->toBe([1, 4, 5]);
})->with([true, false]);

it('rechecks permission after `before()` and rolls back custom writes as a batch', function (): void {
    $attach = $this->teams->actions([$this->attach->allowPivotAttributes([MembershipAttribute::Role])])->getAction('attach')
        ->before(static fn () => Member::whereKey(5)->update(['allowed' => false]))
        ->using(static function (Team $ownerRecord, Team $subject, Member $record, BelongsToMany $relationship, array $data): bool {
            $relationship->attach($record, ['role' => $data['role']]);

            return $ownerRecord === $subject && $ownerRecord->id === 1 && $record->id !== 5;
        });

    $input = $this->case['pivot']['firstTeam'];
    expect(static fn () => $attach->run(1, $input))->toThrow(ValidationException::class)
        ->and(Member::findOrFail(5)->allowed)->toBeTruthy()
        ->and(static fn () => $attach->before(null)->run(1, $input))->toThrow(ActionFailed::class)
        ->and(DB::table('member_team')->count())->toBe(1)
        ->and($attach->run(1, ['recordId' => ['4'], 'role' => 'manager', 'team_id' => 2]))->toBeTrue()
        ->and(DB::table('member_team')->where('member_id', 4)->where('team_id', 1)->value('role'))->toBe('manager');
});

it('preloads only permitted options and rechecks them when submitting the modal', function (): void {
    $this->teams->actions([$this->attach->preloadRecordSelect(false)->multiple(false)
        ->recordSelectOptionsQuery(static fn (Builder $query) => $query->from('members as candidates')->where('active', true)->distinct()->limit(3))]);
    $attach = $this->teams->getAction('attach')->preloadRecordSelect()->multiple(static fn (Get $get): bool => (bool) $get('batch'));
    $attach->schema([Toggle::make('batch'), $attach->getRecordSelect()])
        ->modal(static fn (Modal $modal): Modal => $modal->heading('Add members'))
        ->color('success');
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([$attach])]);
    Panel::make('admin')->resources([$this->teams])->register();
    $url = $this->get('/admin/teams/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $open = ['component' => 'headerActions.attach', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $this->postJson($url, $open)->assertOk()->assertSee('attachAnother')->assertJsonMissingPath('result.schema.1.schema.0.props.color');

    foreach ($this->case['pages'] as $index => $keys) {
        $response = $this->postJson($url, ['component' => 'headerActions.attach', 'method' => 'readSurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form.recordId', 'method' => 'optionsPage', 'state' => ['batch' => true, 'recordId' => []], 'arguments' => ['page' => $index + 1, 'search' => $index ? $this->case['search'] : null],
        ]]]);
        expect(array_column($response->assertOk()->json('result.result.options'), 'value'))->toBe($keys);
    }
    $submit = ['component' => 'headerActions.attach', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['batch' => true, 'recordId' => $this->case['valid']], 'arguments' => ['another' => true],
    ]]];
    Member::whereKey(5)->update(['allowed' => false]);
    $this->postJson($url, $submit)->assertOk()->assertJsonStructure(['result' => ['errors' => ['recordId']]]);
    expect(DB::table('member_team')->count())->toBe(1);
    Member::whereKey(5)->update(['allowed' => true]);
    $this->postJson($url, $submit)->assertOk()->assertJsonMissingPath('result.errors');
    expect(DB::table('member_team')->count())->toBe(3);
});

it('uses the current locale for a registered picker and stale membership', function (): void {
    $this->teams->actions([
        $this->attach,
        DetachAction::make()->relationship('members', 'name')->authorizeOptionUsing($this->canLink),
    ]);
    $attach = $this->teams->getAction('attach');
    $detach = $this->teams->getAction('detach');
    $this->teams->pages(['view' => Page::route('/{record}')->headerActions([$attach, $detach])]);
    Panel::make('admin')->resources([$this->teams])->register();

    app()->setLocale('ar');
    $page = $this->get('/admin/teams/1', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['label' => 'إرفاق'])->assertJsonFragment(['heading' => 'فصل Member']);
    $open = ['component' => 'headerActions.attach', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $this->postJson($page->json('props.page.methodsUrl'), $open)->assertOk()
        ->assertJsonFragment(['label' => 'إرفاق وبدء إرفاق المزيد'])->assertJsonFragment(['label' => 'سجل']);
    expect(static fn () => $detach->run(1, ['recordId' => '5']))->toThrow(ValidationException::class, 'لم يعد هذا السجل مرتبطًا.');
    app()->setLocale('en');
    $page = $this->get('/admin/teams/1', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.headerActions.0.surfaces.modal.props.heading', $this->case['heading'])
        ->assertJsonPath('props.page.headerActions.0.surfaces.modal.props.submitActionLabel', $this->case['submit']);
    $this->postJson($page->json('props.page.methodsUrl'), $open)->assertOk()
        ->assertJsonPath('result.schema.0.type', 'form')
        ->assertJsonPath('result.schema.0.schema.0.type', 'select')
        ->assertJsonPath('result.schema.0.schema.0.key', 'form.recordId')
        ->assertJsonPath('result.schema.0.schema.0.props.label', $this->case['field'])
        ->assertJsonPath('result.schema.0.schema.0.props.hiddenLabel', true)
        ->assertJsonPath('result.schema.0.schema.0.props.required', true)
        ->assertJsonPath('result.schema.0.schema.0.props.multiple', true)
        ->assertJsonPath('result.schema.0.schema.0.props.searchable', true)
        ->assertJsonPath('result.schema.0.schema.0.props.searchesPages', true)
        ->assertJsonPath('result.schema.1.schema.0.props.modalLabel', 'submit')
        ->assertJsonPath('result.schema.1.schema.0.props.color', $this->case['submitColor'])
        ->assertJsonPath('result.schema.1.schema.1.props.label', $this->case['another'])
        ->assertJsonMissingPath('result.schema.1.schema.1.hidden');
    expect(static fn () => $detach->run(1, ['recordId' => '5']))->toThrow(ValidationException::class, $this->case['stale']);
});

it('checks the same permissions for a registered API action', function (): void {
    $this->attach->api()->multiple(static fn (Get $get): bool => (bool) $get('batch'))
        ->recordSelectOptionsQuery(static fn (Builder $query) => $query->leftJoin('member_team', 'member_team.member_id', 'members.id')->distinct());
    $attach = $this->teams->actions([$this->attach->schema([Toggle::make('batch'), $this->attach->getRecordSelect()])])->getAction('attach');
    $attach->prepareRecordAction();
    $context = app(Context::class, ['request' => request()]);
    expect(static fn () => $attach->runForApi($context, 1, ['batch' => true, 'recordId' => ['2']], null))->toThrow(ValidationException::class)
        ->and($attach->runForApi($context, 1, ['batch' => true, 'recordId' => ['5']], null))->toBeTrue()
        ->and(DB::table('member_team')->pluck('member_id')->all())->toBe([1, 5]);
});

it('returns the stale membership error if a link disappears after API validation', function (): void {
    $this->teams->api()->actions([
        DetachAction::make()->relationship('members', 'name')->authorizeOptionUsing($this->canLink)->api()
            ->before(static fn (Team $ownerRecord) => $ownerRecord->members()->detach(1)),
    ]);
    Panel::make('admin')->resources([$this->teams])->pages([])->register();
    $this->postJson('/api/admin/teams/1/actions/detach', ['meta' => ['input' => ['recordId' => '1']]], [
        'Accept' => JsonApi::MEDIA_TYPE, 'Content-Type' => JsonApi::MEDIA_TYPE,
    ])->assertUnprocessable()->assertJsonPath('errors.0.detail', $this->case['stale'])
        ->assertJsonPath('errors.0.source.pointer', '/meta/input/recordId');
    expect(DB::table('member_team')->count())->toBe(1);
});

it('requires permission to edit the parent before validating API input that could reveal membership', function (string $method): void {
    $this->teams->{$method}(static fn (): bool => false);
    $detach = $this->teams->actions([
        DetachAction::make()->relationship('members', 'name')->authorizeOptionUsing($this->canLink)->api(),
    ])->getAction('detach');
    $detach->prepareRecordAction();
    $context = app(Context::class, ['request' => request()]);

    foreach (['4', '1'] as $key) {
        expect(static fn () => $detach->runForApi($context, 1, ['recordId' => $key], null))->toThrow(AuthorizationException::class);
    }

    expect($detach->isAuthorized($context->withSubjectScope(new SubjectScope(Team::class, Team::findOrFail(1)))))->toBeFalse();
})->with(['authorizeRecordUsing', 'authorizeEditUsing']);

it('checks the parent resource scope before opening a relationship picker on a query table', function (): void {
    $this->teams->modifyQueryUsing(static fn (Builder $query) => $query->whereKey(2))->actions([
        DetachAction::make()->relationship('members', 'name')->authorizeOptionUsing($this->canLink),
    ]);
    Panel::make('admin')->resources([$this->teams])->pages([
        \Filament\Page::make('overview')->content([Table::make()->query(Team::query())->columns([TextColumn::make('id')])
            ->recordActions([$this->teams->getAction('detach')])]),
    ])->register();
    $target = ['component' => 'table.recordActions-31.detach', 'table' => ['component' => 'table', 'key' => '1']];
    $this->postJson('/admin/overview', [...$target, 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertNotFound();
    $this->postJson('/admin/overview', [...$target, 'method' => 'readSurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form.recordId', 'method' => 'optionsPage', 'state' => ['recordId' => null], 'arguments' => ['page' => 1, 'search' => 'Ada'],
    ]]])->assertNotFound();
});

it('shows the failure message for an attach the database refuses in debug mode', function (): void {
    config(['app.debug' => true]);
    Exceptions::fake();
    DB::statement("create trigger refuse_member before insert on member_team when new.member_id = 5 begin select raise(abort, 'refused'); end");
    $attach = $this->teams->actions([$this->attach])->getAction('attach');

    expect(fn () => $attach->run(1, ['recordId' => $this->case['valid']]))->toThrow(ActionFailed::class)
        ->and(DB::table('member_team')->count())->toBe(1);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(QueryException::class);
});

it('rolls back an attach when the pivot defaults do not establish the scoped link', function (string $relationship): void {
    $attach = $this->teams->actions([
        AttachAction::make()->relationship($relationship, 'name')->authorizeOptionUsing($this->canLink),
    ])->getAction('attach');
    expect(static fn () => $attach->run(1, ['recordId' => '1']))->toThrow(ActionFailed::class)
        ->and(DB::table('member_team')->count())->toBe(1);
})->with(['editors', 'writers']);

it('detaches only the link selected by a relationship `where()` constraint', function (): void {
    Team::findOrFail(1)->members()->attach(1, ['role' => 'writer']);
    $detach = $this->teams->actions([
        DetachAction::make()->relationship('writers', 'name')->authorizeOptionUsing($this->canLink),
    ])->getAction('detach');

    expect($detach->run(1, ['recordId' => '1']))->toBeTrue()
        ->and(DB::table('member_team')->pluck('role')->all())->toBe([null]);
});

it('honors a custom pivot veto and detaches only a scoped membership', function (): void {
    Membership::saving(static fn (Membership $pivot): bool => $pivot->member_id !== 5);
    $this->teams->actions([
        AttachAction::make()->relationship('reviewers', 'name')->authorizeOptionUsing($this->canLink)->multiple()->allowPivotAttributes([MembershipAttribute::Status]),
        DetachAction::make()->relationship('reviewers', 'name')->authorizeOptionUsing($this->canLink),
    ]);
    $attach = $this->teams->getAction('attach');
    expect(static fn () => $attach->run(1, ['recordId' => ['1'], 'status' => 'unknown']))->toThrow(ValidationException::class)
        ->and(static fn () => $attach->run(1, ['recordId' => ['1', '5']]))->toThrow(ActionFailed::class)
        ->and(DB::table('member_team')->count())->toBe(1)
        ->and($attach->run(1, ['recordId' => ['1'], 'status' => 'pending']))->toBeTrue()
        ->and(DB::table('member_team')->where('role', 'reviewer')->value('status'))->toBe('pending')
        ->and(DB::table('member_team')->count())->toBe(2)
        ->and($this->teams->getAction('detach')->run(1, ['recordId' => '1']))->toBeTrue()
        ->and(DB::table('member_team')->pluck('role')->all())->toBe([null]);
});

it('detaches only the chosen duplicate and checks unlink permission independently', function (): void {
    $this->teams->actions([
        $this->attach->multiple(false)->allowDuplicates(),
        DetachAction::make()->relationship('members', 'name')->authorizeOptionUsing(static fn (Member $record): bool => $record->id === 1)->allowDuplicates(),
    ]);
    $this->teams->getAction('attach')->run(1, ['recordId' => '1']);
    Team::findOrFail(2)->members()->attach(1);
    Team::findOrFail(1)->members()->attach(4);
    $detach = $this->teams->getAction('detach');
    $context = app(Context::class, ['request' => request()])->withSubjectScope(new SubjectScope(Team::class, Team::findOrFail(1)));
    $options = $detach->getRecordSelect()->getOptionsPageFromRelationship($context, 'Ada', 1, 5)->options;
    expect(collect($options)->map->getLabel()->all())->toBe(['Ada #1', 'Ada #2'])
        ->and($detach->getRecordSelect()->resolveOptions($context, ['bad-id']))->toBe([]);
    expect(static fn () => $detach->run(1, ['recordId' => '4']))->toThrow(ValidationException::class)
        ->and(static fn () => $detach->run(1, ['recordId' => 'bad-id']))->toThrow(ValidationException::class, $this->case['stale'])
        ->and(static fn () => $detach->run(1, ['recordId' => '3']))->toThrow(ValidationException::class)
        ->and($detach->run(1, ['recordId' => '2']))->toBeTrue()
        ->and(static fn () => $detach->run(1, ['recordId' => '2']))->toThrow(ValidationException::class, $this->case['stale'])
        ->and(DB::table('member_team')->pluck('id')->all())->toBe([1, 3, 4])
        ->and(Member::count())->toBe(5);
});

it('rolls back a vetoed batch, moves a report and rejects dissociation from its former team', function (): void {
    Member::whereKey(4)->update(['team_id' => 2]);
    Member::saving(static fn (Member $record): bool => $record->id !== 5);
    $this->teams->actions([
        AssociateAction::make()->relationship('reports', 'name')->authorizeOptionUsing($this->canLink)->multiple(),
        DissociateAction::make()->relationship('reports', 'name'),
    ]);
    $associate = $this->teams->getAction('associate');
    $dissociate = $this->teams->getAction('dissociate');
    expect(static fn () => $associate->run(1, ['recordId' => ['4', '5']]))->toThrow(ActionFailed::class)
        ->and(Member::findOrFail(4)->team_id)->toBe(2)
        ->and($associate->run(1, ['recordId' => ['4']]))->toBeTrue()
        ->and(static fn () => $dissociate->run(2, ['recordId' => '4']))->toThrow(ValidationException::class)
        ->and(Member::findOrFail(4)->team_id)->toBe(1)
        ->and($dissociate->run(1, ['recordId' => '4']))->toBeTrue()
        ->and(Member::findOrFail(4)->team_id)->toBeNull();
});

it('keeps a restriction set through `recordSelect()` and reports the parent edit policy', function (): void {
    $this->teams->actions([
        AttachAction::make()->relationship('members', 'name')
            ->recordSelect(fn (Select $select): Select => $select->authorizeOptionUsing($this->canLink))->api(),
        DetachAction::make()->relationship('members', 'name')->api(),
    ])->authorizeEditUsing(static fn (Team $record): bool => $record->id === 1)->api();
    $panel = Panel::make('admin')->resources([$this->teams]);
    $panel->register();
    $attach = $this->teams->getAction('attach');

    expect(fn () => $attach->run(1, ['recordId' => (string) $this->case['visibleButForbidden']]))->toThrow(ValidationException::class);
    $attach->run(1, ['recordId' => '4']);
    $this->teams->getAction('detach')->run(1, ['recordId' => (string) $this->case['linked']]);
    expect(Team::findOrFail(1)->members()->pluck('members.id')->all())->toBe([4]);

    $actions = $panel->inspect()->toArray()['resources']['teams']['actions'];
    expect($actions['attach']['api']['policy'])->toBe(['state' => 'dynamic', 'source' => 'authorizeEditUsing() callback and authorizeOptionUsing() callback'])
        ->and($actions['detach']['api']['policy'])->toBe(['state' => 'dynamic', 'source' => 'authorizeEditUsing() callback']);
});
