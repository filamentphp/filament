<?php

use Filament\Actions\Action;
use Filament\Expression;
use Filament\Facades\FilamentRealtime;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\DataSource;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;

class LiveProject extends Model
{
    protected $guarded = [];

    public $timestamps = false;
}

class ProjectBroadcaster extends NullBroadcaster
{
    public array $messages = [];

    public bool $offline = false;

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        if ($this->offline) {
            throw new RuntimeException('Offline');
        }

        $this->messages[] = [$channels, $event, $payload];
    }

    public function validAuthenticationResponse($request, $result): array
    {
        return ['auth' => $request->socket_id . ':' . $request->channel_name];
    }
}

beforeEach(function (): void {
    $connection = ['driver' => 'sqlite', 'database' => ':memory:'];
    config(['database.default' => 'testing', 'database.connections.testing' => $connection, 'database.connections.other' => $connection]);
    Schema::create('live_projects', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->boolean('completed')->default(false);
    });
    app()->instance(Broadcaster::class, $this->broadcaster = new ProjectBroadcaster);
    FilamentRealtime::observe(LiveProject::class);
});

it('signals only after the outer commit on the writing connection, including manual updates', function (): void {
    FilamentRealtime::observe(LiveProject::class);
    DB::beginTransaction();
    $project = LiveProject::create(['name' => 'Original']);
    DB::transaction(static fn () => $project->update(['name' => 'Committed']));
    DB::beginTransaction();
    $project->delete();
    DB::rollBack();
    DB::connection('other')->beginTransaction();
    LiveProject::query()->update(['name' => 'Bulk']);
    FilamentRealtime::broadcastChange($project);
    DB::connection('other')->commit();
    expect($this->broadcaster->messages)->toBe([]);
    DB::commit();

    $project = LiveProject::firstOrFail();
    $project->save();
    $project->updateQuietly(['name' => 'Quiet']);
    DB::beginTransaction();
    DB::transaction(static fn () => $project->update(['name' => 'Rolled back']));
    FilamentRealtime::broadcastChange($project);
    DB::rollBack();
    expect($this->broadcaster->messages)->toHaveCount(3);
    $project->delete();
    $channel = $this->broadcaster->messages[0][0][0];
    expect($channel)->toStartWith('private-')
        ->and($this->broadcaster->messages)->toBe(array_fill(0, 4, [[$channel], 'filament.subject.changed', []]));
});

it('signals both lists after commit and rechecks access on reconnect and refresh', function (): void {
    $access = (object) ['allowed' => true];
    $projects = Resource::make(LiveProject::class)->authorizeResourceUsing(static fn (): bool => $access->allowed)
        ->table(Table::make()->columns([TextColumn::make('name')->sortable()])->defaultSort('name')->paginated([1])->realtime())
        ->lists([
            'pending' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('completed', false)),
            'completed' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('completed', true)),
        ]);
    Panel::make('admin')->resources([$projects])->pages([Page::make('projects')->content([
        $projects->getTableForList('pending')->key('pending'), $projects->getTableForList('completed')->key('completed'),
    ])])->register();

    LiveProject::insert([['name' => 'Ash'], ['name' => 'Oak']]);
    $reader = new GenericUser(['id' => 1]);
    $this->actingAs($reader);
    $nodes = $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.total', 2)->assertJsonPath('props.page.schema.1.props.total', 0)->json('props.page.schema');
    $channel = $nodes[0]['realtime']['channel'];
    expect($nodes[1]['realtime']['channel'])->toBe($channel);
    $this->actingAs(new GenericUser(['id' => 2]));
    DB::beginTransaction();
    LiveProject::create(['name' => 'Discarded']);
    DB::rollBack();
    DB::beginTransaction();
    $project = LiveProject::where('name', 'Oak')->firstOrFail();
    $project->update(['completed' => true]);
    expect($this->broadcaster->messages)->toBeEmpty();
    DB::commit();
    $this->actingAs($reader);

    foreach ($nodes as $index => $node) {
        $this->postJson('/admin/projects', ['component' => $node['key'], 'method' => 'filament:refreshSubject', 'arguments' => ['scope' => $node['realtime']['scope']]])
            ->assertOk()->assertJsonPath('result.props.total', 1)->assertJsonPath('result.props.records.0.cells.0.props.state', $index ? 'Oak' : 'Ash');
    }
    $new = LiveProject::create(['name' => 'Alder']);
    $new->delete();
    expect($this->broadcaster->messages)->toHaveCount(3);

    foreach ($this->broadcaster->messages as [$channels, $event, $payload]) {
        expect($channels)->toContain($channel)->and($event)->toBe('filament.subject.changed')->and($payload)->toBeEmpty();
    }

    $request = ['component' => 'pending', 'arguments' => ['scope' => $nodes[0]['realtime']['scope'], 'socketId' => '12.34']];
    $this->postJson('/admin/projects', [...$request, 'method' => 'filament:authorizeRealtime'])->assertOk();
    $access->allowed = false;

    foreach (['filament:authorizeRealtime', 'filament:refreshSubject', 'getRecords'] as $method) {
        $this->postJson('/admin/projects', [...$request, 'method' => $method])->assertForbidden();
    }
});

it('rechecks a protected form on subscription, refresh and reconnect', function (): void {
    $project = LiveProject::create(['name' => 'Original']);
    $access = (object) ['allowed' => true];
    Panel::make('admin')->pages([Page::make('projects')->content([
        Form::make('project')->subject(static fn (): LiveProject => $project->fresh())
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => $access->allowed))
            ->protectAgainstConflicts()->realtime()->schema([TextInput::make('name')]),
    ])])->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $props = $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.realtime')->json('props.page.schema.0.props');
    $join = ['component' => 'project', 'method' => 'filament:authorizeForm', 'arguments' => ['scope' => $props['realtime']['scope'], 'socketId' => '12.34']];
    $this->postJson('/admin/projects', $join)->assertOk()->assertJsonPath('result.auth', '12.34:' . $props['realtime']['channel']);
    $project->update(['name' => 'Current']);
    $read = [...$join, 'method' => 'filament:refreshForm', 'state' => $props['state'], 'editBaseline' => $props['editBaseline']];
    $this->postJson('/admin/projects', $read)->assertOk()->assertJsonPath('state.name', 'Current');
    $this->actingAs(new GenericUser(['id' => 2]))->postJson('/admin/projects', $read)->assertNotFound();
    $this->actingAs(new GenericUser(['id' => 1]));
    $access->allowed = false;
    $this->postJson('/admin/projects', $join)->assertForbidden();
    $this->postJson('/admin/projects', $read)->assertForbidden();
});

it('distinguishes records with the same ID in separately prefixed tables', function (): void {
    $project = LiveProject::create(['name' => 'Original']);
    DB::connection()->setTablePrefix('customer_');
    Schema::create('live_projects', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    $other = LiveProject::create(['name' => 'Other']);

    expect($other->getKey())->toBe($project->getKey())
        ->and($this->broadcaster->messages[1][0])->not->toBe($this->broadcaster->messages[0][0]);
});

it('does not guess the writing connection for a subject key', function (): void {
    DB::beginTransaction();
    DB::connection('other')->beginTransaction();
    expect(static fn () => FilamentRealtime::broadcastChange('shipments.7'))->toThrow(LogicException::class, 'Multiple connections');
    DB::connection('other')->commit();
    DB::transaction(static fn () => FilamentRealtime::broadcastChange('shipments.7'));
    DB::rollBack();

    expect($this->broadcaster->messages)->toBeEmpty();
});

it('refreshes a service subject by key and stops when its identity changes', function (): void {
    $shipment = (object) ['id' => 7, 'status' => 'In transit'];
    Panel::make('admin')->pages([Page::make('shipment')->content([
        Text::make(static fn (object $subject): string => $subject->status)
            ->key('status')
            ->subject(static fn (): object => $shipment)
            ->subjectKey('unused')
            ->subjectKey(static fn (object $subject): string => "shipments.{$subject->id}")
            ->realtime(),
    ])])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $subscription = $this->get('/admin/shipment', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.realtime');
    $channel = $subscription['channel'];
    expect($channel)->not->toContain('shipments.7');

    DB::beginTransaction();
    FilamentRealtime::broadcastChange('shipments.8');
    DB::rollBack();
    $shipment->status = 'Delivered';
    DB::transaction(static fn () => FilamentRealtime::broadcastChange('shipments.7'));
    expect($this->broadcaster->messages)->toBe([[[$channel], 'filament.subject.changed', []]]);

    $read = ['component' => 'status', 'method' => 'filament:refreshSubject', 'arguments' => ['scope' => $subscription['scope']]];
    $this->postJson('/admin/shipment', $read)->assertOk()->assertJsonPath('result.props.content', 'Delivered');
    $shipment->id = 8;
    $this->postJson('/admin/shipment', $read)->assertNotFound();
    expect(static fn () => FilamentRealtime::broadcastChange(' '))->toThrow(LogicException::class);
});

it('uses the explicit `subjectKey()` instead of model events until cleared', function (): void {
    FilamentRealtime::scopeUsing(static fn (): never => throw new LogicException('Cleared scope ran'))->scopeUsing(null);
    $project = LiveProject::create(['name' => 'Original']);
    FilamentRealtime::broadcastChange('projects.featured');
    $summary = Text::make('Summary')->subject($project)->realtime()
        ->subjectKey(static fn (): never => throw new LogicException('Replaced key ran'))
        ->subjectKey('projects.featured');

    Panel::make('admin')->pages([Page::make('projects')->content([
        $summary->key('featured'),
        (clone $summary)->key('record')->subjectKey(null),
    ])])->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.realtime.channel', $this->broadcaster->messages[1][0][0])
        ->assertJsonPath('props.page.schema.1.realtime.channel', $this->broadcaster->messages[0][0][0]);
});

it('does not fall back to the model when a `subjectKey()` callback returns an invalid key', function (mixed $key): void {
    $project = LiveProject::create(['name' => 'Original']);
    Panel::make('admin')->pages([Page::make('projects')->content([
        Text::make('Summary')->key('summary')->subject($project)
            ->subjectKey(static fn () => $key)->realtime(),
    ])])->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $this->withoutExceptionHandling()->get('/admin/projects', ['X-Inertia' => 'true']);
})->with([null, 7, ' '])->throws(LogicException::class, 'A subject key must be a nonempty string.');

it('reports delivery failures without failing a committed save', function (): void {
    Exceptions::fake();
    $this->broadcaster->offline = true;
    DB::transaction(static fn () => LiveProject::create(['name' => 'Committed']));
    expect(LiveProject::firstOrFail()->name)->toBe('Committed');
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'Offline');
});

it('reports a missing generated key without rolling back the insert', function (): void {
    Exceptions::fake();
    $project = new LiveProject(['name' => 'Generated key']);
    $project->setIncrementing(false);
    DB::transaction(static fn () => $project->save());

    expect(LiveProject::firstOrFail()->name)->toBe('Generated key')
        ->and($this->broadcaster->messages)->toBeEmpty();
    Exceptions::assertReported(LogicException::class);
    expect(static fn () => FilamentRealtime::broadcastChange($project))->toThrow(LogicException::class);
});

it('ignores the wrapping transaction used by `RefreshDatabase`', function (): void {
    $manager = new DatabaseTransactionsManager(['testing']);
    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
    DB::beginTransaction();
    $project = LiveProject::create(['name' => 'Wrapped']);
    DB::beginTransaction();
    $project->update(['name' => 'Rolled back']);
    DB::rollBack();
    expect($this->broadcaster->messages)->toHaveCount(1);
    DB::rollBack();
});

it('skips update conditions under an expression-hidden ancestor', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Section::make('Details')->hidden(Expression::value(true)->isTrue())->schema([
            Text::make('Summary')->key('summary')
                ->realtime(static fn (): never => throw new LogicException('Hidden condition ran')),
        ]),
    ])])->register();

    $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.schema.0.realtime');
});

it('rechecks the subject, visibility, actor and tenant on joins and targeted reads', function (): void {
    $project = LiveProject::create(['name' => 'Original']);
    $other = LiveProject::create(['name' => 'Other']);
    $view = (object) ['tenant' => 'north', 'id' => $project->id, 'visible' => true];
    FilamentRealtime::scopeUsing(static fn (): string => $view->tenant);
    Panel::make('admin')->pages([Page::make('projects')->content([
        Section::make('Details')->hidden(static fn (): bool => ! $view->visible)->schema([
            Text::make(static fn (LiveProject $subject): string => $subject->name)
                ->key('summary')->subject(static fn (): LiveProject => LiveProject::findOrFail($view->id))->realtime(),
        ]),
        Form::make('draft')->schema([]),
    ])])->register();
    $reader = new GenericUser(['id' => 1]);
    $this->actingAs($reader);
    $path = '/admin/projects?tab=overview';
    $subscription = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.realtime');
    $channel = $subscription['channel'];
    expect($channel)->toBe($this->broadcaster->messages[0][0][0])->not->toBe($this->broadcaster->messages[1][0][0]);
    $request = ['component' => 'summary', 'arguments' => ['scope' => $subscription['scope'], 'socketId' => '12.34', 'channel' => 'ignored']];
    $join = ['method' => 'filament:authorizeRealtime', ...$request];
    $read = ['method' => 'filament:refreshSubject', ...$request];
    $this->postJson($path, $join)->assertExactJson(['result' => ['auth' => '12.34:' . $channel]]);
    $project->update(['name' => 'New']);
    $this->postJson($path, $read)->assertOk()->assertJsonPath('result.props.content', 'New')->assertJsonMissingPath('result.schema');
    $denied = function () use ($path, $join, $read): void {
        $this->postJson($path, $join)->assertNotFound();
        $this->postJson($path, $read)->assertNotFound();
    };
    $view->tenant = 'south';
    $denied();
    $view->tenant = 'north';
    $view->visible = false;
    $denied();
    $view->visible = true;
    $view->id = $other->id;
    $denied();
    $view->id = $project->id;
    $this->actingAs(new GenericUser(['id' => 2]));
    $denied();
    $this->actingAs($reader);
    $this->postJson($path, $read)->assertOk();
    $project->delete();
    $denied();
});

it('isolates real-time settings from each other and the rendered content', function (): void {
    FilamentRealtime::scopeUsing(static function (Get $get, Set $set): string {
        expect($get('marker'))->toBeNull();
        $set('marker', 'scope');

        return 'reader';
    });
    Panel::make('admin')->pages([Page::make('shipment')->content([
        Text::make(static fn (Get $get): string => $get('marker') ?? 'Original')
            ->key('status')->subject(['id' => 7])
            ->realtime(static function (Set $set): bool {
                $set('marker', 'condition');

                return true;
            })
            ->subjectKey(static function (Get $get, Set $set): string {
                expect($get('marker'))->toBeNull();
                $set('marker', 'key');

                return 'shipments.7';
            }),
    ])])->register();

    $response = $this->get('/admin/shipment', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.content', 'Original');
    $this->postJson('/admin/shipment', [
        'method' => 'filament:refreshSubject', 'component' => 'status',
        'arguments' => ['scope' => $response->json('props.page.schema.0.realtime.scope')],
    ])->assertOk()->assertJsonPath('result.props.content', 'Original');
});

it('rejects an unkeyed subscription without evaluating its condition in a dynamic schema', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Section::make('Details')->schema(static fn (): array => [
            Text::make('Summary')->realtime(static fn (): never => throw new LogicException('Condition ran')),
        ]),
    ])])->register();

    $this->withoutExceptionHandling()->get('/admin/projects', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'Real-time updates require a keyed, read-only page component.');

it('rejects an unkeyed subscription without evaluating its condition at registration', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Text::make('Summary')->realtime(static fn (): never => throw new LogicException('Condition ran')),
    ])])->register();
})->throws(LogicException::class, 'Real-time updates require a keyed, read-only page component.');

it('rejects `realtime()` when preparing a dynamic modal', function (bool $isLazy): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Action::make('open')->modal(Modal::make()->lazy($isLazy)->schema(static fn (): array => [
            Text::make('Summary')->key('summary')->realtime(static fn (): never => throw new LogicException('Condition ran')),
        ])),
    ])])->register();

    $this->withoutExceptionHandling();

    if ($isLazy) {
        $this->postJson('/admin/projects', ['component' => 'open', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']]);
    } else {
        $this->get('/admin/projects', ['X-Inertia' => 'true']);
    }
})->with([true, false])->throws(LogicException::class, 'Real-time updates require a keyed, read-only page component.');

it('rejects a live target containing an editable form at registration', function (): void {
    Panel::make('admin')->pages([Page::make('projects')->content([
        Section::make('Summary')->key('summary')->realtime()->schema([Form::make('draft')]),
    ])])->register();
})->throws(LogicException::class, 'Real-time updates require a keyed, read-only page component.');

it('refreshes each viewer\'s navigation badges after a committed change to a live list', function (): void {
    $access = (object) ['allowed' => true];
    $projects = Resource::make(LiveProject::class)->authorizeResourceUsing(static fn (): bool => $access->allowed);
    Panel::make('admin')->resources([$projects])->realtimeNavigationBadges([$projects->getSlug()])->pages([
        Page::make('orders')->navigationBadge(static fn (GenericUser $user): int => LiveProject::count() * $user->id),
    ])->register();

    $owner = new GenericUser(['id' => 1]);
    $this->actingAs($owner);
    $subscriptions = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.navigation.0.items.0.badge', '0')->json('props.panel.realtimeNavigationBadges');
    expect($subscriptions)->toHaveCount(1);
    $read = ['component' => 'filament:navigation', 'method' => 'getNavigation'];
    $join = ['component' => 'filament:navigation', 'method' => 'filament:authorizeRealtime', 'arguments' => ['scope' => $subscriptions[0]['scope'], 'socketId' => '12.34']];
    $this->postJson('/admin/orders', $join)->assertOk()->assertJsonPath('result.auth', '12.34:' . $subscriptions[0]['channel']);

    DB::beginTransaction();
    LiveProject::create(['name' => 'Ash']);
    expect($this->broadcaster->messages)->toBeEmpty();
    DB::commit();
    expect($this->broadcaster->messages[0][0])->toContain($subscriptions[0]['channel']);
    $this->postJson('/admin/orders', $read)->assertOk()->assertJsonPath('result.0.items.0.badge', '1')
        ->assertJsonPath('result.0.items.0.active', true);

    // Another viewer joins its own subscription and reads its own counts.
    $this->actingAs(new GenericUser(['id' => 3]));
    $this->postJson('/admin/orders', $join)->assertNotFound();
    $this->postJson('/admin/orders', $read)->assertOk()->assertJsonPath('result.0.items.0.badge', '3');

    $access->allowed = false;
    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.panel.realtimeNavigationBadges');
    $this->postJson('/admin/orders', $read)->assertNotFound();
});

it('refreshes a stat with `realtimeList()` for each viewer after a committed change to the list', function (): void {
    $access = (object) ['allowed' => true];
    $projects = Resource::make(LiveProject::class)->authorizeResourceUsing(static fn (): bool => $access->allowed);
    Panel::make('admin')->resources([$projects])->pages([Page::make('dashboard')->content([
        Stat::make('Open projects', static fn (): int => LiveProject::count() * auth()->id())->realtimeList($projects->getSlug()),
    ])])->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $page = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    expect($page['key'])->toBe('open-projects::stat')->and($page['props']['value'])->toBe('0');
    $refresh = ['component' => 'open-projects::stat', 'method' => 'filament:refreshSubject', 'arguments' => ['scope' => $page['realtime']['scope']]];
    $this->postJson('/admin/dashboard', ['component' => 'open-projects::stat', 'method' => 'filament:authorizeRealtime', 'arguments' => ['scope' => $page['realtime']['scope'], 'socketId' => '12.34']])
        ->assertOk()->assertJsonPath('result.auth', '12.34:' . $page['realtime']['channel']);

    DB::beginTransaction();
    LiveProject::create(['name' => 'Ash']);
    expect($this->broadcaster->messages)->toBeEmpty();
    DB::commit();
    expect($this->broadcaster->messages[0][0])->toContain($page['realtime']['channel']);
    $this->postJson('/admin/dashboard', $refresh)->assertOk()->assertJsonPath('result.props.value', '1');

    // Another viewer reads its own count through its own subscription.
    $this->actingAs(new GenericUser(['id' => 3]));
    $this->postJson('/admin/dashboard', $refresh)->assertNotFound();
    expect($this->get('/admin/dashboard', ['X-Inertia' => 'true'])->json('props.page.schema.0.props.value'))->toBe('3');

    $access->allowed = false;
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.realtime');
});

it('rejects `realtimeList()` on a table or with a subject key at registration', function (Component $component): void {
    Panel::make('admin')->resources([Resource::make(LiveProject::class)])->pages([Page::make('dashboard')->content([$component])])->register();
})->with([
    'table' => fn (): Table => Table::make()->key('projects')->columns([TextColumn::make('name')])->records(static fn (): array => [])->realtimeList('live-projects'),
    'subject key' => fn (): Text => Text::make('Open')->key('open')->subjectKey('projects')->realtimeList('live-projects'),
])->throws(LogicException::class, 'Use `realtimeList()` on a read-only component without `subjectKey()`.');

it('leaves the navigation static without `realtimeNavigationBadges()`', function (): void {
    Panel::make('admin')->resources([Resource::make(LiveProject::class)])->pages([Page::make('orders')->navigationBadge(1)])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.panel.realtimeNavigationBadges');
    $this->postJson('/admin/orders', ['component' => 'filament:navigation', 'method' => 'getNavigation'])->assertNotFound();
});

it('rejects a data source resource in `realtimeNavigationBadges()`', function (): void {
    $countries = Resource::fromSource(DataSource::make('countries')->records(static fn (): array => []));

    expect(static fn () => Panel::make('admin')->resources([$countries])->realtimeNavigationBadges(['countries'])->register())
        ->toThrow(LogicException::class, 'Poll the page instead');
});
