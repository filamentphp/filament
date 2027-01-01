<?php

namespace Filament\Tests\OwnedMorphRecord;

use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use LogicException;

class Order extends Model
{
    public $timestamps = false;

    public function address(): MorphOne
    {
        return $this->morphOne(Address::class, 'addressable');
    }

    public function contacts(): MorphMany
    {
        return $this->morphMany(Contact::class, 'contactable');
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(Address::class, 'taggable');
    }
}

class Supplier extends Model
{
    public $timestamps = false;
}

class Address extends Model
{
    public $timestamps = false;
}

class Contact extends Model
{
    public $timestamps = false;
}

beforeEach(function (): void {
    Relation::morphMap(['order' => Order::class, 'supplier' => Supplier::class]);
    DB::statement('create table orders (id integer primary key, title text)');
    DB::statement('create table suppliers (id integer primary key, name text)');
    DB::statement('create table addresses (id integer primary key, addressable_type text not null, addressable_id integer not null, street text)');
    DB::statement('create table contacts (id integer primary key, contactable_type text not null, contactable_id integer not null, name text, position integer)');
    DB::table('suppliers')->insert(['id' => 1, 'name' => 'Acme']);
    DB::table('addresses')->insert(['addressable_type' => 'supplier', 'addressable_id' => 1, 'street' => 'Supplier Street']);
    DB::table('contacts')->insert(['contactable_type' => 'supplier', 'contactable_id' => 1, 'name' => 'Sam', 'position' => 1]);
});

afterEach(function (): void {
    Relation::$morphMap = [];
});

function registerOrderForm(Section | Repeater ...$components): void
{
    Panel::make('admin')->pages([Page::make('order')->content([
        Form::make('form')->subject(static fn (): Order | string => Order::first() ?? Order::class)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->protectAgainstConflicts()
            ->schema([TextInput::make('title'), ...$components]),
    ])])->register();
}

it('saves owned records through morph-one and morph-many relationships', function (array $case): void {
    if ($case['order'] ?? true) {
        DB::table('orders')->insert(['id' => 1, 'title' => 'Original']);
    }

    if (isset($case['initial']['address'])) {
        DB::table('addresses')->insert(['addressable_type' => 'order', 'addressable_id' => 1, 'street' => $case['initial']['address']]);
    }

    foreach ($case['initial']['contacts'] ?? [] as $index => $name) {
        DB::table('contacts')->insert(['contactable_type' => 'order', 'contactable_id' => 1, 'name' => $name, 'position' => $index + 1]);
    }
    $policy = static fn () => ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $case['case'] !== 'deny-' . $operation->value);
    registerOrderForm(
        Section::make('Address')
            ->relationship('address', condition: static fn (?array $state): bool => filled($state['street'] ?? null), persistence: $policy())
            ->schema([TextInput::make('street'), ...(($case['submit']['forgeParent'] ?? false) ? [TextInput::make('addressable_type')] : [])]),
        Repeater::make('contacts')
            ->relationship(persistence: $policy())
            ->orderColumn('position')
            ->schema([TextInput::make('name'), ...(($case['submit']['forgeParent'] ?? false) ? [TextInput::make('contactable_type')] : [])]),
    );
    $form = $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');

    if (isset($case['initial']['address'])) {
        expect($form['state']['address.street'])->toBe($case['initial']['address']);
    }
    $state = ['title' => 'Changed'];

    if (array_key_exists('address', $case['submit'])) {
        $state['address.street'] = $case['submit']['address'];

        if ($case['submit']['forgeParent'] ?? false) {
            $state['address.addressable_type'] = 'supplier';
        }
    }

    if (array_key_exists('contacts', $case['submit'])) {
        $state['contacts'] = array_map(strval(...), array_keys($case['submit']['contacts']));

        foreach ($case['submit']['contacts'] as $index => $contact) {
            $state += [...(isset($contact['record']) ? ["contacts.{$index}._record" => $contact['record']] : []), "contacts.{$index}.name" => $contact['name']];

            if ($case['submit']['forgeParent'] ?? false) {
                $state["contacts.{$index}.contactable_type"] = 'supplier';
            }
        }
    }
    $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit', 'editBaseline' => $form['editBaseline'] ?? null, 'state' => $state])
        ->assertStatus($case['status'] ?? 200);
    $order = Order::first();

    expect($order?->title)->toBe(isset($case['status']) ? (($case['order'] ?? true) ? 'Original' : null) : 'Changed')
        ->and(DB::table('addresses')->where('addressable_type', 'supplier')->pluck('street', 'id')->all())->toBe([1 => 'Supplier Street'])
        ->and(DB::table('contacts')->where('contactable_type', 'supplier')->pluck('name', 'id')->all())->toBe([1 => 'Sam'])
        ->and(DB::table('addresses')->where('addressable_type', '!=', 'supplier')->whereNot(static fn ($query) => $query->where('addressable_type', 'order')->where('addressable_id', 1))->count())->toBe(0)
        ->and(DB::table('contacts')->where('contactable_type', '!=', 'supplier')->whereNot(static fn ($query) => $query->where('contactable_type', 'order')->where('contactable_id', 1))->count())->toBe(0);

    if (array_key_exists('address', $case)) {
        expect($order?->address?->street)->toBe($case['address']);
    }

    if (isset($case['addressRecord'])) {
        expect($order->address->getKey())->toBe($case['addressRecord']);
    }

    if (array_key_exists('contacts', $case)) {
        expect($order?->contacts()->orderBy('position')->pluck('name')->all() ?? [])->toBe($case['contacts']);
    }
})->with(static function (): iterable {
    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/owned-morph-records.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        yield $case['case'] => [$case];
    }
});

it('keeps records of another parent out of a morph-many repeater when `modifyQueryUsing()` adds `orWhere()`', function (): void {
    DB::table('orders')->insert(['id' => 1, 'title' => 'Original']);
    DB::table('contacts')->insert(['contactable_type' => 'order', 'contactable_id' => 1, 'name' => 'Ada', 'position' => 1]);
    registerOrderForm(Repeater::make('contacts')
        ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
            ->modifyQueryUsing(static fn (MorphMany $query) => $query->where('name', 'Ada')->orWhere('name', 'Sam')))
        ->schema([TextInput::make('name')]));
    $form = $this->get('/admin/order', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');

    expect($form['state']['contacts'])->toHaveCount(1)
        ->and($form['state']['contacts.0.name'])->toBe('Ada');
    $this->postJson('/admin/order', ['component' => 'form', 'method' => 'submit', 'editBaseline' => $form['editBaseline'], 'state' => ['title' => 'Changed', 'contacts' => []]])
        ->assertOk();
    expect(DB::table('contacts')->pluck('name')->all())->toBe(['Sam']);
});

it('reports a relationship that a layout or repeater cannot save', function (Section | Repeater $component, string $message): void {
    DB::table('orders')->insert(['id' => 1, 'title' => 'Original']);
    registerOrderForm($component);

    expect(fn () => $this->withoutExceptionHandling()->get('/admin/order', ['X-Inertia' => 'true']))->toThrow(LogicException::class, $message);
})->with([
    'morph-many on a section' => [fn (): Section => Section::make()->relationship('contacts')->schema([TextInput::make('name')]), 'a layout requires HasOne, MorphOne, BelongsTo or MorphTo'],
    'morph-one on a repeater' => [fn (): Repeater => Repeater::make('address')->relationship()->schema([TextInput::make('street')]), 'A collection requires HasMany or MorphMany'],
    'morph-to-many' => [fn (): Repeater => Repeater::make('tags')->relationship()->schema([TextInput::make('street')]), 'HasOne, HasMany, MorphOne, MorphMany, BelongsTo or MorphTo return type'],
]);
