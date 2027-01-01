<?php

namespace Filament\Tests\TernaryFilter;

use Filament\Attribute as RecordAttribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

use function Filament\Testing\page;

class Product extends Model {}

enum ProductAttribute: string implements HasAttribute
{
    case IsFeatured = 'is_featured';
    case VerifiedAt = 'verified_at';

    public function getAttribute(): RecordAttribute
    {
        return match ($this) {
            self::IsFeatured => RecordAttribute::make($this)->label('Featured')
                ->authorizeView(static fn (): Response => request()->hasHeader('Private') ? Response::deny() : Response::allow()),
            self::VerifiedAt => RecordAttribute::make($this),
        };
    }
}

beforeEach(function (): void {
    DB::statement('create table categories (id integer primary key, is_featured boolean)');
    DB::table('categories')->insert([['id' => 1, 'is_featured' => true], ['id' => 2, 'is_featured' => false]]);
    DB::statement('create table products (id integer primary key, category_id integer, is_featured boolean, verified_at datetime)');
    DB::table('products')->insert([
        ['id' => 1, 'category_id' => 2, 'is_featured' => true, 'verified_at' => now()],
        ['id' => 2, 'category_id' => 1, 'is_featured' => false, 'verified_at' => null],
        ['id' => 3, 'category_id' => 1, 'is_featured' => null, 'verified_at' => now()],
    ]);
    $this->actingAs(new GenericUser(['id' => 1]));
});

it('filters stored booleans and filled values on a joined query', function (): void {
    // Both tables have `is_featured`, so an unqualified column would be ambiguous.
    $query = Product::query()->select('products.*')->join('categories', 'categories.id', '=', 'products.category_id');
    Panel::make('admin')->pages([Page::make('products')->content([
        Table::make()->query($query)->columns([TextColumn::make('id'), TextColumn::make('is_featured'), TextColumn::make('verified_at')])->filters([
            TernaryFilter::make('is_featured'),
            TernaryFilter::make('verified')->attribute('verified_at')->nullable()
                ->label('Email verification')->placeholder('All users')->trueLabel('Verified users')->falseLabel('Not verified users'),
        ]),
    ])])->register();

    $page = page($this, '/admin/products')
        ->assertTableFilterExists('is_featured', static fn (array $props): bool => ($props['label'] === 'Is featured') && ($props['placeholder'] === 'All')
            && (array_column($props['options'], 'label', 'value') === ['1' => 'Yes', '0' => 'No']))
        ->assertTableFilterExists('verified', static fn (array $props): bool => ($props['label'] === 'Email verification') && ($props['placeholder'] === 'All users')
            && (array_column($props['options'], 'label', 'value') === ['1' => 'Verified users', '0' => 'Not verified users']))
        ->assertCountTableRecords(3);

    // A null value matches neither choice of a boolean filter.
    $page->filterTable('is_featured', '1')->assertCanSeeTableRecords([1])->assertCountTableRecords(1)
        ->response->assertJsonPath('result.appliedFilters.is_featured', '1');
    $page->filterTable('is_featured', '0')->assertCanSeeTableRecords([2])->assertCountTableRecords(1);
    $page->resetTableFilters()->assertCountTableRecords(3);

    // A nullable filter treats a stored `false` as filled.
    $page->filterTable('verified', '1')->assertCanSeeTableRecords([1, 3])->assertCountTableRecords(2);
    $page->filterTable('verified', '0')->assertCanSeeTableRecords([2])->assertCountTableRecords(1);
    $page->filterTable('verified', true)->assertCountTableRecords(2)->response->assertJsonPath('result.appliedFilters.verified', '1');

    $this->postJson('/admin/products', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['filters' => ['is_featured' => 'maybe']]])
        ->assertUnprocessable();
});

it('applies a default choice on the first load', function (bool $default): void {
    Panel::make('admin')->pages([Page::make('products')->content([
        Table::make()->query(Product::query())->columns([TextColumn::make('id'), TextColumn::make('is_featured')])->filters([
            TernaryFilter::make('is_featured')->default(static fn (): bool => $default),
        ]),
    ])])->register();

    page($this, '/admin/products')->assertCanSeeTableRecords([$default ? 1 : 2])->assertCountTableRecords(1)
        ->resetTableFilters()->assertCountTableRecords(1)
        ->removeTableFilter('is_featured')->assertCountTableRecords(3);
})->with([true, false]);

it('runs the chosen custom query as a named filter, including the blank choice', function (): void {
    $products = Resource::make(Product::class)->slug('products')
        ->attributes([Attribute::make('id'), Attribute::make('is_featured')])
        ->table(Table::make()->columns([TextColumn::make('id')]))
        ->list(RecordList::make()->filters([
            TernaryFilter::make('is_featured'),
            TernaryFilter::make('verified')->queries(
                true: static fn (Builder $query, TernaryFilter $filter): Builder => $query->whereNotNull('verified_at')->where('is_featured', true),
                false: static fn (Builder $query, array $data): Builder => $query->whereNull('verified_at')->orWhere('is_featured', $data['value']),
                blank: static fn (Builder $query, array $state): Builder => $query->where('id', '!=', $state['value'] ?? 3),
            ),
        ]))->api(Api::make());
    Panel::make('staff')->resources([$products])->pages([Page::make('overview')->content([$products->getTable()])])->register();

    // The filter isn't one attribute, so it's available without a readable `verified` attribute.
    $this->get('/api/staff/products?filter[verified]=true')->assertOk()->assertJsonPath('meta.total', 1);
    $this->get('/api/staff/products?filter[verified]=0')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', '2');
    // The `orWhere()` stays inside the filter, so product 2 doesn't escape the other filter.
    $this->get('/api/staff/products?filter[verified]=0&filter[is_featured]=true')->assertOk()->assertJsonPath('meta.total', 0);
    $this->get('/api/staff/products')->assertOk()->assertJsonPath('meta.total', 2);
    page($this, '/staff/overview')->table('products')->assertCanSeeTableRecords([1, 2])->assertCountTableRecords(2);
});

it('joins a table in the base query for the chosen and blank queries', function (): void {
    $seen = [];
    Panel::make('admin')->pages([Page::make('products')->content([
        Table::make()->query(Product::query())->columns([TextColumn::make('id')])->filters([
            TernaryFilter::make('category')
                ->baseQuery(static function (Builder $query, array $data) use (&$seen): void {
                    $seen[] = $data['value'];
                    $query->select('products.*')->join('categories', 'categories.id', '=', 'products.category_id');
                })
                ->queries(
                    true: static fn (Builder $query): Builder => $query->where('categories.is_featured', true),
                    false: static fn (Builder $query): Builder => $query->where('categories.is_featured', false),
                    // Reading the joined table fails unless the base query also runs for the blank choice.
                    blank: static fn (Builder $query): Builder => $query->where('categories.is_featured', false),
                ),
        ]),
    ])])->register();

    $page = page($this, '/admin/products')->assertCanSeeTableRecords([1])->assertCountTableRecords(1);
    $page->filterTable('category', '1')->assertCanSeeTableRecords([2, 3])->assertCountTableRecords(2);
    $page->filterTable('category', '0')->assertCanSeeTableRecords([1])->assertCountTableRecords(1);
    expect($seen)->toContain(null, true, false);
});

it('shares an attribute filter with the API and the caller\'s view access', function (bool $custom): void {
    $filter = TernaryFilter::fromAttribute(ProductAttribute::IsFeatured);

    if ($custom) {
        // Custom queries still check the attribute's view access.
        $filter->queries(static fn (Builder $query): Builder => $query->where('is_featured', true), static fn (Builder $query): Builder => $query->where('is_featured', false));
    }

    $products = Resource::make(Product::class)->slug('products')
        ->attributes([Attribute::make('id'), Attribute::fromAttribute(ProductAttribute::IsFeatured)])
        ->list(RecordList::make()->filters([$filter]))
        ->api(Api::make());
    Panel::make('staff')->openApi()->resources([$products])->register();

    $this->get('/api/staff/products?filter[is_featured]=true')->assertOk()->assertJsonPath('meta.total', 1);
    $this->get('/api/staff/products?filter[is_featured]=false')->assertOk()->assertJsonPath('meta.total', 1);
    $this->get('/api/staff/products?filter[is_featured]=maybe')->assertBadRequest();
    $this->get('/api/staff/products?filter[is_featured]=true', ['Private' => '1'])->assertBadRequest();
    expect(collect($this->get('/api/staff/openapi.json')->json('paths./api/staff/products.get.parameters'))->firstWhere('name', 'filter[is_featured]')['schema'])
        ->toBe(['type' => 'boolean'])
        ->and(TernaryFilter::fromAttribute(ProductAttribute::IsFeatured)->getLabel())->toBe('Featured');
})->with(['attribute condition' => false, 'custom queries' => true]);

it('passes a data source the chosen boolean', function (): void {
    $received = [];
    DataSource::make('products')->attributes(ProductAttribute::class)
        ->list(RecordList::make()->filters([TernaryFilter::make('verified_at')->nullable()]))
        ->records(static function (array $filters) use (&$received): array {
            $received[] = $filters;

            return [];
        })
        ->register();

    $this->postJson('/_data/products', ['filters' => ['verified_at' => '0']])->assertOk();
    $this->postJson('/_data/products', ['filters' => ['verified_at' => 'maybe']])->assertUnprocessable();
    expect($received)->toBe([['verified_at' => false]]);
});

it('lets a list narrow the resource list\'s ternary filter only with the same mode', function (bool $nullable): void {
    $narrowed = TernaryFilter::make('verified')->attribute('verified_at');
    $products = Resource::make(Product::class)->slug('products')
        ->attributes([Attribute::make('id'), Attribute::make('verified_at')])
        ->list(RecordList::make()->filters([TernaryFilter::make('verified')->attribute('verified_at')->nullable()]))
        ->api(Api::make()->defaultList(static fn (RecordList $list): RecordList => $list->filters([$nullable ? $narrowed->nullable() : $narrowed])));
    Panel::make('staff')->resources([$products])->register();

    $response = $this->get('/api/staff/products?filter[verified]=0');

    $nullable ? $response->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', '2') : $response->assertBadRequest();
})->with([true, false]);
