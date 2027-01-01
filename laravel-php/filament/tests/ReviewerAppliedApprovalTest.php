<?php

namespace Filament\Tests\ReviewerAppliedApprovals;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\Approval;
use Filament\Actions\Approvals;
use Filament\Facades\FilamentHistory;
use Filament\Forms\Components\TextInput;
use Filament\History\Tracking;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Inbox;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Timeline;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

    protected function casts(): array
    {
        return ['details' => 'json'];
    }
}

class RestorableProduct extends Product
{
    use SoftDeletes;

    protected $table = 'products';
}

class CorrectProduct
{
    /** @param array<string, mixed> $data */
    public function __invoke(Product $product, array $data, Member $user, Action $action): void
    {
        abort_unless($user->role === 'manager', 403);

        $product->price = (int) $data['price'];
        $product->stock = (int) $data['stock'];
        $product->saveOrFail();

        if ($exception = config('testing.correctionException')) {
            throw $exception;
        }

        if (config('testing.publicationFailed')) {
            $action->partialSuccess('Saved without publishing.');
        }
    }
}

beforeEach(function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    (require __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php')->up();
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/reviewer-applied.json'), true, flags: JSON_THROW_ON_ERROR);
    FilamentHistory::observe(Product::class, Tracking::make()->fields(['price', 'stock']));
    DB::statement('create table members (id integer primary key, name text, role text)');
    DB::statement('create table products (id integer primary key, price integer, stock integer)');
    DB::table('products')->insert(['id' => 1, ...$this->case['record']]);
    config(['auth.providers.users.model' => Member::class]);
    $this->support = Member::forceCreate(['name' => 'Maya', 'role' => 'support']);
    $this->manager = Member::forceCreate(['name' => 'Alex', 'role' => 'manager']);

    $products = Resource::make(Product::class)
        ->attributes([
            Attribute::make('price'),
            Attribute::make('stock')->readable(static fn (): bool => ! config('testing.hideStock')),
        ])
        ->actions([
            Action::make('correct')
                ->disabled(static fn (): bool => (bool) config('testing.disableCorrections'))
                ->schema([
                    TextInput::make('price')->required(),
                    TextInput::make('stock')->required(),
                ])
                ->requiresApproval(
                    Approval::make()
                        ->sharedAcrossPanels(['teams', 'reviews'])
                        ->appliedByReviewer()
                        ->authorizeRequestUsing(static fn (Member $user): bool => $user->role === 'support')
                        ->authorizeDecisionUsing(static fn (Member $user): Response => $user->role === 'manager' ? Response::allow() : Response::deny())
                        ->authorizeViewUsing(static fn (Member $user): bool => $user->role === 'viewer')
                        ->authorizeDirectRunUsing(static fn (Member $user): bool => $user->role === 'manager'),
                )
                ->action(CorrectProduct::class),
        ]);

    $this->productPage = static fn (): Page => Page::make('product')->content([
        Section::make()->key('product')->subject(static fn (): Product => Product::query()->findOrFail(1))->schema([
            $products->getAction('correct'),
            Timeline::make()->sources([Approvals::forRecord($products)]),
        ]),
    ]);
    $this->products = $products;
    Panel::make('staff')->resources([$products])->pages([($this->productPage)(), Page::make('inbox')->content([Inbox::make()->sources([Approvals::inbox($products)])])])->register();
    $this->path = '/staff/product';

    // A tenant panel signs the URL that runs component methods.
    $this->methodsUrl = fn (): string => $this->get($this->path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->page = fn () => $this->get($this->path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    $this->entries = fn (): array => ($this->page)()[1]['props']['sources'][0]['entries'];
    $this->correct = function (array $state, ?Closure $whileOpen = null, array $mount = []) {
        $opened = $this->postJson(($this->methodsUrl)(), [
            'component' => 'product.correct', 'method' => 'prepareSurface',
            'arguments' => ['surface' => 'modal', 'mount' => (object) $mount],
        ]);

        if (! $opened->isOk()) {
            return $opened;
        }

        $whileOpen?->__invoke();

        return $this->postJson(($this->methodsUrl)(), [
            'component' => 'product.correct', 'method' => 'applySurface',
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) $mount, 'request' => [
                'component' => 'form', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
                'editBaseline' => $opened->json('result.schema.0.props.editBaseline'),
            ]],
        ]);
    };
    $this->decide = fn (string $id, string $decision) => $this->postJson(($this->methodsUrl)(), [
        'component' => 'product.timeline', 'method' => 'approvals:decide',
        'arguments' => ['id' => $id, 'decision' => $decision, 'explanation' => 'Check the price.'],
    ]);
    $this->review = fn (string $id) => $this->postJson(($this->methodsUrl)(), [
        'component' => 'product.timeline', 'method' => 'prepareSurface',
        'arguments' => ['surface' => 'applyApproval', 'mount' => ['id' => $id, 'explanation' => 'Price verified.']],
    ]);
    $this->apply = fn (string $id, array $state, string $baseline, array $resolutions = []) => $this->postJson(($this->methodsUrl)(), [
        'component' => 'product.timeline', 'method' => 'applySurface',
        'arguments' => ['surface' => 'applyApproval', 'key' => 'applyApproval', 'mount' => ['id' => $id, 'explanation' => 'Price verified.'], 'request' => [
            'component' => 'approval', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
            'editBaseline' => $baseline, ...($resolutions === [] ? [] : ['resolutions' => $resolutions]),
        ]],
    ]);
});

/** @param ?array<string, mixed> $state */
function requestCorrection(object $test, ?array $state = null): string
{
    $test->actingAs($test->support);
    ($test->correct)($state ?? $test->case['suggestion'])->assertOk()
        ->assertJsonPath('notifications.0.id', $test->case['notifications']['requestId'])
        ->assertJsonPath('notifications.0.title', $test->case['notifications']['request']);
    $test->actingAs($test->manager);

    return ($test->entries)()[0]['id'];
}

/** @return array<string, mixed> */
function reviewForm(object $test, string $id): array
{
    return ($test->review)($id)->assertOk()->json('result.schema.0.props');
}

it('approves and applies the change once as the reviewer, keeping unrelated edits', function (): void {
    $case = $this->case;
    $this->actingAs($this->support);
    expect(($this->page)()[0]['surfaces']['modal']['props']['submitActionLabel'])->toBe('Request approval');
    $id = requestCorrection($this);
    expect(DB::table('products')->first())->toEqual((object) ['id' => 1, ...$case['record']])
        ->and(($this->entries)()[0]['data'])->toMatchArray(['status' => 'pending', 'canDecide' => true, 'canApply' => true, 'canRun' => false]);

    DB::table('products')->update($case['laterEdit']);
    $form = reviewForm($this, $id);
    expect($form['state'])->toBe(['price' => $case['suggestion']['price'], 'stock' => (string) $case['laterEdit']['stock']])
        ->and($form['baselineState'])->toBe(['price' => (string) $case['record']['price'], 'stock' => (string) $case['laterEdit']['stock']]);

    ($this->apply)($id, $form['state'], $form['editBaseline'])->assertOk()
        ->assertJsonPath('notifications.0.title', $case['notifications']['apply']);
    expect(DB::table('products')->first())->toEqual((object) ['id' => 1, ...$case['applied']])
        ->and(DB::table('filament_approval_rounds')->sole()->outcome)->toBe('success');
    $history = json_decode(DB::table('filament_history')->sole()->payload, true);
    expect($history)->toMatchArray(['source' => 'approval', 'group' => $id])
        ->and($history['requestedBy'])->toMatchArray(['kind' => 'user', 'name' => (string) $this->support->id])
        ->and($history['performedBy'])->toMatchArray(['kind' => 'user', 'name' => (string) $this->manager->id])
        ->and($history['fields'])->toBe([['name' => 'price', 'before' => 89, 'after' => 79]]);

    ($this->apply)($id, $form['state'], $form['editBaseline'])->assertStatus(409);
    $this->actingAs($this->support);
    expect(($this->entries)()[0]['data'])->toMatchArray([
        'status' => 'approved', 'requester' => 'Maya', 'reviewer' => 'Alex', 'explanation' => 'Price verified.',
        'outcome' => 'success', 'canApply' => false, 'canDecide' => false, 'canRun' => false,
    ]);
    $this->postJson(($this->methodsUrl)(), ['component' => 'product.timeline', 'method' => 'approvals:run', 'arguments' => ['id' => $id]])->assertStatus(409);
});

it('keeps the requested and reviewed values on the same round when the reviewer edits the form', function (): void {
    $id = requestCorrection($this);
    ($this->decide)($id, 'approve')->assertStatus(409);
    $form = reviewForm($this, $id);
    $reviewed = ['price' => '81', 'stock' => '24'];
    ($this->apply)($id, $reviewed, $form['editBaseline'])->assertOk();

    $round = DB::table('filament_approval_rounds')->sole();
    $snapshot = json_decode($round->snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($round->id)->toBe($id)
        ->and($round->decision)->toBe('approved')
        ->and($snapshot['original'])->toBe($this->case['record'])
        ->and($snapshot['input'])->toBe(['price' => '79'])
        ->and($snapshot['reviewed'])->toBe($reviewed)
        ->and(($this->entries)()[0]['data']['fields'][0])->toMatchArray(['suggested' => '79', 'reviewed' => '81'])
        ->and(DB::table('products')->value('price'))->toBe(81);
});

it('keeps the approval and rolls back the edit when the handler fails', function (): void {
    $id = requestCorrection($this);
    $form = reviewForm($this, $id);
    config(['testing.correctionException' => new ActionFailed('The price could not be published.')]);

    ($this->apply)($id, $form['state'], $form['editBaseline'])->assertOk()
        ->assertJsonPath('notifications.0.title', 'The price could not be published.');

    expect(DB::table('products')->value('price'))->toBe($this->case['record']['price'])
        ->and(($this->entries)()[0]['data'])->toMatchArray(['status' => 'approved', 'outcome' => 'failure', 'canApply' => false]);
});

it('keeps the edit and reports partial success when the handler reports it', function (): void {
    $id = requestCorrection($this);
    $form = reviewForm($this, $id);
    config(['testing.publicationFailed' => true]);

    ($this->apply)($id, $form['state'], $form['editBaseline'])->assertOk()->assertJsonPath('notifications.0.title', 'Saved without publishing.');
    expect(DB::table('products')->value('price'))->toBe(79)
        ->and(($this->entries)()[0]['data'])->toMatchArray(['status' => 'approved', 'outcome' => 'partialSuccess', 'canApply' => false]);
});

it('leaves the outcome unknown after an unexpected error during an approved edit', function (): void {
    $id = requestCorrection($this);
    $form = reviewForm($this, $id);
    config(['testing.correctionException' => new RuntimeException('Lost the connection to the publisher.')]);

    ($this->apply)($id, $form['state'], $form['editBaseline'])->assertServerError();
    expect(DB::table('products')->value('price'))->toBe($this->case['record']['price'])
        ->and(($this->entries)()[0]['data'])->toMatchArray(['status' => 'approved', 'outcome' => 'unknown', 'canApply' => false]);
});

it('rechecks the action when applying an open review', function (): void {
    $id = requestCorrection($this);
    $form = reviewForm($this, $id);
    config(['testing.disableCorrections' => true]);

    ($this->apply)($id, $this->case['suggestion'], $form['editBaseline'])->assertForbidden();
    expect(($this->entries)()[0]['data'])->toMatchArray(['status' => 'pending', 'canApply' => false]);
});

it('shows a conflict when the requested field changed before or during review', function (bool $duringReview): void {
    $id = requestCorrection($this);

    if (! $duringReview) {
        DB::table('products')->update(['price' => 85]);
        expect(($this->entries)()[0]['data']['fields'][0])
            ->toMatchArray(['original' => 89, 'suggested' => '79', 'current' => 85]);
    }

    $form = reviewForm($this, $id);

    if ($duringReview) {
        DB::table('products')->update(['price' => 85]);
    }

    $conflict = ($this->apply)($id, $form['state'], $form['editBaseline'])->assertOk()->json('result.conflict.fields');
    expect($conflict)->toHaveCount(1)
        ->and($conflict[0])->toMatchArray(['path' => 'price', 'saved' => 85, 'draft' => '79'])
        ->and(DB::table('products')->value('price'))->toBe(85)
        ->and(DB::table('filament_approval_rounds')->sole()->decision)->toBeNull();

    ($this->apply)($id, $form['state'], $form['editBaseline'], ['price' => ['token' => $conflict[0]['token'], 'choice' => 'draft']])->assertOk();
    expect(DB::table('products')->first())->toEqual((object) ['id' => 1, 'price' => 79, 'stock' => 24]);
})->with(['before review' => false, 'during review' => true]);

it('runs the same action directly for an authorized manager', function (): void {
    $this->actingAs($this->manager);
    expect(($this->page)()[0]['surfaces']['modal']['props']['submitActionLabel'])->toBe('Submit');
    ($this->correct)($this->case['suggestion'])->assertOk();
    expect(DB::table('products')->value('price'))->toBe(79)
        ->and(DB::table('filament_approval_rounds')->count())->toBe(0);
});

it('lets a manager submit a retryable correction on a generation-protected resource', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('alter table products add generation integer default 0');
    $action = $this->products->getActions()[0]->retryable()->authorizeResultUsing(static fn (): bool => true);
    $this->products->generationUsing(static fn (Product $record): int => $record->generation)->actions([$action]);
    $this->actingAs($this->manager);
    Panel::make('direct')->resources([$this->products])->pages([($this->productPage)()])->register();
    $this->path = '/direct/product';
    ($this->correct)($this->case['suggestion'], mount: ['requestId' => fake()->uuid()])->assertOk();
    expect(Product::sole()->price)->toBe(79)
        ->and(DB::table('filament_action_receipts')->sole()->outcome)->toBe('success');
});

it('does not grant direct runs to reviewers by default', function (): void {
    $this->actingAs($this->manager);
    $action = $this->products->getActions()[0]->requiresApproval(
        Approval::make()->appliedByReviewer()->authorizeDecisionUsing(static fn (): bool => true),
    );
    $correct = $this->products->actions([$action])->getAction('correct');

    expect(fn () => $correct->run(1, $this->case['suggestion']))->toThrow(HttpException::class, 'Request approval before running this action.')
        ->and(DB::table('products')->value('price'))->toBe(89);
});

it('requires a change to request approval', function (): void {
    $this->actingAs($this->support);
    ($this->correct)(['price' => '89', 'stock' => '24'])->assertOk()->assertJsonPath('result.errors.price', $this->case['unchanged']);
    expect(DB::table('filament_approval_rounds')->count())->toBe(0);
});

it('compares submitted values to the saved type when requesting an edit directly', function (): void {
    $this->actingAs($this->support);
    DB::statement('alter table products add column details text');
    $action = static fn (bool $numeric): Action => Resource::make(Product::class)
        ->attributes([Attribute::make('price'), Attribute::make('details')])
        ->actions([
            Action::make('correct')->schema([TextInput::make('price'), TextInput::make('details')->numeric($numeric)])
                ->requiresApproval(Approval::make()->appliedByReviewer()->authorizeRequestUsing(static fn (): bool => true))
                ->action(CorrectProduct::class),
        ])->getAction('correct');

    foreach (['equivalent', 'different'] as $comparison) {
        foreach ($this->case[$comparison] as $example) {
            DB::table('products')->update(['details' => json_encode($example['saved'], JSON_THROW_ON_ERROR)]);
            $input = ['price' => '79', 'details' => $example['submitted']];
            $request = $action($example['numeric'] ?? false)->requestApproval(1, $input);
            expect($request->getInput())->toEqual($comparison === 'equivalent' ? ['price' => '79'] : $input);
        }
    }
});

it('rejects an oversized explanation without recording a partial decision', function (): void {
    $id = requestCorrection($this);
    $this->postJson(($this->methodsUrl)(), [
        'component' => 'product.timeline', 'method' => 'approvals:decide',
        'arguments' => ['id' => $id, 'decision' => 'reject', 'explanation' => str_repeat('x', 2001)],
    ])->assertUnprocessable();
    expect(($this->entries)()[0]['data']['status'])->toBe('pending');
});

it('lets the requester and additional viewers see but not decide or apply a change', function (): void {
    $id = requestCorrection($this);
    $viewer = Member::forceCreate(['name' => 'Jo', 'role' => 'viewer']);

    foreach ([$this->support, $viewer] as $user) {
        $this->actingAs($user);
        expect(($this->entries)()[0]['data'])->toMatchArray(['canApply' => false, 'canDecide' => false, 'canRun' => false]);
        ($this->review)($id)->assertForbidden();
        ($this->decide)($id, 'reject')->assertForbidden();
    }
    ($this->correct)($this->case['suggestion'])->assertNotFound();
    $this->actingAs(Member::forceCreate(['name' => 'Sam', 'role' => 'support']));
    expect(($this->entries)())->toBe([]);
});

it('allows a decision without applying changes', function (string $decision, string $status): void {
    $id = requestCorrection($this);
    ($this->decide)($id, $decision)->assertOk();
    expect(DB::table('products')->value('price'))->toBe(89)
        ->and(($this->entries)()[0]['data'])->toMatchArray([
            'status' => $status, 'explanation' => 'Check the price.', 'outcome' => null, 'canDecide' => false, 'canApply' => false,
        ]);
    ($this->review)($id)->assertStatus(409);
})->with([['reject', 'rejected'], ['requestChanges', 'changesRequested']]);

it('offers only rejecting or requesting changes from the inbox', function (): void {
    $id = requestCorrection($this);
    $item = $this->get('/staff/inbox', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0');
    $actions = json_decode(file_get_contents(__DIR__ . '/../../../conformance/approval-rounds.json'), true, flags: JSON_THROW_ON_ERROR)['inbox']['appliedByReviewerActions'];
    expect(array_column($item['schema'], 'key'))->toBe(array_map(static fn (string $action): string => "inbox.approval-{$id}.{$action}", $actions));
    $this->postJson('/staff/inbox', ['component' => "inbox.approval-{$id}.approve", 'method' => 'action'])->assertNotFound();
    expect(DB::table('products')->value('price'))->toBe(89);
});

it('requires access to every form attribute to request or apply and hides unreadable changes', function (): void {
    config(['testing.hideStock' => true]);
    $this->actingAs($this->support);
    expect(($this->page)()[0]['hidden'] ?? false)->toBeTrue();
    ($this->correct)($this->case['suggestion'])->assertNotFound();

    config(['testing.hideStock' => false]);
    $id = requestCorrection($this, ['price' => '79', 'stock' => '30']);
    config(['testing.hideStock' => true]);
    $entry = ($this->entries)()[0]['data'];
    expect($entry)->toMatchArray(['hiddenFields' => 1, 'canApply' => false, 'canDecide' => true, 'input' => []])
        ->and(array_column($entry['fields'], 'name'))->toBe(['price']);
    ($this->review)($id)->assertForbidden();
});

it('rejects `requiresReadIdentifier()` when the reviewer applies the changes', function (): void {
    $this->products->readIdentifierUsing(static fn (Product $record): string => (string) $record->price)->actions([
        Action::make('correct')
            ->schema([TextInput::make('price'), TextInput::make('stock')])
            ->requiresReadIdentifier()
            ->requiresApproval(Approval::make()->appliedByReviewer())
            ->action(CorrectProduct::class),
    ])->getAction('correct');
})->throws(LogicException::class, "A reviewer-applied action can't require a read identifier.");

it('invalidates open proposals and pending reviews after restoring identical product values', function (): void {
    DB::statement('alter table products add deleted_at datetime');
    DB::statement('alter table products add generation integer default 0');
    RestorableProduct::restoring(static function (RestorableProduct $product): void {
        $product->generation++;
    });
    $this->products->generationUsing(static fn (Product $record): int => $record->generation);
    $restore = static function (): void {
        $product = RestorableProduct::sole();
        $product->delete();
        $product->restore();
    };

    $this->actingAs($this->support);
    ($this->correct)($this->case['suggestion'], $restore)->assertOk()->assertJsonPath('result.conflict.reason', 'reload');
    expect(DB::table('filament_approval_rounds')->count())->toBe(0);
    $id = requestCorrection($this);
    $form = reviewForm($this, $id);
    $restore();

    expect(($this->entries)())->toBeEmpty();
    ($this->apply)($id, $form['state'], $form['editBaseline'])->assertNotFound();
    ($this->decide)($id, 'reject')->assertNotFound();
    expect(fn () => $this->products->getAction('correct')->applyReviewedChanges($id, Product::sole(), $form['state'], null))->toThrow(HttpException::class)
        ->and(DB::table('filament_approval_rounds')->sole()->decision)->toBeNull()
        ->and(Product::sole()->only(['price', 'stock']))->toBe($this->case['record']);
});

it('keeps edits saved while the request form is open', function (): void {
    $this->actingAs($this->support);
    ($this->correct)($this->case['suggestion'], static fn () => DB::table('products')->update(['stock' => 30]))->assertOk();

    $snapshot = json_decode(DB::table('filament_approval_rounds')->sole()->snapshot, true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['input'])->toBe(['price' => '79'])
        ->and($snapshot['original'])->toBe(['price' => 89, 'stock' => 30]);
});

it('keeps omitted edit fields private even when the reviewing panel lists them as action inputs', function (): void {
    Panel::make('teams')->resources([$this->products])->pages([($this->productPage)()])->register();
    $products = Resource::make(Product::class)->attributes([Attribute::make('price')])->actions([
        Action::make('correct')
            ->schema([TextInput::make('price')])
            ->requiresApproval(Approval::make()->sharedAcrossPanels(['teams', 'reviews'])->appliedByReviewer()
                ->authorizeDecisionUsing(static fn (): bool => true)->reviewableInputs(['stock']))
            ->action(CorrectProduct::class),
    ]);
    Panel::make('reviews')->resources([$products])->pages([Page::make('product')->content([
        Timeline::make()->subject(static fn (): Product => Product::findOrFail(1))->sources([Approvals::forRecord($products)]),
    ])])->register();

    $this->path = '/teams/product';
    $id = requestCorrection($this, ['price' => '79', 'stock' => '30']);
    $entry = $this->get('/reviews/product', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.sources.0.entries.0.data');
    expect($products->getAction('correct')->findApproval($id)->getInput())->toBe(['price' => '79'])
        ->and($entry)->toMatchArray(['hiddenFields' => 1, 'canApply' => false])
        ->and(array_column($entry['fields'], 'name'))->toBe(['price']);
});

it('lets another panel apply the correction only for the same verified tenant', function (): void {
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::table('organizations')->insert([['id' => 1, 'slug' => 'north'], ['id' => 2, 'slug' => 'south']]);
    // Every tenant shares the product.
    Panel::make('teams')->tenant(Organization::class, slugAttribute: 'slug')->resources([$this->products->scopeToTenant(false)])->pages([($this->productPage)()])->register();
    Panel::make('reviews')->tenant(Organization::class, slugAttribute: 'slug')->resources([$this->products])->pages([($this->productPage)()])->register();
    $this->path = '/teams/north/product';
    $id = requestCorrection($this);

    foreach (['/teams/south/product', '/reviews/south/product', '/staff/product'] as $path) {
        $this->path = $path;
        expect(($this->entries)())->toBe([]);
        ($this->decide)($id, 'reject')->assertNotFound();
        ($this->review)($id)->assertNotFound();
    }
    expect(DB::table('filament_approval_rounds')->sole()->decision)->toBeNull();

    $this->path = '/reviews/north/product';
    $form = reviewForm($this, $id);
    ($this->apply)($id, $form['state'], $form['editBaseline'])->assertOk();
    $this->path = '/teams/north/product';
    $this->actingAs($this->support);
    expect(($this->entries)()[0]['data']['outcome'])->toBe('success')
        ->and(DB::table('products')->first()->price)->toBe(79);
});
