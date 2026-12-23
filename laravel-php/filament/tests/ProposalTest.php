<?php

namespace Filament\Tests\Proposals;

use Closure;
use Filament\Actions\Action;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Facades\FilamentHistory;
use Filament\Forms\Components\TextInput;
use Filament\History\Tracking;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Proposals\Operation;
use Filament\Proposals\Proposals;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Timeline;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use LogicException;

class Member extends User implements HasTenants
{
    public $timestamps = false;

    public function canAccessTenant(Model $tenant): bool
    {
        return true;
    }

    public function getTenants(Panel $panel): array
    {
        return Organization::all()->all();
    }
}

class Organization extends Model {}

class Product extends Model
{
    public $timestamps = false;
}

enum ProductAttribute: string implements HasAttribute
{
    case Price = 'price';
    case Stock = 'stock';

    public function getAttribute(): Attribute
    {
        $hidden = $this === self::Stock;

        return Attribute::make($this)->authorizeView(static fn (): Response => ! $hidden || ! config('testing.hideStock') ? Response::allow() : Response::deny());
    }
}

class CorrectProduct
{
    public function __invoke(Product $product, array $data): void
    {
        $product->price = (int) $data['price'];
        $product->stock = (int) $data['stock'];
        $product->saveOrFail();
    }
}

beforeEach(function (): void {
    (require __DIR__ . '/../database/stubs/create_filament_proposals.php.stub')->up();
    (require __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php')->up();
    FilamentHistory::observe(Product::class, Tracking::make()->fields(['price', 'stock']));
    DB::statement('create table members (id integer primary key, name text, role text)');
    DB::statement('create table products (id integer primary key, price integer, stock integer)');
    DB::table('products')->insert(['id' => 1, 'price' => 89, 'stock' => 24]);
    config(['auth.providers.users.model' => Member::class]);
    $this->support = Member::forceCreate(['name' => 'Maya', 'role' => 'support']);
    $this->manager = Member::forceCreate(['name' => 'Alex', 'role' => 'manager']);

    $products = Resource::make(Product::class)->actions([
        Action::make('correct')
            ->schema([
                TextInput::make('price')->required(),
                TextInput::make('stock')->required(),
            ])
            ->proposals(Proposals::make([ProductAttribute::Price, ProductAttribute::Stock])
                ->authorizeUsing(static fn (Member $user, Operation $operation): Response => match ($operation) {
                    Operation::Suggest => $user->role === 'support' ? Response::allow() : Response::deny(),
                    Operation::View => Response::allow(),
                    Operation::Dismiss, Operation::Apply => $user->role === 'manager' ? Response::allow() : Response::deny('Only managers can review suggestions.'),
                }))
            ->action(CorrectProduct::class),
    ]);

    $this->productPage = static fn (): Page => Page::make('product')->content([
        Section::make()->key('product')->subject(static fn (): Product => Product::query()->findOrFail(1))->schema([
            $products->getAction('correct')->suggest(),
            Timeline::make()->sources([Proposals::forRecord($products)]),
            // Managers can also correct the product directly.
            $products->getAction('correct'),
        ]),
    ]);
    $this->products = $products;
    Panel::make('staff')->resources([$products])->pages([($this->productPage)()])->register();
    $this->path = '/staff/product';

    // A tenant panel signs the URL that runs component methods.
    $this->methodsUrl = fn (): string => $this->get($this->path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->page = fn () => $this->get($this->path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    $this->suggest = function (array $state, ?Closure $whileOpen = null) {
        $opened = $this->postJson(($this->methodsUrl)(), [
            'component' => 'product.correctSuggestion', 'method' => 'prepareSurface',
            'arguments' => ['surface' => 'modal', 'mount' => (object) []],
        ]);

        if (! $opened->isOk()) {
            return $opened;
        }

        $whileOpen?->__invoke();

        return $this->postJson(($this->methodsUrl)(), [
            'component' => 'product.correctSuggestion', 'method' => 'applySurface',
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
                'component' => 'suggestion', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
                'editBaseline' => $opened->json('result.schema.0.props.editBaseline'),
            ]],
        ]);
    };
    $this->review = fn (string $scope, string $id) => $this->postJson(($this->methodsUrl)(), [
        'component' => 'product.timeline', 'method' => 'prepareSurface',
        'arguments' => ['surface' => 'applyProposal', 'mount' => ['scope' => $scope, 'proposal' => $id]],
    ]);
    $this->apply = fn (string $scope, string $id, array $state, string $baseline, array $resolutions = []) => $this->postJson(($this->methodsUrl)(), [
        'component' => 'product.timeline', 'method' => 'applySurface',
        'arguments' => ['surface' => 'applyProposal', 'key' => 'applyProposal', 'mount' => ['scope' => $scope, 'proposal' => $id], 'request' => [
            'component' => 'proposal', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
            'editBaseline' => $baseline, ...($resolutions === [] ? [] : ['resolutions' => $resolutions]),
        ]],
    ]);
});

function suggestAndOpen(object $test, array $state): array
{
    $test->actingAs($test->support);
    ($test->suggest)($state)->assertOk();
    $test->actingAs($test->manager);
    $source = ($test->page)()[1]['props']['sources'][0];
    $id = $source['entries'][0]['id'];

    return [$source['props']['scope'], $id];
}

function reviewForm(object $test, string $scope, string $id): array
{
    return ($test->review)($scope, $id)->assertOk()->json('result.schema.0.props');
}

it('applies only the reviewed change and keeps edits made since the suggestion', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/proposals.json'), true, flags: JSON_THROW_ON_ERROR);
    [$scope, $id] = suggestAndOpen($this, $case['suggestion']);
    expect(DB::table('products')->first())->toEqual((object) ['id' => 1, ...$case['record']]);

    DB::table('products')->update($case['laterEdit']);
    $form = reviewForm($this, $scope, $id);
    expect($form['state'])->toBe(['price' => $case['suggestion']['price'], 'stock' => (string) $case['laterEdit']['stock']])
        ->and($form['baselineState'])->toBe(['price' => (string) $case['record']['price'], 'stock' => (string) $case['laterEdit']['stock']]);

    ($this->apply)($scope, $id, $form['state'], $form['editBaseline'])->assertOk()
        ->assertJsonPath('notifications.0.title', $case['notifications']['apply']);
    expect(DB::table('products')->first())->toEqual((object) ['id' => 1, ...$case['applied']])
        ->and(DB::table('filament_proposals')->value('status'))->toBe('applied');
    $history = json_decode(DB::table('filament_history')->sole()->payload, true);
    expect($history['source'])->toBe('proposal')
        ->and($history['requestedBy'])->toMatchArray(['kind' => 'user', 'name' => (string) $this->support->id])
        ->and($history['performedBy'])->toMatchArray(['kind' => 'user', 'name' => (string) $this->manager->id])
        ->and($history['fields'])->toBe([['name' => 'price', 'before' => 89, 'after' => 79]]);

    ($this->apply)($scope, $id, $form['state'], $form['editBaseline'])->assertStatus(409);
    expect(($this->page)()[1]['props']['sources'][0]['entries'][0]['data'])->toMatchArray(['status' => 'applied', 'decidedBy' => 'Alex', 'canApply' => false]);
});

it('shows a conflict when the suggested value changed since the suggestion or during review', function (bool $duringReview): void {
    [$scope, $id] = suggestAndOpen($this, ['price' => '79', 'stock' => '24']);

    if (! $duringReview) {
        DB::table('products')->update(['price' => 85]);
        expect(($this->page)()[1]['props']['sources'][0]['entries'][0]['data']['fields'][0])
            ->toMatchArray(['original' => 89, 'suggested' => '79', 'current' => 85]);
    }

    $form = reviewForm($this, $scope, $id);

    if ($duringReview) {
        DB::table('products')->update(['price' => 85]);
    }

    $conflict = ($this->apply)($scope, $id, $form['state'], $form['editBaseline'])->assertOk()->json('result.conflict.fields');
    expect($conflict)->toHaveCount(1)
        ->and($conflict[0])->toMatchArray(['path' => 'price', 'saved' => 85, 'draft' => '79'])
        ->and(DB::table('products')->value('price'))->toBe(85)
        ->and(DB::table('filament_proposals')->value('status'))->toBe('open');

    ($this->apply)($scope, $id, $form['state'], $form['editBaseline'], ['price' => ['token' => $conflict[0]['token'], 'choice' => 'draft']])->assertOk();
    expect(DB::table('products')->first())->toEqual((object) ['id' => 1, 'price' => 79, 'stock' => 24]);
})->with(['since the suggestion' => false, 'during review' => true]);

it('checks suggesting, reviewing, dismissing and applying separately', function (): void {
    $this->actingAs($this->manager);
    expect(($this->page)()[0]['hidden'] ?? false)->toBeTrue();
    ($this->suggest)(['price' => '1', 'stock' => '24'])->assertNotFound();

    [$scope, $id] = suggestAndOpen($this, ['price' => '79', 'stock' => '24']);
    $this->actingAs($this->support);
    expect(($this->page)()[1]['props']['sources'][0]['entries'][0]['data'])->toMatchArray(['canApply' => false, 'canDismiss' => false]);
    ($this->review)($scope, $id)->assertForbidden();
    $this->postJson(($this->methodsUrl)(), ['component' => 'product.timeline', 'method' => 'proposals:dismiss', 'arguments' => ['scope' => $scope, 'proposal' => $id]])->assertForbidden();
    ($this->suggest)(['price' => '89', 'stock' => '24'])->assertOk()->assertJsonPath('result.errors.price', 'Change at least one value to suggest.');

    $this->actingAs($this->manager);
    $this->postJson(($this->methodsUrl)(), ['component' => 'product.timeline', 'method' => 'proposals:dismiss', 'arguments' => ['scope' => 'other', 'proposal' => $id]])->assertNotFound();
    $this->postJson(($this->methodsUrl)(), ['component' => 'product.timeline', 'method' => 'proposals:dismiss', 'arguments' => ['scope' => $scope, 'proposal' => $id]])
        ->assertOk()->assertJsonPath('notifications.0.title', 'Suggestion dismissed');
    expect(DB::table('products')->value('price'))->toBe(89)
        ->and(DB::table('filament_proposals')->value('status'))->toBe('dismissed');
    ($this->review)($scope, $id)->assertStatus(409);
});

it('shows suggestions only to people who can view every suggested attribute', function (): void {
    config(['testing.hideStock' => true]);
    $this->actingAs($this->support);
    expect(($this->page)()[0]['hidden'] ?? false)->toBeTrue();
    ($this->suggest)(['price' => '79', 'stock' => '24'])->assertNotFound();

    config(['testing.hideStock' => false]);
    [$scope, $id] = suggestAndOpen($this, ['price' => '79', 'stock' => '24']);
    config(['testing.hideStock' => true]);
    expect(($this->page)()[1]['props']['sources'][0]['entries'][0]['data'])
        ->toMatchArray(['hiddenFields' => 0, 'canApply' => false, 'canDismiss' => true])
        ->and(($this->page)()[1]['props']['sources'][0]['entries'][0]['data']['fields'])->toHaveCount(1);
    ($this->review)($scope, $id)->assertForbidden();
});

it('rejects proposals on an action that requires a read identifier', function (): void {
    Resource::make(Product::class)->readIdentifierUsing(static fn (Product $record): string => (string) $record->price)->actions([
        Action::make('correct')
            ->schema([TextInput::make('price'), TextInput::make('stock')])
            ->requiresReadIdentifier()
            ->proposals(Proposals::make([ProductAttribute::Price, ProductAttribute::Stock])->authorizeUsing(static fn (): bool => true))
            ->action(CorrectProduct::class),
    ])->getAction('correct');
})->throws(LogicException::class, 'An action with proposals can\'t require a read identifier.');

it('requires `authorizeUsing()` when registering an action with proposals', function (): void {
    Resource::make(Product::class)->actions([
        Action::make('correct')
            ->schema([TextInput::make('price'), TextInput::make('stock')])
            ->proposals(Proposals::make([ProductAttribute::Price, ProductAttribute::Stock]))
            ->action(CorrectProduct::class),
    ])->getAction('correct');
})->throws(LogicException::class, 'Proposals require `authorizeUsing()`.');

it('keeps edits saved while the suggestion form is open', function (): void {
    $this->actingAs($this->support);
    ($this->suggest)(['price' => '79', 'stock' => '24'], static fn () => DB::table('products')->update(['stock' => 30]))->assertOk();

    $proposal = DB::table('filament_proposals')->sole();
    expect(json_decode($proposal->changes, true))->toBe(['price' => '79'])
        ->and(json_decode($proposal->original, true))->toBe(['price' => 89, 'stock' => 30]);
});

it('keeps suggestions within their tenant', function (): void {
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::table('organizations')->insert([['id' => 1, 'slug' => 'north'], ['id' => 2, 'slug' => 'south']]);
    // Every tenant shares the product.
    Panel::make('teams')->tenant(Organization::class, slugAttribute: 'slug')->resources([$this->products->scopeToTenant(false)])->pages([($this->productPage)()])->register();
    $this->path = '/teams/north/product';
    [$scope, $id] = suggestAndOpen($this, ['price' => '79', 'stock' => '24']);

    $this->path = '/teams/south/product';
    $source = ($this->page)()[1]['props']['sources'][0];
    expect($source['props']['scope'])->not->toBe($scope)
        ->and($source['entries'])->toBe([]);
    $this->postJson(($this->methodsUrl)(), ['component' => 'product.timeline', 'method' => 'proposals:dismiss', 'arguments' => ['scope' => $scope, 'proposal' => $id]])->assertNotFound();
    ($this->review)($scope, $id)->assertNotFound();
    expect(DB::table('filament_proposals')->value('status'))->toBe('open');
});
