<?php

use Filament\Attribute;
use Filament\Color;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Contracts\HasColor;
use Filament\Contracts\HasDescription;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\SelectOption;
use Filament\Infolists\Components\ColorEntry;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Record;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

enum OrderAttribute: string implements HasAttribute
{
    case Total = 'total';
    case Status = 'status';
    case Country = 'country';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Total => Attribute::make($this)
                ->label('Order total')
                ->rules(['numeric'])
                ->rules(['min:0'])
                ->sortable()
                ->description('Amount in cents'),
            self::Status => Attribute::make($this)->dependsOn(self::Country)->searchable(),
            self::Country => Attribute::make($this),
        };
    }
}

enum AttributeStatus: string implements HasColor, HasDescription, HasIcon, HasLabel
{
    case Pending = 'pending';
    case Paid = 'paid';

    public function getLabel(): ?string
    {
        return $this === self::Paid ? __('Settled') : null;
    }

    public function getColor(): ?string
    {
        return $this === self::Paid ? 'success' : null;
    }

    public function getIcon(): ?string
    {
        return $this === self::Paid ? 'heroicon-check' : null;
    }

    public function getDescription(): ?string
    {
        return $this === self::Paid ? __('Payment received') : null;
    }
}

it('describes an order without coupling the record to its attributes', function (): void {
    $record = new class
    {
        public int $total;

        public ?AttributeStatus $status;

        public string $country;
    };
    $context = new Context(Request::create('/'));
    $actual = [];

    foreach (OrderAttribute::cases() as $case) {
        $attribute = $case->getAttribute();
        $options = $attribute->getOptions($record);
        $actual[] = [
            'name' => $attribute->getName(),
            'label' => $attribute->getLabel(),
            'ruleCount' => count(array_merge(...array_column($attribute->getRules(), 0))),
            'sortable' => $attribute->isSortable($context),
            'searchable' => $attribute->isSearchable($context),
            'dependencies' => $attribute->getDependencies(),
            'description' => $attribute->getDescription($context),
            'nullable' => $attribute->isNullable($record),
            'options' => $options === null ? [] : array_column($options::cases(), 'value'),
        ];
    }

    expect($actual)->toBe(json_decode(file_get_contents(__DIR__ . '/../../../conformance/attributes.json'), true, flags: JSON_THROW_ON_ERROR))
        ->and(OrderAttribute::Total->getAttribute()->getType($record::class))->toBe('int');
});

it('infers enum options from casts unless explicitly overridden', function (): void {
    $record = new class extends Model
    {
        protected $casts = ['status' => AttributeStatus::class, 'total' => 'decimal:2'];
    };
    $attribute = OrderAttribute::Status->getAttribute();

    expect($attribute->getOptions($record::class))->toBe(AttributeStatus::class)
        ->and($attribute->isNullable($record))->toBeNull()
        ->and($attribute->options([])->getOptions($record))->toBe([])
        ->and($attribute->options(null)->getOptions($record))->toBe(AttributeStatus::class)
        ->and(OrderAttribute::Total->getAttribute()->getType($record))->toBe('string')
        ->and(OrderAttribute::Country->getAttribute()->getType($record))->toBeNull();
});

it('infers choices from the bound subject only for fields built with `fromAttribute()`', function (string $field): void {
    $order = new class
    {
        public AttributeStatus $status;
    };
    $submitted = null;
    Panel::make('admin')->pages([Page::make('orders')->content([
        Form::make('create')->subject($order::class)->schema([$field::fromAttribute(OrderAttribute::Status)])
            ->submitUsing(static function (array $data) use (&$submitted): void {
                $submitted = $data['status'];
            }),
        Form::make('empty')->subject($order)->schema([$field::fromAttribute(OrderAttribute::Status)->options([])]),
        Form::make('plain')->subject($order)->schema([$field::make('status')]),
    ])])->register();

    $page = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk();
    expect(array_column($page->json('props.page.schema.0.schema.0.props.options'), 'value'))->toBe(['pending', 'paid']);
    $page->assertJsonPath('props.page.schema.0.schema.0.props.options.1.label', 'Settled')
        ->assertJsonPath('props.page.schema.0.schema.0.props.options.1.description', 'Payment received');
    $page->assertJsonPath('props.page.schema.1.schema.0.props.options', [])->assertJsonPath('props.page.schema.2.schema.0.props.options', []);
    $this->postJson('/admin/orders', ['component' => 'create', 'method' => 'submit', 'state' => ['status' => 'paid']])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(AttributeStatus::Paid);
})->with([Select::class, Radio::class]);

it('uses the cast for display and filter choices while sorting and filtering by the stored status', function (): void {
    Schema::create('orders', static function (Blueprint $table): void {
        $table->id();
        $table->string('status');
    });
    $order = new class extends Model
    {
        protected $table = 'orders';

        protected $casts = ['status' => AttributeStatus::class];
    };
    $order->newQuery()->insert([['status' => 'pending'], ['status' => 'paid']]);

    Panel::make('admin')->pages([Page::make('orders')->content([
        Table::make()->query($order->newQuery())
            ->columns([TextColumn::fromAttribute(OrderAttribute::Status)->sortable()->searchable()->badge()])
            ->filters([SelectFilter::fromAttribute(OrderAttribute::Status)])
            ->defaultSort('status'),
    ])])->register();

    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props', ['state' => 'Settled', 'color' => 'success', 'icon' => 'heroicon-check', 'badge' => true])
        ->assertJsonPath('props.page.schema.0.props.filters.0.props.options.1.description', 'Payment received');

    app('translator')->addLines(['*.Settled' => 'Payé', '*.Payment received' => 'Paiement reçu'], 'fr');
    app()->setLocale('fr');
    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.0.cells.0.props.state', 'Payé')
        ->assertJsonPath('props.page.schema.0.props.filters.0.props.options.1.label', 'Payé')
        ->assertJsonPath('props.page.schema.0.props.filters.0.props.options.1.description', 'Paiement reçu');
    $this->postJson('/admin/orders', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['filters' => ['status' => 'paid']]])
        ->assertOk()->assertJsonPath('result.total', 1)->assertJsonPath('result.records.0.cells.0.props.state', 'Payé');
    $this->postJson('/admin/orders', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['search' => 'paid']])
        ->assertOk()->assertJsonPath('result.total', 1)->assertJsonPath('result.records.0.cells.0.props.state', 'Payé');
    $this->postJson('/admin/orders', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['search' => 'Payé']])
        ->assertOk()->assertJsonPath('result.total', 0);
});

it('shows enum icons and the check or cross for boolean casts in an icon column', function (): void {
    Schema::create('orders', static function (Blueprint $table): void {
        $table->id();
        $table->string('status');
        $table->boolean('paid');
    });
    $order = new class extends Model
    {
        protected $table = 'orders';

        protected $casts = ['status' => AttributeStatus::class, 'paid' => 'bool'];
    };
    $order->newQuery()->insert([['status' => 'paid', 'paid' => true], ['status' => 'pending', 'paid' => false]]);

    Panel::make('admin')->pages([Page::make('orders')->content([
        Table::make()->query($order->newQuery())
            ->columns([
                IconColumn::fromAttribute(OrderAttribute::Status),
                IconColumn::make('paid'),
                IconColumn::make('paid_at_checkout')->state(static fn (Record $record): int => $record->attributes['paid'] ? 1 : 0),
                // A blank icon keeps the default check or cross.
                IconColumn::make('verified')->state(true)->trueIcon(static fn (): string => ''),
            ]),
    ])])->register();

    $page = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk();
    expect($page->json('props.page.schema.0.props.records.*.cells.*.props'))->toBe([
        ['items' => [['state' => 'Settled', 'icon' => 'heroicon-check', 'color' => 'success']]],
        ['items' => [['state' => true, 'boolean' => true]]],
        ['items' => []],
        ['items' => [['state' => true, 'boolean' => true]]],
        ['items' => []],
        ['items' => [['state' => false, 'boolean' => true]]],
        ['items' => []],
        ['items' => [['state' => true, 'boolean' => true]]],
    ]);
});

it('only offers the enum choices permitted by a custom select filter', function (): void {
    $filter = new class('status') extends SelectFilter
    {
        public function getOptions(): array
        {
            return ['pending' => 'Awaiting payment'];
        }
    };
    Panel::make('admin')->pages([Page::make('orders')->content([
        Table::make()->columns([TextColumn::make('status')])
            ->filters([$filter->options(AttributeStatus::class)])
            ->records(static fn (): array => []),
    ])])->register();

    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.filters.0.props.options', [['value' => 'pending', 'label' => 'Awaiting payment']]);
});

it('keeps an enum default on the server and applies its style to expression fallbacks', function (): void {
    $context = new Context(Request::create('/'));
    $entry = TextEntry::make('status')
        ->state(Expression::when(Expression::all(), then: null, otherwise: 'pending'))
        ->default(AttributeStatus::Paid)
        ->color(Expression::when(Expression::all(), then: null, otherwise: 'warning'))
        ->icon(Expression::when(Expression::all(), 'heroicon-star', otherwise: null));

    expect($entry->getProps($context)['items'][0]['text'])->toBe('Settled')
        ->and($context->getExpressions())->not->toHaveKey('state')
        ->and($context->getExpressions()['color']['if'][1])->toBe(['value' => 'success'])
        ->and($context->getExpressions()['icon']['if'][2])->toBe(['value' => 'heroicon-check']);
});

it('lets each component override or suppress enum defaults without changing callback inputs', function (): void {
    $context = new Context(Request::create('/'));
    $entry = TextEntry::fromAttribute(OrderAttribute::Status)->state(AttributeStatus::Paid)
        ->color('danger')->color(null)->icon(false);
    $props = $entry->getProps($context);
    expect($props['color'])->toBe('success')->and($props)->not->toHaveKey('icon');

    $icon = IconEntry::fromAttribute(OrderAttribute::Status)->state(AttributeStatus::Paid)
        ->true('heroicon-star', 'warning')
        ->color(static fn (AttributeStatus $state): string => $state === AttributeStatus::Paid ? 'info' : 'gray');
    expect($icon->getProps($context))->toMatchArray(['state' => 'Settled', 'icon' => 'heroicon-check', 'color' => 'info']);
    expect($icon->icon(false)->color(false)->getProps($context))->toMatchArray(['icon' => null, 'color' => null, 'trueIcon' => 'heroicon-star', 'trueColor' => 'warning']);

    $suppressed = Expression::when(Expression::all(), then: false, otherwise: null);
    expect($icon->icon($suppressed)->color($suppressed)->getProps($context))->toMatchArray(['icon' => null, 'color' => null]);

    $column = TextColumn::fromAttribute(OrderAttribute::Status)
        ->formatStateUsing(static fn (AttributeStatus $state): string => strtoupper($state->value))
        ->color(static fn (AttributeStatus $state): ?string => $state === AttributeStatus::Paid ? 'warning' : null)
        ->icon('heroicon-banknotes')->badge()->badge(false);
    $record = new Record(1, ['status' => AttributeStatus::Paid]);
    expect($column->render($context, $record)['props'])->toBe(['state' => 'PAID', 'color' => 'warning', 'icon' => 'heroicon-banknotes']);
});

it('preserves conditional rules and labels until the field has a context', function (): void {
    $attribute = OrderAttribute::Total->getAttribute()
        ->label(static fn (Request $request): string => $request->path())
        ->rules(static fn (): array => ['max:100'], static fn (Request $request): bool => $request->is('refund'));
    $field = TextInput::make($attribute->getName())->label($attribute->getLabel());

    foreach ($attribute->getRules() as [$rules, $condition]) {
        $field->rules($rules, $condition);
    }

    $refund = new Context(Request::create('/refund'));
    $edit = new Context(Request::create('/edit'));

    expect($field->getLabel($refund))->toBe('refund')
        ->and($field->getRules($refund))->toContain('numeric', 'min:0', 'max:100')
        ->and($field->getLabel($edit))->toBe('edit')
        ->and($field->getRules($edit))->not->toContain('max:100');
});

it('keeps callbacks deferred and view and update decisions independent', function (): void {
    $context = new Context(Request::create('/'));
    $options = static fn (): array => ['paid' => 'Paid'];
    $attribute = OrderAttribute::Status->getAttribute()
        ->options($options)
        ->authorizeView(Response::denyAsNotFound())
        ->authorizeUpdate(static fn (?object $record, ?Panel $panel): Response => Response::deny($panel?->getId() ?? $record->status ?? 'No record'))
        ->sortable(static fn (): bool => true)
        ->searchable(false);

    expect($attribute->getOptions())->toBe($options)
        ->and($attribute->isSortable($context))->toBeTrue()
        ->and($attribute->isSearchable($context))->toBeFalse()
        ->and($attribute->getViewAuthorizationResponse()->status())->toBe(404)
        ->and($attribute->getUpdateAuthorizationResponse((object) ['status' => 'paid'])->message())->toBe('paid')
        ->and($attribute->getUpdateAuthorizationResponse()->message())->toBe('No record')
        ->and($attribute->authorizeUpdate(null)->getUpdateAuthorizationResponse()->allowed())->toBeTrue();
});

enum InvoiceAttribute: string implements HasAttribute
{
    case Total = 'total';
    case Status = 'status';
    case Notes = 'notes';
    case Country = 'country';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Total => Attribute::make($this)
                ->label('Invoice total')
                ->rules(['numeric'])
                ->rules(['min:0'])
                ->rules(['max:1000'], static fn (): bool => true)
                ->rules(['integer'], false)
                ->sortable(),
            self::Status => Attribute::make($this)
                ->label('Payment status')
                ->options(['pending' => 'Pending', 'paid' => 'Paid']),
            self::Notes => Attribute::make($this)
                ->label('Payment notes')
                ->rules(['min:3']),
            self::Country => Attribute::make($this),
        };
    }
}

it('uses the attribute type and label for an icon entry without changing its state', function (): void {
    $invoice = new class
    {
        public ?bool $status = false;
    };
    $entry = IconEntry::fromAttribute(InvoiceAttribute::Status)->subject($invoice);
    $props = Filament\Schema::render([$entry], new Context(Request::create('/')))[0]['props'];

    expect($props->label)->toBe('Payment status')
        ->and($props->boolean)->toBeTrue()
        ->and($props->state)->toBeFalse();
});

it('displays the backing value of a color attribute and passes the enum to callbacks', function (): void {
    $entry = ColorEntry::fromAttribute(InvoiceAttribute::Status)->subject(['status' => Color::Green])
        ->tooltip(static fn (Color $state): string => $state->name);
    $props = Filament\Schema::render([$entry], new Context(Request::create('/')))[0]['props'];

    expect($props->label)->toBe('Payment status')
        ->and($props->state)->toBe('green')
        ->and($props->tooltip)->toBe('Green');
});

it('builds fields, columns, entries and filters from an attribute and overrides it for one component', function (): void {
    $expected = json_decode(file_get_contents(__DIR__ . '/../../../conformance/attribute-components.json'), true, flags: JSON_THROW_ON_ERROR);
    $fields = [
        'create' => TextInput::fromAttribute(InvoiceAttribute::Total),
        'refund' => TextInput::fromAttribute(InvoiceAttribute::Total)->label('Refund amount')->rules(['max:100']),
        'plain' => TextInput::make('total'),
        'status' => Select::fromAttribute(InvoiceAttribute::Status),
        'notes' => Textarea::fromAttribute(InvoiceAttribute::Notes)->maxLength(12),
    ];
    Panel::make('admin')->pages([Page::make('invoices')->content(array_map(
        static fn (string $form, Field $field): Form => Form::make($form)->schema([$field])->submitUsing(static fn (): null => null),
        array_keys($fields),
        $fields,
    ))])->register();
    $page = $this->get('/admin/invoices', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');
    $actual = [];

    foreach (array_keys($fields) as $index => $form) {
        $outcomes = [];

        foreach ([...$expected['fields'][$index]['valid'], ...$expected['fields'][$index]['invalid']] as $value) {
            $errors = $this->postJson('/admin/invoices', ['component' => $form, 'method' => 'submit', 'state' => [$fields[$form]->getName() => $value]])->assertOk()->json('errors');
            $outcomes[$errors === null ? 'valid' : 'invalid'][] = $value;
        }

        $actual['fields'][] = [
            'form' => $form,
            'description' => $expected['fields'][$index]['description'],
            'case' => $fields[$form]->getAttributeCase()?->value,
            'label' => $page[$index]['schema'][0]['props']['label'],
            'valid' => $outcomes['valid'] ?? [],
            'invalid' => $outcomes['invalid'] ?? [],
        ];
    }

    $context = new Context(Request::create('/'));
    $columns = [
        TextColumn::fromAttribute(InvoiceAttribute::Total),
        TextColumn::fromAttribute(InvoiceAttribute::Total)->label('Amount'),
        TextColumn::make('total'),
    ];
    $filters = [SelectFilter::fromAttribute(InvoiceAttribute::Status), TextFilter::fromAttribute(InvoiceAttribute::Country)];

    foreach ($columns as $index => $column) {
        $actual['columns'][] = [
            'description' => $expected['columns'][$index]['description'],
            'case' => $column->getAttributeCase()?->value,
            'label' => $column->getLabel($context),
            'sortable' => $column->getAttribute()->isSortable(),
        ];
    }

    $entry = TextEntry::fromAttribute(InvoiceAttribute::Status);
    $actual['entries'][] = [
        'description' => $expected['entries'][0]['description'],
        'case' => $entry->getAttributeCase()?->value,
        'label' => $entry->getProps($context)['label'],
    ];

    foreach ($filters as $index => $filter) {
        $actual['filters'][] = [
            'description' => $expected['filters'][$index]['description'],
            'case' => $filter->getAttributeCase()?->value,
            'options' => $filter instanceof SelectFilter ? array_keys($filter->getOptions()) : null,
        ];
    }

    expect($actual)->toBe($expected);
});

enum ShippingAttribute: string implements HasAttribute
{
    case Cost = 'cost';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)
            ->label(static fn (Request $request): string => 'Cost in ' . $request->query('currency', 'GBP'))
            ->rules(static fn (Request $request): array => ['max:' . $request->query('limit', 10)]);
    }
}

it("runs an attribute's callbacks for each request and resets an overridden label to the name", function (): void {
    $field = TextInput::fromAttribute(ShippingAttribute::Cost);
    $euros = new Context(Request::create('/?currency=EUR&limit=20'));
    $pounds = new Context(Request::create('/'));

    expect($field->getLabel($euros))->toBe('Cost in EUR')
        ->and($field->getRules($euros))->toContain('max:20')
        ->and($field->getLabel($pounds))->toBe('Cost in GBP')
        ->and($field->getRules($pounds))->toContain('max:10')
        ->and($field->label(null)->getLabel($pounds))->toBe('Cost')
        ->and($field->getAttributeCase())->toBe(ShippingAttribute::Cost);
});

enum TicketAttribute: string implements HasAttribute
{
    case Priority = 'priority';
    case Queue = 'queue';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Priority => Attribute::make($this)->options([
                SelectOption::make('low', 'Low'),
                SelectOption::make('high', 'High'),
                SelectOption::make('legacy', 'Legacy')->disabled(),
            ]),
            self::Queue => Attribute::make($this)->options([
                SelectOption::group('Support', ['billing' => 'Billing']),
            ]),
        };
    }
}

it("filters by an attribute's enabled `SelectOption` choices and offers none for grouped choices", function (): void {
    $priority = SelectFilter::fromAttribute(TicketAttribute::Priority);
    $queue = SelectFilter::fromAttribute(TicketAttribute::Queue);

    expect($priority->getOptions())->toBe(['low' => 'Low', 'high' => 'High'])
        ->and($priority->resolveValue('legacy'))->toBeNull()
        ->and($queue->getOptions())->toBe([])
        ->and($queue->resolveValue('billing'))->toBeNull()
        ->and($queue->getAttributeCase())->toBe(TicketAttribute::Queue);
});
