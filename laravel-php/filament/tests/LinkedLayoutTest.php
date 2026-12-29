<?php

namespace Filament\Tests\LinkedLayout;

use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use LogicException;

use function Filament\Testing\page;

class Order extends Model
{
    public $timestamps = false;

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Individual::class);
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Individual::class, 'recipient_name', 'name');
    }

    public function buyer(): MorphTo
    {
        return $this->morphTo();
    }
}

class Individual extends Model
{
    public $timestamps = false;
}

class Organization extends Model
{
    public $timestamps = false;

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Individual::class);
    }
}

beforeEach(function (): void {
    DB::statement('create table orders (id integer primary key, title text, customer_id integer, recipient_name text, buyer_type text, buyer_id integer)');
    DB::statement('create table individuals (id integer primary key, name text)');
    DB::statement('create table organizations (id integer primary key, name text, contact_id integer)');
});

function registerOrder(Section | Fieldset $layout): void
{
    Panel::make('admin')->pages([Page::make('order')->content([
        Form::make('form')->subject(static fn (): Order | string => Order::first() ?? Order::class)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->protectAgainstConflicts()
            ->schema([TextInput::make('title'), $layout]),
    ])])->register();
}

it('persists a linked layout independently', function (array $case): void {
    if (isset($case['initial'])) {
        Individual::forceCreate(['name' => $case['initial']]);
        Order::forceCreate(['title' => 'Original', 'customer_id' => 1]);
    }
    $policy = ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $case['case'] !== 'deny-' . $operation->value);
    $condition = ($case['omitted'] ?? false) ? ! isset($case['initial']) : static fn (?array $state): bool => filled($state['name'] ?? null);
    registerOrder(Section::make('Customer')
        ->relationship('customer', condition: $condition, persistence: $policy)
        ->hidden($case['case'] === 'hidden')->disabled($case['case'] === 'disabled')
        ->schema([TextInput::make('name')->submitted($case['case'] !== 'excluded')]));
    $form = $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');

    if (isset($case['initial']) && $case['case'] !== 'hidden') {
        expect($form['state']['customer.name'])->toBe($case['initial']);
    }
    $response = $this->postJson('/admin/order', [
        'component' => 'form', 'method' => 'submit', 'editBaseline' => $form['editBaseline'] ?? null,
        'state' => ['title' => 'Changed', ...(($case['omitted'] ?? false) ? [] : ['customer.name' => $case['name']])],
    ]);

    if ($case['denied'] ?? false) {
        $response->assertForbidden();
        expect(Order::first()?->title)->toBe(isset($case['initial']) ? 'Original' : null);
    } else {
        $response->assertOk()->assertJsonStructure(['submitted']);
        expect(Order::sole()->title)->toBe('Changed');
    }
    expect(Order::first()?->customer_id)->toBe($case['linked'] ? 1 : null)
        ->and(Individual::pluck('name')->all())->toBe(isset($case['stored']) ? [$case['stored']] : []);
})->with(static function (): iterable {
    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/linked-layouts.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        yield $case['case'] => [$case];
    }
});

it('only chooses a `MorphTo` type for a missing buyer and clears both columns on unlink', function (): void {
    registerOrder(Fieldset::make('Buyer')
        ->relationship(
            'buyer',
            condition: static fn (Get $get): bool => filled($get('buyer.name')),
            persistence: ModelPersistence::make()->authorizeUsing(static fn (string $subjectType): bool => $subjectType === Organization::class),
            relatedModel: static fn (Get $get): string => $get('title') === 'Company' ? Organization::class : Individual::class,
        )
        ->schema([TextInput::make('name')]));
    $submit = function (string $title, string $name): void {
        $form = $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
        $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit', 'editBaseline' => $form['editBaseline'] ?? null,
            'state' => ['title' => $title, 'buyer.name' => $name]])->assertOk()->assertJsonStructure(['submitted']);
    };
    $submit('Company', 'Acme');
    expect(Order::sole()->buyer)->toBeInstanceOf(Organization::class);
    $submit('Other', 'Acme Ltd');
    expect(Order::sole()->buyer->name)->toBe('Acme Ltd');
    $submit('Other', '');
    expect(Order::sole()->only('buyer_type', 'buyer_id'))->toBe(['buyer_type' => null, 'buyer_id' => null])
        ->and(Organization::sole()->name)->toBe('Acme Ltd');
});

it('edits only existing buyers without a `relatedModel` and rejects a changed morph type with the same ID', function (): void {
    $customers = ModelPersistence::make()->authorizeUsing(static fn (): bool => true);
    registerOrder(Section::make('Buyer')
        ->relationship('buyer', persistence: $customers, relatedModel: Individual::class)
        ->relationship('buyer', persistence: $customers)
        ->schema([TextInput::make('name')]));
    $request = ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Order', 'buyer.name' => 'Grace']];
    $this->postJson('/admin/order', $request)->assertOk()->assertJsonStructure(['submitted']);
    expect(Order::sole()->buyer_id)->toBeNull()->and(Individual::count())->toBe(0);

    $order = Order::sole();
    $order->buyer()->associate(Individual::forceCreate(['name' => 'Ada']));
    $order->save();
    $baseline = fn () => $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $this->postJson('/admin/order', $request + ['editBaseline' => $baseline()])->assertOk()->assertJsonStructure(['submitted']);
    expect(Individual::sole()->name)->toBe('Grace');

    $draft = $baseline();
    $order->buyer()->associate(Organization::forceCreate(['name' => 'Grace']));
    $order->save();
    $request['state']['buyer.name'] = 'Changed';
    $this->postJson('/admin/order', $request + ['editBaseline' => $draft])->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect(Organization::sole()->name)->toBe('Grace');
});

it('uses the same linked layout on a resource create page and edit action', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $this->actingAs(new GenericUser(['id' => 7]));
    $orders = Resource::make(Order::class)->form(Schema::make()->components([
        TextInput::make('title'),
        Section::make('Customer')->relationship('customer', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([TextInput::make('name')]),
    ]))->actions([CreateAction::make()->successRedirectUrl(null), EditAction::make()])
        ->pages(['create' => CreateRecord::route('/new')]);
    Panel::make('admin')->resources([$orders])->pages([
        Page::make('edit-order')->content([$orders->getAction('edit')->subject(static fn (): Order => Order::sole())->getForm()]),
    ])->register();

    page($this, '/admin/orders/new')->fillForm(['title' => 'Order', 'customer.name' => 'Ada'])->submitForm()->assertHasNoFormErrors();
    expect(Order::sole()->customer->name)->toBe('Ada');
    page($this, '/admin/edit-order')->fillForm(['customer.name' => 'Grace'])->submitForm()->assertHasNoFormErrors();
    expect(Order::sole()->customer_id)->toBe(1)->and(Individual::sole()->name)->toBe('Grace');
});

it('only creates a nested contact when submitted under a new morph record', function (bool $submitted): void {
    $policy = ModelPersistence::make()->authorizeUsing(static fn (): bool => true);
    registerOrder(Section::make('Buyer')->relationship('buyer', persistence: $policy, relatedModel: Organization::class)
        ->schema([TextInput::make('name'), Section::make('Contact')->relationship('contact', persistence: $policy)->schema([TextInput::make('name')->key('contactName')->default('Fallback')])]));
    $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk();
    $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit',
        'state' => ['title' => 'Order', 'buyer.name' => 'Acme', ...($submitted ? ['buyer.contact.name' => 'Ada'] : [])]])->assertOk()->assertJsonStructure(['submitted']);
    expect(Order::sole()->buyer->contact_id)->toBe($submitted ? 1 : null)
        ->and(Individual::pluck('name')->all())->toBe($submitted ? ['Ada'] : []);
})->with([true, false]);

it('keeps the same recipient linked when editing its owner key', function (): void {
    $recipient = Individual::forceCreate(['name' => 'Ada']);
    Order::forceCreate(['title' => 'Order', 'recipient_name' => 'Ada']);
    registerOrder(Section::make('Recipient')->relationship('recipient', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
        ->schema([TextInput::make('name')]));
    page($this, '/admin/order')->fillForm(['recipient.name' => 'Grace'])->submitForm()->assertHasNoFormErrors();
    expect(Order::sole()->recipient_name)->toBe('Grace')->and(Order::sole()->recipient->is($recipient))->toBeTrue();

    $baseline = $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit', 'editBaseline' => $baseline,
        'state' => ['title' => 'Changed', 'recipient.name' => '']]))->toThrow(SaveRejectedException::class);
    expect(Order::sole()->recipient_name)->toBe('Grace')->and($recipient->fresh()->name)->toBe('Grace');
});

it('does not replace a stored link missing from the resolved parent', function (): void {
    Individual::forceCreate(['name' => 'Ada']);
    Order::forceCreate(['title' => 'Original', 'customer_id' => 1]);
    Panel::make('admin')->pages([Page::make('order')->content([
        Form::make('form')->subject(static fn (): Order => Order::select('id', 'title')->sole())
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([TextInput::make('title'), Section::make('Customer')
                ->relationship('customer', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
                ->schema([TextInput::make('name')])]),
    ])])->register();
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit',
        'state' => ['title' => 'Changed', 'customer.name' => 'Grace']]))->toThrow(SaveRejectedException::class);
    expect(Order::sole()->title)->toBe('Original')->and(Individual::sole()->name)->toBe('Ada');
});

it('requires explicit linked record authorization', function (): void {
    registerOrder(Section::make('Customer')->relationship('customer')->schema([TextInput::make('name')]));
    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/admin/order', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'explicit authorization');
});

it('checks customer read access before filling or unlinking an existing customer', function (): void {
    Individual::forceCreate(['name' => 'Ada']);
    $order = Order::forceCreate(['customer_id' => 1]);
    Panel::make('admin')->pages([Page::make('order')->content([
        Form::make('form')->subject($order)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([
                Section::make('Customer')->relationship(
                    'customer',
                    condition: false,
                    persistence: ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $operation !== Operation::Read),
                )
                    ->schema([TextInput::make('name')]),
            ]),
    ])])->register();
    $this->get('/admin/order', ['X-Inertia' => 'true'])->assertForbidden();
    $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit', 'state' => ['customer.name' => '']])->assertForbidden();
    expect(Order::sole()->customer_id)->toBe(1);
});

it('does not edit a linked customer when the section is disabled, even if a field opts in', function (): void {
    Individual::forceCreate(['name' => 'Ada']);
    Order::forceCreate(['customer_id' => 1]);
    registerOrder(Section::make('Customer')->disabled()
        ->relationship('customer', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
        ->schema([TextInput::make('name')->submittedWhenDisabled()]));
    $baseline = $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit', 'editBaseline' => $baseline,
        'state' => ['title' => 'Changed', 'customer.name' => 'Grace']])->assertOk()->assertJsonStructure(['submitted']);
    expect(Order::sole()->title)->toBe('Changed')->and(Individual::sole()->name)->toBe('Ada');
});

it('rolls back both inserts if the parent rejects the link', function (bool $silent): void {
    if ($silent) {
        DB::statement('create trigger reject_link before update of customer_id on orders begin select raise(ignore); end');
    } else {
        Order::updating(static fn (): bool => false);
    }
    registerOrder(Section::make('Customer')->relationship('customer', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
        ->schema([TextInput::make('name')]));
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Order', 'customer.name' => 'Ada']]))
        ->toThrow(SaveRejectedException::class);
    expect(Order::count())->toBe(0)->and(Individual::count())->toBe(0);
})->with([false, true]);
