<?php

namespace Filament\Tests\Importer;

use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Attribute;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Get;
use Filament\Panel;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\AttributeGroup;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

class Organization extends Model {}

class Category extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

class Product extends Model
{
    public $timestamps = false;

    /** @var array<string, string> */
    protected $casts = ['quantity' => 'integer', 'ratings' => 'array'];

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        $relationship = $this->belongsTo(Category::class, 'category_code', 'code');
        $relationship->where('active', true);

        return $relationship;
    }

    /** @return BelongsToMany<Category, $this> */
    public function categories(): BelongsToMany
    {
        $relationship = $this->belongsToMany(Category::class, 'category_product', relatedPivotKey: 'category_code', relatedKey: 'code');
        $relationship->where('active', true);

        return $relationship;
    }
}

enum Rating: int
{
    case Low = 0;
    case High = 1;
}

enum ProductAttribute: string implements HasAttribute
{
    case Quantity = 'quantity';
    case Name = 'name';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Quantity => Attribute::make($this)->label('In stock')->rules('integer:strict')
                ->rules(['min:8'], static fn (Get $get): bool => $get('sku') === 4)
                ->rules(['min:5'], static fn (Product $record): bool => ! $record->exists),
            self::Name => Attribute::make($this)->label('Product name')->rules('prohibited')
                ->authorizeUpdate(static fn (?Product $record): Response => $record?->getAttribute('name') === 'Editable' ? Response::allow() : Response::deny()),
        };
    }
}

class ProductImporter extends Importer
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('sku')->integer()->requiredMapping(),
            ImportColumn::make('name')->requiredMappingForNewRecordsOnly(static fn (array $options): bool => ($options['requireName'] ?? false) === true)
                ->ignoreBlankState()->rules(['required'])->validationAttribute('display name'),
            ImportColumn::fromAttribute(ProductAttribute::Quantity)->rules(['prohibited'])->rules(['max:10']),
            ImportColumn::make('ratings')->multiple()->enum(Rating::class)->nestedRecursiveRules(['integer']),
            ImportColumn::make('category')->relationship(),
            ImportColumn::make('categories')->multiple()->relationship(resolveUsing: ['code', 'title']),
        ];
    }

    public function getValidationMessages(): array
    {
        return ['name.required' => 'Missing :attribute.'];
    }
}

trait TracksRows
{
    protected function beforeSaveTracksRows(): void
    {
        $this->events[] = 'trait';
    }
}

class UpdatingImporter extends ProductImporter
{
    use TracksRows;

    /** @var list<string> */
    public array $events = [];

    public function resolveRecord(): ?Model
    {
        $this->events[] = 'resolveRecord';

        return $this->getQuery()->where('sku', $this->data['sku'])->first();
    }

    protected function callHook(string $hook): void
    {
        $this->events[] = $hook;
        parent::callHook($hook);
    }
}

class ProductPolicy
{
    public function create(?User $user): bool
    {
        return false;
    }

    public function update(?User $user, Product $record): bool
    {
        return $record->getAttribute('name') === 'Editable';
    }
}

beforeEach(function (): void {
    Schema::create('products', static function (Blueprint $table): void {
        $table->id();
        $table->bigInteger('sku')->nullable();
        $table->string('name')->nullable();
        $table->integer('quantity')->nullable();
        $table->json('ratings')->nullable();
        $table->string('category_code')->nullable();
        $table->integer('organization_id')->nullable();
    });
    Schema::create('categories', static function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->string('title');
        $table->boolean('active');
        $table->integer('organization_id');
    });
    Schema::create('category_product', static function (Blueprint $table): void {
        $table->integer('product_id');
        $table->string('category_code');
        $table->string('note')->nullable();
        $table->unique(['product_id', 'category_code']);
    });

    $context = new Context(request());
    $context->newQuery(Category::class)->insert([
        ['code' => '01', 'title' => 'Same', 'active' => true, 'organization_id' => 1],
        ['code' => '1', 'title' => 'Same', 'active' => true, 'organization_id' => 1],
        ['code' => 'hidden', 'title' => 'Hidden', 'active' => false, 'organization_id' => 1],
        ['code' => 'other', 'title' => 'Other', 'active' => true, 'organization_id' => 2],
    ]);
    $context->newQuery(Product::class)->insert([
        ['sku' => 9007199254740992, 'name' => 'Locked', 'organization_id' => 2],
        ['sku' => 9007199254740993, 'name' => 'Editable', 'organization_id' => 1],
    ]);
});

it('resolves column names, guesses, mapping flags, helper text and examples without a row', function (): void {
    $context = new Context(request());
    $importer = app(ProductImporter::class, ['options' => ['requireName' => true]]);
    $columns = $importer->resolveColumns($context, null);
    $column = $columns['name']->helperText(static fn (ProductImporter $importer): string => $importer->getRecord() === null ? 'Help' : 'Unexpected')
        ->label('SKU')->requiredMapping()->requiredMapping(false)->sensitive(static fn (array $options): bool => $options['requireName'] === true)
        ->guesses(['old'])->guesses(static fn (): array => ['Item Code']);
    $default = new class('unused') extends ImportColumn
    {
        public static function getDefaultName(): string
        {
            return 'default';
        }
    };

    expect(static fn (): ImportColumn => ImportColumn::make(' '))->toThrow(InvalidArgumentException::class)
        ->and($default::make()->getName())->toBe('default')
        ->and($default->name('item_code')->getLabel($context))->toBe('Item code')
        ->and($column->getHelperText($context))->toBe('Help')
        ->and($column->getValidationAttribute($context))->toBe('display name')
        ->and($column->validationAttribute(null)->getValidationAttribute($context))->toBe('SKU')
        ->and($column->isRequiredMapping($context))->toBeFalse()
        ->and($column->isMappingRequiredForNewRecordsOnly($context))->toBeTrue()
        ->and($column->isSensitive($context))->toBeTrue()
        ->and($column->sensitive(false)->isSensitive($context))->toBeFalse()
        ->and($column->getGuesses($context))->toEqualCanonicalizing(['name', 'sku', 'item_code', 'item-code', 'item code'])
        ->and($column->exampleHeader('Custom')->getExampleHeader($context))->toBe('Custom')
        ->and($column->exampleHeader(null)->getExampleHeader($context))->toBe('name')
        ->and($columns['ratings']->getExamples($context))->toBe([0, 1])
        ->and($columns['ratings']->examples([])->getExamples($context))->toBe([])
        ->and($columns['ratings']->example(static fn (): int => 0)->getExamples($context))->toBe([0])
        ->and($column->enum(static fn (): never => throw new LogicException)->getExamples($context))->toBe([]);
});

it('casts exact numbers and removes only blank items before custom casts', function (): void {
    $context = new Context(request());
    $column = ImportColumn::make('number')->numeric();

    expect($column->castState($context, '1.23457E+12'))->toBe(1234570000000.0)
        ->and($column->castState($context, '2.5e-3'))->toBe(0.0025)
        ->and($column->castState($context, '£1,250.50'))->toBe(1250.5)
        ->and(static fn () => $column->castState($context, '12.3.4'))->toThrow(RowImportFailedException::class)
        ->and(static fn () => $column->castState($context, '1e+'))->toThrow(RowImportFailedException::class)
        ->and(static fn () => $column->castState($context, '1e999'))->toThrow(RowImportFailedException::class)
        ->and($column->numeric(decimalPlaces: 2)->castState($context, '1.005'))->toBe(1.01)
        ->and($column->castState($context, '-1.005'))->toBe(-1.01)
        ->and($column->integer()->castState($context, '9007199254740993.0'))->toBe(9007199254740993)
        ->and($column->castState($context, "\f123"))->toBe(123)
        ->and($column->castState($context, PHP_INT_MIN . '.4'))->toBe(PHP_INT_MIN)
        ->and($column->castState($context, PHP_INT_MAX . '.4'))->toBe(PHP_INT_MAX)
        ->and($column->numeric(decimalPlaces: static fn (): int => 0)->castState($context, '1.5'))->toBe(2.0)
        ->and($column->integer()->array(';')->castStateUsing(static fn (array $state, string $originalState): array => [$state, $originalState])
            ->castState($context, ' 007;0;;-.5;-$1,234.50 '))->toBe([[7, 0, -1, -1235], ' 007;0;;-.5;-$1,234.50 '])
        ->and($column->castStateUsing(null)->integer(false)->boolean()->multiple()->castState($context, 'YES,on,1,y, true, ,no,N,0,off,FALSE'))->toBe([true, true, true, true, true, false, false, false, false, false])
        ->and($column->multiple(null)->boolean(false)->castState($context, ' 0 '))->toBe('0')
        ->and($column->castState($context, '  '))->toBeNull();
});

it('rejects invalid integer inputs before lookup without including the input in the error', function (string $value): void {
    $importer = app(UpdatingImporter::class);

    expect(static fn () => $importer->importRow(new Context(request()), null, ['sku' => $value]))
        ->toThrow(RowImportFailedException::class, 'The sku value is invalid.')
        ->and($importer->events)->toBe([]);
})->with(['oops', '123 PCS', '$123£', '12-34', '12abc34', '12.3.4', '1,23', '9007199254740993e0', '9223372036854775808', PHP_INT_MAX . '.5', PHP_INT_MIN . '.5']);

it('updates only the exact key, skips missing records and does not validate or write unmapped columns', function (): void {
    $context = new Context(request());
    $importer = app(UpdatingImporter::class, ['options' => ['requireName' => true]]);

    expect($importer->importRow($context, null, ['sku' => '9007199254740993.0', 'quantity' => '2.5']))->toBeTrue()
        ->and($importer->getRecord()?->getKey())->toBe(2)
        ->and($importer->getRecord()?->getAttribute('name'))->toBe('Editable')
        ->and($importer->getData()['quantity'])->toBe(3)
        ->and($importer->getOriginalData()['quantity'])->toBe('2.5')
        ->and($importer->events)->toBe(['resolveRecord', 'beforeValidate', 'afterValidate', 'beforeFill', 'afterFill', 'beforeSave', 'trait', 'beforeUpdate', 'afterSave', 'afterUpdate'])
        ->and($context->newQuery(Product::class)->orderBy('id')->pluck('quantity')->all())->toBe([null, 3])
        ->and($importer->importRow($context, null, ['sku' => '8', 'name' => '']))->toBeFalse()
        ->and($importer->getRecord())->toBeNull();
});

it('creates by default, checks new-only mapping and combines inherited rules with the last explicit rules', function (): void {
    $context = new Context(request());
    $importer = app(ProductImporter::class, ['options' => ['requireName' => true]]);
    $columns = $importer->resolveColumns($context, null);

    expect($columns['quantity']->getLabel($context))->toBe('In stock')
        ->and(static fn () => $importer->importRow($context, null, ['sku' => '3']))->toThrow(ValidationException::class, 'Match the Name column to create a new record.')
        ->and(static fn () => $importer->importRow($context, null, ['name' => ' ']))->toThrow(ValidationException::class, 'Missing display name.')
        ->and(static fn () => $importer->importRow($context, null, ['name' => 'Test', 'quantity' => '4']))->toThrow(ValidationException::class)
        ->and(static fn () => $importer->importRow($context, null, ['name' => 'Test', 'quantity' => '11']))->toThrow(ValidationException::class)
        ->and(static fn () => $importer->importRow($context, null, ['name' => 'Test', 'ratings' => '1,2']))->toThrow(ValidationException::class)
        ->and($importer->importRow($context, null, ['name' => ' Test ', 'quantity' => '5', 'ratings' => '0, ,1']))->toBeTrue()
        ->and($importer->getRecord()?->getAttribute('ratings'))->toBe(['0', '1'])
        ->and($columns['quantity']->numeric()->castState($context, '1.25'))->toBe(1.25)
        ->and($columns['quantity']->numeric(false)->castState($context, '1.25'))->toBe('1.25')
        ->and($context->newQuery(Product::class)->count())->toBe(3);
});

it('evaluates inherited rule conditions against the current cast row after `beforeValidate()`', function (): void {
    $context = new Context(request());
    $importer = new class extends ProductImporter
    {
        protected function beforeValidate(): void
        {
            $this->data['sku']++;
        }
    };

    expect(static fn () => $importer->importRow($context, null, ['sku' => '03', 'quantity' => '6']))->toThrow(ValidationException::class)
        ->and($importer->importRow($context, null, ['sku' => '04', 'quantity' => '6']))->toBeTrue()
        ->and($context->state->all())->toBe([]);
});

it('injects the current row into casts, the resolved record into filling and the saved record into relationship hooks', function (): void {
    $context = new Context(request());
    $importer = app(ProductImporter::class, ['options' => ['prefix' => 'New']]);
    $columns = $importer->resolveColumns($context, null);
    $saved = [];
    $columns['name']->castStateUsing(static function (?Product $record, string $state, array $data, array $originalData, array $options): string {
        expect($record)->toBeNull()->and($data['sku'])->toBe(42)->and($originalData['sku'])->toBe('042');

        if (! is_string($options['prefix'])) {
            throw new LogicException('Expected a string prefix.');
        }

        return "{$options['prefix']} {$state}";
    })->fillRecordUsing(static function (Product $product, string $state): void {
        expect($product->exists)->toBeFalse();
        $product->setAttribute('name', strtoupper($state));
    })->saveRelationshipsUsing(static function (Product $record, array $data, string $state) use (&$saved): void {
        expect($record->exists)->toBeTrue()->and($state)->toBe($data['name']);
        $saved[] = $record->getKey();
    });

    foreach (['First', 'Second'] as $name) {
        expect($importer->importRow($context, null, ['name' => $name, 'sku' => '042']))->toBeTrue()
            ->and($importer->getRecord()?->getAttribute('name'))->toBe('NEW ' . strtoupper($name));
    }

    expect($saved)->toBe([3, 4]);
});

it('resolves scoped belongs-to records and appends distinct related keys with database equality on repeated imports', function (): void {
    $context = new Context(request());
    $importer = app(UpdatingImporter::class);
    $data = ['sku' => '9007199254740993'];
    $product = $context->newQuery(Product::class)->findOrFail(2);
    $product->categories()->attach('01', ['note' => 'keep']);
    $product->categories()->attach('other', ['note' => 'unmapped']);

    foreach (['Same,missing', 'Same,hidden'] as $values) {
        expect(static fn () => $importer->importRow($context, null, $data + ['categories' => $values]))->toThrow(ValidationException::class, 'No matching record was found for categories.');
    }

    foreach ([1, 2] as $attempt) {
        expect($importer->importRow($context, null, $data + ['category' => '01', 'categories' => '01,1,1']))->toBeTrue()
            ->and($importer->getRecord()?->getAttribute('category_code'))->toBe('01');
    }

    expect($importer->importRow($context, null, $data + ['category' => '']))->toBeTrue()
        ->and($importer->getRecord()?->getAttribute('category_code'))->toBeNull()
        ->and($product->categories()->newPivotQuery()->orderBy('category_code')->pluck('note', 'category_code')->all())->toBe(['01' => 'keep', 1 => null, 'other' => 'unmapped']);
});

it('resolves custom related records once per row and checks their membership again on the next row', function (): void {
    $context = new Context(request());
    $importer = app(ProductImporter::class);
    $columns = $importer->resolveColumns($context, null);
    $calls = 0;
    $columns['category']->relationship(resolveUsing: static function (Context $context, ?string $state) use (&$calls): ?Category {
        $calls++;

        return $context->newQuery(Category::class)->where('code', $state ?? '1')->first();
    });
    $columns['categories']->relationship(resolveUsing: static function (Context $context, array $state): Collection {
        $query = $context->newQuery(Category::class);
        $query->whereIn('code', $state);

        return $query->get();
    });
    $data = ['category' => '01', 'categories' => '1'];

    expect($importer->importRow($context, null, $data))->toBeTrue();
    expect($importer->importRow($context, null, ['category' => '']))->toBeTrue()
        ->and($importer->getRecord()?->getAttribute('category_code'))->toBe('1');

    $columns['category']->ignoreBlankState();
    expect($importer->importRow($context, null, ['category' => '']))->toBeTrue()
        ->and($importer->getRecord()?->getAttribute('category_code'))->toBeNull();

    $columns['category']->rules(['required']);
    expect(static fn () => $importer->importRow($context, null, ['category' => '']))->toThrow(ValidationException::class);

    $context->newQuery(Category::class)->whereKey(1)->update(['active' => false]);
    expect(static fn () => $importer->importRow($context, null, $data))->toThrow(ValidationException::class)
        ->and($calls)->toBe(3);
});

it('uses the stored record for resource and registered attribute access without inheriting named column metadata', function (): void {
    $context = new Context(request());
    $resource = Resource::make(Product::class)->attributes([AttributeGroup::make('Details')->attributes([ResourceAttribute::fromAttribute(ProductAttribute::Name)])]);
    $importer = new class extends ProductImporter
    {
        public function resolveRecord(): Product
        {
            $query = $this->context->newQuery(Product::class);
            $query->where('sku', $this->data['sku']);
            $record = $query->firstOrFail();
            $record->setAttribute('name', 'Editable');

            return $record;
        }
    };
    $locked = ['sku' => '9007199254740992', 'name' => 'New'];
    $allowed = ['sku' => '9007199254740993', 'name' => 'New'];

    expect(static fn () => app(ProductImporter::class)->importRow($context, $resource, ['name' => 'New']))->toThrow(AuthorizationException::class)
        ->and(static fn () => $importer->importRow($context, $resource, $locked))->toThrow(AuthorizationException::class)
        ->and(static fn () => $importer->importRow($context, (clone $resource)->authorizeEditUsing(static fn (): bool => false), $allowed))->toThrow(AuthorizationException::class)
        ->and(static fn () => $importer->importRow($context, (clone $resource)->modifyQueryUsing(static fn (Builder $query) => $query->whereKey(1)), $allowed))->toThrow(ModelNotFoundException::class)
        ->and($importer->importRow($context, $resource, $allowed))->toBeTrue()
        ->and($context->newQuery(Product::class)->orderBy('id')->pluck('name')->all())->toBe(['Locked', 'New']);
});

it('honors Laravel policies outside a resource', function (): void {
    Gate::policy(Product::class, ProductPolicy::class);
    $context = new Context(request());

    expect(static fn () => app(ProductImporter::class)->importRow($context, null, ['name' => 'Test']))->toThrow(AuthorizationException::class)
        ->and(static fn () => app(UpdatingImporter::class)->importRow($context, null, ['sku' => '9007199254740992', 'name' => 'Editable']))->toThrow(AuthorizationException::class)
        ->and(app(UpdatingImporter::class)->importRow($context, null, ['sku' => '9007199254740993', 'name' => 'New']))->toBeTrue();
});

it('binds standalone writes and related lookups to the current tenant', function (): void {
    $tenancy = json_decode(file_get_contents(__DIR__ . '/../../../conformance/tenancy.json'), true, flags: JSON_THROW_ON_ERROR);
    Panel::make('staff')->tenant(Organization::class)->scopeModelToTenant(Product::class)->scopeModelToTenant(Category::class)->register();
    Panel::make('shared')->tenant(Organization::class)->register();
    $request = request();
    $route = new Route('GET', 'staff', [])->defaults('filamentPanel', 'staff')->bind($request);
    $request->setRouteResolver(static fn (): Route => $route);
    $context = new Context($request);
    $importer = app(ProductImporter::class);

    foreach ($tenancy['projects'] as $project) {
        $context->newQuery(Category::class)->insert(['code' => (string) $project['id'], 'title' => 'Project', 'active' => true, 'organization_id' => $project['organization_id']]);
    }

    foreach (array_slice($tenancy['organizations'], 0, 2) as $index => $organization) {
        $request->attributes->set('filament.tenant', (new Organization)->newFromBuilder($organization));
        $code = $tenancy['visits'][$index]['projects'][0];
        $otherCode = $tenancy['visits'][$index]['sponsored'][0];

        expect(static fn () => $importer->importRow($context, null, ['category' => (string) $otherCode]))->toThrow(ValidationException::class)
            ->and(static fn () => $importer->importRow($context, null, ['categories' => "{$code},{$otherCode}"]))->toThrow(ValidationException::class)
            ->and($importer->importRow($context, null, ['category' => (string) $code]))->toBeTrue()
            ->and($importer->getRecord()?->getAttribute('organization_id'))->toBe($organization['id']);
    }

    $route->setParameter('filamentPanel', 'shared');
    expect($importer->importRow($context, null, ['categories' => '11,12,13']))->toBeTrue()
        ->and($importer->getRecord()?->getAttribute('organization_id'))->toBeNull()
        ->and($importer->getRecord()?->categories()->count())->toBe($tenancy['visits'][0]['catalogue']);
});
