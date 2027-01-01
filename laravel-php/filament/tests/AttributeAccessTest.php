<?php

use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Api;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Support\State\LazyLoadedStateGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

class AccessOrder extends Model
{
    protected $table = 'orders';

    protected $casts = ['status' => 'string', 'note' => 'string'];

    protected $guarded = [];

    public $timestamps = false;
}

enum AccessOrderAttribute: string implements HasAttribute
{
    case Total = 'total';
    case Note = 'note';
    case Status = 'status';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Total => Attribute::make($this)
                ->sortable()
                ->searchable(static fn (Request $request): bool => $request->user()->role !== 'support')
                ->authorizeView(static fn (GenericUser $user, ?AccessOrder $record): Response => match (true) {
                    $user->role === 'guest' => Response::deny(),
                    ($user->role === 'auditor') && ($record === null) => Response::deny(),
                    ($record?->status === 'disputed') && ! in_array($user->role, ['finance', 'auditor'], true) => Response::deny(),
                    default => Response::allow(),
                })
                ->authorizeUpdate(static fn (GenericUser $user, ?Panel $panel): Response => ($user->role === 'finance') && ($panel?->getId() === 'admin')
                    ? Response::allow()
                    : Response::deny('Only finance can change totals.')),
            self::Note => Attribute::make($this),
            self::Status => Attribute::make($this)->options(['paid' => 'Paid', 'disputed' => 'Disputed']),
        };
    }
}

enum OrderColumnAttribute: string implements HasAttribute
{
    case Total = 'total';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this);
    }
}

beforeEach(function (): void {
    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/attribute-access.json'), true, flags: JSON_THROW_ON_ERROR);
    DatabaseSchema::create('orders', static function (Blueprint $table): void {
        $table->id();
        $table->string('status');
        $table->integer('total');
        $table->string('note')->nullable();
    });

    foreach ($this->cases['orders'] as $order) {
        AccessOrder::create($order);
    }
});

it('checks both the resource and column before grouping by an order total', function (): void {
    $orders = Resource::make(AccessOrder::class)->slug('orders')
        ->attributes([ResourceAttribute::make('total'), ResourceAttribute::make('note')])
        ->list(RecordList::make()->groups(['total'])->defaultGroup('total'))
        ->table(Table::make()->columns([TextColumn::fromAttribute(AccessOrderAttribute::Total), TextColumn::make('note')]));
    Panel::make('admin')->resources([$orders])->pages([Page::make('overview')->content([$orders->getTable()])])->register();

    $this->actingAs(new GenericUser(['id' => 1, 'role' => 'support']));
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.group.key', null)
        ->assertJsonPath('props.page.schema.0.props.records.0.group.title', '')
        ->assertJsonPath('props.page.schema.0.props.records.1.group.key', '1250');

    $this->actingAs(new GenericUser(['id' => 2, 'role' => 'guest']));
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.props.groups');

    $inferred = Resource::make(AccessOrder::class)
        ->list(RecordList::make()->defaultGroup('total'))
        ->table(Table::make()->columns([TextColumn::fromAttribute(AccessOrderAttribute::Total), TextColumn::make('note')]));
    expect($inferred->paginate()->first()->group)->toBeNull()
        ->and(static fn () => $inferred->paginate(grouping: 'total'))->toThrow(InvalidSelection::class);
});

it('rechecks each deferred attribute before invoking a shared or individual loader', function (): void {
    $unused = static fn (): never => throw new LogicException('Denied read');
    $group = LazyLoadedStateGroup::make('order')->state($unused);
    Panel::make('admin')->pages([Page::make('invoice')->content(Schema::make()->subject(static fn (): AccessOrder => AccessOrder::findOrFail(2))->components([
        TextEntry::make('note')->lazyLoadedState(group: $group),
        TextEntry::fromAttribute(AccessOrderAttribute::Total)->lazyLoadedState(group: $group),
        TextEntry::fromAttribute(AccessOrderAttribute::Total)->key('amount')->state($unused)->lazyLoadedState(),
        RepeatableEntry::fromAttribute(AccessOrderAttribute::Total)->key('breakdown')->visible(Expression::value(true)->isTrue())->state([['id' => 7]])->schema([
            TextEntry::make('tax')->state($unused)->lazyLoadedState(),
            TextEntry::make('net')->lazyLoadedState(group: $group),
        ]),
    ]))])->register();
    $this->actingAs(new GenericUser(['id' => 1, 'role' => 'finance']));
    $page = $this->get('/admin/invoice', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.1.lazyLoaded.entry.label', 'Total');
    $this->actingAs(new GenericUser(['id' => 2, 'role' => 'guest']));
    $this->postJson('/admin/invoice', ['component' => 'amount', 'method' => 'filament:load'])->assertNotFound();
    $this->postJson('/admin/invoice', [
        'component' => 'note', 'method' => 'filament:load',
        'arguments' => ['group' => $page->json('props.page.schema.0.lazyLoaded.group'), 'components' => ['note', 'total']],
    ])->assertNotFound();
    [$tax, $net] = $page->json('props.page.schema.3.schema.0.schema');
    $this->postJson('/admin/invoice', ['component' => $tax['key'], 'method' => 'filament:load'])->assertNotFound();
    $this->postJson('/admin/invoice', [
        'component' => $net['key'], 'method' => 'filament:load',
        'arguments' => ['group' => $net['lazyLoaded']['group'], 'components' => [$net['key']]],
    ])->assertNotFound();
    $this->get('/admin/invoice', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.3.hidden', true);
});

function registerOrderPanel(): void
{
    $orders = Resource::make(AccessOrder::class)
        ->slug('orders')
        ->attributes(AccessOrderAttribute::class)
        ->list(RecordList::make()->defaultSort('total')->filters([TextFilter::fromAttribute(AccessOrderAttribute::Total)->attribute('note')]))
        ->table(Table::make()
            ->columns([
                TextColumn::fromAttribute(AccessOrderAttribute::Total)->sortable(),
                TextColumn::make('note'),
            ]))
        ->api(Api::make()->only(['total', 'note']));
    $editor = static fn (string $key, int $id): Form => Form::make($key)
        ->subject(static fn (): AccessOrder => AccessOrder::findOrFail($id))
        ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
        ->schema([
            TextInput::fromAttribute(AccessOrderAttribute::Total)->disabled(false)->visible(Expression::state('note')->isFilled()),
            TextInput::fromAttribute(AccessOrderAttribute::Note),
        ]);

    Panel::make('admin')
        ->resources([$orders])
        ->openApi()
        ->pages([
            Page::make('orders')->content([
                $editor('order1', 1),
                $editor('order2', 2),
                Section::make('Disputed')->schema(Schema::make()->subject($orders->getRecordSubject(2))->components([
                    TextEntry::fromAttribute(AccessOrderAttribute::Total),
                    TextEntry::make('note'),
                ])),
                $orders->getTable()->key('orders'),
            ]),
        ])
        ->register();
}

it('checks the resource view decision for search-only and separately bound columns', function (bool $displayTotal): void {
    $orders = Resource::make(AccessOrder::class)->attributes(AccessOrderAttribute::class)
        ->table(Table::make()->columns($displayTotal
            ? [TextColumn::make('note'), TextColumn::fromAttribute(OrderColumnAttribute::Total)]
            : [TextColumn::make('note')])->searchable(['total']));
    Panel::make('admin')->resources([$orders])->pages([Page::make('orders')->content([$orders->getTable()->key('orders')])])->register();
    $request = ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['search' => '900']];

    $this->actingAs(new GenericUser(['id' => 1, 'role' => 'finance']));
    $this->postJson('/admin/orders', $request)->assertOk()->assertJsonPath('result.total', 1)->assertJsonPath('result.records.0.key', '2');

    $this->actingAs(new GenericUser(['id' => 2, 'role' => 'guest']));
    $this->postJson('/admin/orders', $request)->assertUnprocessable()->assertJsonValidationErrors('arguments.search');
    unset($request['arguments']);
    $this->postJson('/admin/orders', $request)->assertOk()->assertJsonCount($displayTotal ? 2 : 1, 'result.columns')->assertJsonMissingPath('result.searchable');
})->with([false, true]);

it('rejects searches mapped to a denied column before calling `records()`', function (): void {
    $table = Table::make()->columns([
        TextColumn::fromAttribute(AccessOrderAttribute::Total),
        TextColumn::make('note')->searchable(['total'], isIndividual: true),
    ])->searchable(['total'])->records(static fn (): never => throw new LogicException('Denied read'));
    Panel::make('admin')->pages([Page::make('orders')->content([$table])])->register();
    $this->actingAs(new GenericUser(['id' => 2, 'role' => 'guest']));

    foreach ([['search' => '900'], ['columnSearches' => ['note' => '900']]] as $arguments) {
        $this->postJson('/admin/orders', ['component' => 'table', 'method' => 'getRecords', 'arguments' => $arguments])->assertUnprocessable();
    }
});

it('restricts rule choices and submissions by attribute, attached case and API selection', function (): void {
    $orders = Resource::make(AccessOrder::class)->slug('orders')
        ->attributes(AccessOrderAttribute::class)
        ->table(Table::make()->columns([
            TextColumn::fromAttribute(AccessOrderAttribute::Total),
            TextColumn::fromAttribute(AccessOrderAttribute::Status),
            TextColumn::make('note'),
        ]))
        ->list(RecordList::make()->filters([
            QueryBuilder::make(),
            QueryBuilder::make('custom')->constraints([
                TextConstraint::make('message')->attribute('note'),
                TextConstraint::make('amount')->attribute('total'),
                TextConstraint::fromAttribute(AccessOrderAttribute::Total)->attribute('note'),
                TextConstraint::make('state')->attribute('status'),
            ]),
        ]))->api(Api::make()->only(['note', 'total']));
    Panel::make('admin')->resources([$orders])->openApi()->pages([Page::make('orders')->content([$orders->getTable()])])->register();

    foreach ($this->cases['queryBuilder'] as $index => $caller) {
        $this->actingAs(new GenericUser(['id' => $index + 1, 'role' => $caller['role']]));
        $response = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk();
        expect($response->json('props.page.schema.0.props.filters.0.props.constraints.*.name'))->toBe(['note'])
            ->and($response->json('props.page.schema.0.props.filters.1.props.constraints.*.name'))->toBe($caller['table']);
        $parameters = $this->getJson('/api/admin/openapi.json')->assertOk()->json('paths./api/admin/orders.get.parameters');
        expect(collect($parameters)->firstWhere('name', 'filter[custom]')['x-constraints'])->toEqual($caller['api']);

        foreach ($caller['reads'] as $read) {
            $group = ['boolean' => 'and', 'rules' => [[
                'constraint' => $read['constraint'], 'operator' => 'equals', 'settings' => ['text' => $read['text']],
            ]]];
            $response = $this->get('/api/admin/orders?fields[orders]=&filter[custom]=' . rawurlencode(json_encode($group, JSON_THROW_ON_ERROR)), [
                'Accept' => 'application/vnd.api+json',
            ])->assertStatus($read['status']);

            if (isset($read['id'])) {
                $response->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $read['id'])->assertJsonPath('data.0.attributes', []);
            } else {
                $response->assertJsonPath('errors.0.source.parameter', 'filter[custom]');
            }
        }
    }
});

it("applies an attribute's view and update decisions to components and the resource API", function (array $caller): void {
    registerOrderPanel();
    test()->actingAs(new GenericUser(['id' => 1, 'role' => $caller['role']]));
    $api = ['Accept' => 'application/vnd.api+json'];

    $page = test()->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk();
    $schema = $page->json('props.page.schema');

    foreach ($caller['fields'] as $index => $expected) {
        $total = $schema[$index]['schema'][0];
        expect([
            'order' => $expected['order'],
            'visible' => ! ($total['hidden'] ?? false),
            'disabled' => $total['props']['disabled'] ?? true,
        ])->toBe($expected)
            ->and(array_key_exists('total', $schema[$index]['props']['state']))->toBe($expected['visible']);
    }

    // The infolist shows the disputed order.
    expect(! ($schema[2]['schema'][0]['hidden'] ?? false))->toBe($caller['fields'][1]['visible'])
        ->and($schema[2]['schema'][0]['props']['state'] ?? null)->toBe($caller['fields'][1]['visible'] ? $this->cases['orders'][1]['total'] : null)
        ->and($schema[2]['schema'][1]['props']['state'])->toBe('Late');

    if (! $caller['fields'][1]['visible']) {
        expect(json_encode($page->json()))->not->toContain('900');
    }

    $table = test()->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => new stdClass])->assertOk()->json('result');
    $columns = array_column($table['columns'], 'name');
    $totalColumn = array_search('total', $columns, true);
    expect($columns)->toBe($caller['columns'])
        ->and(array_map(static fn (array $record): mixed => $totalColumn === false ? null : $record['cells'][$totalColumn]['props']['state'], $table['records']))->toBe($caller['cells']);

    foreach ($caller['records'] as $record) {
        test()->getJson("/api/admin/orders/{$record['order']}", $api)->assertOk()->assertJsonPath('data.attributes', $record['attributes']);
    }

    test()->getJson('/api/admin/orders?sort=total', $api)->assertStatus($caller['selectionStatus']);
    $searchable = $caller['role'] === 'finance';
    test()->getJson('/api/admin/orders?searchTerm=0', $api)->assertStatus($searchable ? 200 : 400);
    // The filter matches notes, so only the attribute's view decision can refuse it.
    test()->getJson('/api/admin/orders?filter[total]=Gift', $api)->assertStatus($caller['selectionStatus']);
    $paths = test()->getJson('/api/admin/openapi.json')->assertOk()->json('paths');
    expect(in_array('searchTerm', array_column($paths['/api/admin/orders']['get']['parameters'], 'name'), true))->toBe($searchable);

    foreach (['/api/admin/orders/{key}', '/api/admin/orders'] as $path) {
        $data = $paths[$path]['get']['responses']['200']['content']['application/vnd.api+json']['schema']['properties']['data'];
        expect(array_keys(($data['items'] ?? $data)['properties']['attributes']['properties']))->toBe($caller['openApi']);
    }

    foreach ($caller['submissions'] as $submission) {
        $index = $submission['order'] - 1;
        $state = $schema[$index]['props']['state'];
        // Send the total in the representation the browser received, as a disabled field does.
        $total = $submission['total'] === null ? $state['total'] : (is_string($state['total']) ? (string) $submission['total'] : $submission['total']);
        $response = test()->postJson('/admin/orders', ['component' => "order{$submission['order']}", 'method' => 'submit', 'state' => ['total' => $total, 'note' => 'Changed']])->assertOk();

        expect($response->json('errors.total'))->toBe($submission['error'])
            ->and(AccessOrder::find($submission['order'])->only(['total', 'note']))->toBe(['total' => $submission['stored'], 'note' => $submission['error'] === null ? 'Changed' : $this->cases['orders'][$index]['note']]);
    }
})->with(fn (): array => array_map(static fn (array $caller): array => [$caller], array_column(json_decode(file_get_contents(__DIR__ . '/../../../conformance/attribute-access.json'), true)['callers'], column_key: null, index_key: 'role')));

enum AccessShipmentAttribute: string implements HasAttribute
{
    case ShippedOn = 'shipped_on';
    case Total = 'total';
    case Lines = 'lines';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)->authorizeUpdate(Response::deny('Locked.'));
    }
}

it('accepts an update-denied value that comes back from the browser as it was sent', function (): void {
    DatabaseSchema::table('orders', static function (Blueprint $table): void {
        $table->date('shipped_on')->nullable();
        $table->json('lines')->nullable();
    });
    $order = new class extends AccessOrder
    {
        protected $casts = ['shipped_on' => 'date', 'total' => 'float', 'lines' => 'array'];
    };
    $order->newQuery()->whereKey(1)->update(['shipped_on' => '2026-01-02', 'lines' => json_encode([['name' => 'Gift wrap']])]);
    Panel::make('admin')->pages([Page::make('orders')->content([
        Form::make('order')
            ->subject(static fn (): Model => $order->newQuery()->findOrFail(1))
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([
                TextInput::fromAttribute(AccessShipmentAttribute::ShippedOn),
                TextInput::fromAttribute(AccessShipmentAttribute::Total),
                Repeater::fromAttribute(AccessShipmentAttribute::Lines)->schema([TextInput::make('name')]),
                TextInput::make('note'),
            ]),
    ])])->register();
    test()->actingAs(new GenericUser(['id' => 1]));

    // The date reaches the browser as text, the whole float as an integer and the repeater as its item keys.
    $state = test()->get('/admin/orders', ['X-Inertia' => 'true'])->json('props.page.schema.0.props.state');
    $submit = static fn (array $changes): array => test()->postJson('/admin/orders', ['component' => 'order', 'method' => 'submit', 'state' => [...$state, ...$changes]])->assertOk()->json('errors') ?? [];

    expect($submit(['lines' => [...$state['lines'], 'new'], 'lines.new.name' => 'Rush', 'note' => 'Added']))->toBe(['lines' => 'Locked.'])
        ->and($submit(['note' => 'Changed']))->toBe([])
        ->and(AccessOrder::find(1)->note)->toBe('Changed');
});
