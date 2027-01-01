<?php

use Filament\Context;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Chart;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;
use Filament\Schemas\Components\Text;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Auth\GenericUser;

function registerFilteredSales(?Closure $configure = null): void
{
    $page = Page::make('sales')
        ->filtersForm([
            Select::make('region')->options(['north' => 'North', 'south' => 'South'])->default('north')->required(),
            TextInput::make('minimum')->integer()->minValue(0),
        ])
        ->content([
            Stat::make('Region', static fn (Context $context): string => $context->getPageFilters()['region'] ?? 'all'),
        ]);

    Panel::make('admin')->pages([$configure?->__invoke($page) ?? $page])->register();
}

it('shows the default filters, marks the stats that read them and refreshes them with the applied values', function (): void {
    registerFilteredSales();

    $page = $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->json('props.page');

    expect($page['filters']['applied'])->toBe(['region' => 'north', 'minimum' => null])
        ->and($page['filters']['columns'])->toBe(['md' => 2, 'xl' => 3, '2xl' => 4])
        ->and($page['filters'])->not->toHaveKeys(['layout', 'deferred', 'triggerAction'])
        ->and($page['schema'][0]['key'])->toBe('region::stat')
        ->and($page['schema'][0]['pageState'])->toBe(['pageFilters'])
        ->and($page['schema'][0]['props']['value'])->toBe('north');

    $refresh = ['component' => 'region::stat', 'method' => 'filament:refresh'];
    $this->postJson('/admin/sales', $refresh + ['pageFilters' => ['region' => 'south', 'minimum' => '5']])
        ->assertOk()->assertJsonPath('result.props.value', 'south');
    $this->postJson('/admin/sales', $refresh + ['pageFilters' => ['region' => 'west']])->assertUnprocessable();
    $this->postJson('/admin/sales', $refresh + ['pageFilters' => ['minimum' => '-1']])
        ->assertUnprocessable()->assertJsonValidationErrors('filters.minimum');
    // Valid defaults mean an empty input was cleared, not left unapplied.
    $this->postJson('/admin/sales', $refresh + ['pageFilters' => []])->assertJsonValidationErrors('filters.region');
});

it('remembers applied filters per user until they reset them', function (): void {
    registerFilteredSales();
    $first = new GenericUser(['id' => 1]);
    $apply = static fn (array $filters): array => ['component' => 'filament:pageFilters', 'method' => 'apply', 'arguments' => ['filters' => $filters]];
    $value = fn () => $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.value');

    $this->actingAs($first);
    $this->postJson('/admin/sales', $apply(['region' => 'west']))->assertUnprocessable();
    $this->postJson('/admin/sales', $apply(['minimum' => 'many']))->assertJsonValidationErrors('filters.minimum');
    expect($value())->toBe('north');

    $this->postJson('/admin/sales', $apply(['region' => 'south', 'minimum' => '3']))->assertOk()
        ->assertExactJson(['result' => ['filters' => ['region' => 'south', 'minimum' => '3']]]);
    expect($value())->toBe('south');

    $this->actingAs(new GenericUser(['id' => 2]));
    expect($value())->toBe('north');

    $this->actingAs($first);
    $this->postJson('/admin/sales', ['component' => 'filament:pageFilters', 'method' => 'reset'])->assertOk()
        ->assertExactJson(['result' => ['filters' => ['region' => 'north', 'minimum' => null]]]);
    expect($value())->toBe('north');
});

it('keeps filters for one visit only when the page does not persist them', function (): void {
    registerFilteredSales(static fn (Page $page): Page => $page
        ->persistFiltersInSession(static fn (): bool => false)
        ->filtersLayout(FiltersLayout::Modal)
        ->deferFilters(static fn (): bool => true));

    $this->postJson('/admin/sales', ['component' => 'filament:pageFilters', 'method' => 'apply', 'arguments' => ['filters' => ['region' => 'south']]])->assertOk();
    $filters = $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->json('props.page.filters');

    expect($filters['applied']['region'])->toBe('north')
        ->and($filters['layout'])->toBe('modal')
        ->and($filters['columns'])->toBe(['lg' => 1])
        ->and($filters['deferred'])->toBeTrue()
        ->and($filters['triggerAction']['props']['label'])->toBe('Filter')
        ->and($filters['triggerAction']['props']['icon'])->toBe('panels::pages.dashboard.actions.filter')
        ->and($filters['triggerAction']['modal']['props'])->toMatchArray(['slideOver' => true, 'heading' => 'Filter', 'width' => 'md', 'cancelActionLabel' => 'Cancel']);
});

it('rejects a component that reads page filters without a key', function (Closure $component): void {
    registerFilteredSales(static fn (Page $page): Page => $page->content([$component()]));

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/sales', ['X-Inertia' => 'true']))->toThrow(LogicException::class);
})->with([
    'unkeyed text' => [static fn (): Text => Text::make(static fn (Context $context): string => (string) ($context->getPageFilters()['region'] ?? ''))],
]);

it('refreshes a keyed parent for page filters its children read', function (): void {
    registerFilteredSales(static fn (Page $page): Page => $page->content([
        Section::make('Summary')->key('summary')->schema([
            Text::make(static fn (Context $context): string => 'Region: ' . ($context->getPageFilters()['region'] ?? '')),
        ]),
    ]));

    $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.pageState', ['pageFilters']);
    $this->postJson('/admin/sales', ['component' => 'summary', 'method' => 'filament:refresh', 'pageFilters' => ['region' => 'south']])
        ->assertOk()->assertJsonPath('result.schema.0.props.content', 'Region: south');
});

it('gives chart callbacks a validated choice and filters form, and refreshes the plot with them', function (): void {
    Panel::make('admin')->pages([Page::make('sales')->content([
        Chart::make('bar')->heading('Orders')
            ->filters(['week' => 'Last week', 'month' => 'Last month'])->filter('week')
            ->filtersForm([TextInput::make('limit')->integer()->required()->default(3)])
            ->data(static fn (?string $filter, array $filters): array => ['datasets' => [['label' => "{$filter}:{$filters['limit']}", 'data' => [1]]]]),
    ])])->register();

    $chart = $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');

    expect($chart['key'])->toBe('orders::chart')
        ->and($chart['props']['filter']['value'])->toBe('week')
        ->and(array_column($chart['props']['filter']['options'], 'value'))->toBe(['week', 'month'])
        ->and($chart['props']['filtersForm']['applied'])->toBe(['limit' => 3])
        ->and($chart['schema'][0]['key'])->toBe('orders::chart.plot')
        ->and($chart['schema'][0]['pageState'])->toBe(['chartFilters.orders::chart'])
        ->and($chart['schema'][0]['props']['data']['datasets'][0]['label'])->toBe('week:3');

    $refresh = ['component' => 'orders::chart.plot', 'method' => 'filament:refresh'];
    $this->postJson('/admin/sales', $refresh + ['chartFilters' => ['orders::chart' => ['filter' => 'month', 'filters' => ['limit' => '7']]]])
        ->assertOk()->assertJsonPath('result.props.data.datasets.0.label', 'month:7');
    $this->postJson('/admin/sales', $refresh + ['chartFilters' => ['orders::chart' => ['filter' => 'year']]])
        ->assertJsonValidationErrors('filter');
    $this->postJson('/admin/sales', ['component' => 'orders::chart', 'method' => 'applyFilters', 'arguments' => ['filters' => ['limit' => 'x']]])
        ->assertJsonValidationErrors('filters.limit');
    $this->postJson('/admin/sales', ['component' => 'orders::chart', 'method' => 'applyFilters', 'arguments' => ['filters' => []]])
        ->assertJsonValidationErrors('filters.limit');
    $this->postJson('/admin/sales', $refresh + ['chartFilters' => ['orders::chart' => ['filters' => []]]])
        ->assertJsonValidationErrors('filters.limit');
    $this->postJson('/admin/sales', ['component' => 'orders::chart', 'method' => 'applyFilters', 'arguments' => ['reset' => true]])
        ->assertOk()->assertExactJson(['result' => ['filters' => ['limit' => 3]]]);
});

it('shows defaults that fail validation without applying them, so later reads still work', function (): void {
    Panel::make('admin')->pages([Page::make('sales')
        ->filtersForm([Select::make('region')->options(['north' => 'North'])->required()])
        ->content([
            Stat::make('Region', static fn (Context $context): string => $context->getPageFilters()['region'] ?? 'all'),
            Chart::make('bar')->heading('Orders')
                ->filters(['week' => 'Last week', 'month' => 'Last month'])
                ->filtersForm([TextInput::make('limit')->integer()->required()])
                ->data(static fn (?string $filter, array $filters): array => ['datasets' => [['label' => $filter . ':' . ($filters['limit'] ?? 'none'), 'data' => [1]]]]),
        ]),
    ])->register();

    $page = $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->json('props.page');

    expect($page['filters']['applied'])->toBe([])
        ->and($page['filters']['drafts'])->toBe(['region' => null])
        ->and($page['schema'][0]['props']['value'])->toBe('all')
        ->and($page['schema'][1]['props']['filtersForm']['applied'])->toBe([]);

    $this->postJson('/admin/sales', ['component' => 'region::stat', 'method' => 'filament:refresh', 'pageFilters' => []])
        ->assertOk()->assertJsonPath('result.props.value', 'all');
    $this->postJson('/admin/sales', ['component' => 'filament:pageFilters', 'method' => 'reset'])
        ->assertOk()->assertExactJson(['result' => ['filters' => [], 'drafts' => ['region' => null]]]);
    $this->postJson('/admin/sales', ['component' => 'orders::chart', 'method' => 'applyFilters', 'arguments' => ['filter' => 'month', 'filters' => []]])
        ->assertOk();
    $this->postJson('/admin/sales', ['component' => 'orders::chart.plot', 'method' => 'filament:refresh', 'chartFilters' => ['orders::chart' => ['filter' => 'month', 'filters' => []]]])
        ->assertOk()->assertJsonPath('result.props.data.datasets.0.label', 'month:none');
});

it('forgets stored filters that no longer pass validation', function (): void {
    $settings = (object) ['regions' => ['north' => 'North', 'south' => 'South']];
    registerFilteredSales(static fn (Page $page): Page => $page->filtersForm([
        Select::make('region')->options(static fn (): array => $settings->regions)->default('north'),
    ]));

    $this->postJson('/admin/sales', ['component' => 'filament:pageFilters', 'method' => 'apply', 'arguments' => ['filters' => ['region' => 'south']]])->assertOk();
    $settings->regions = ['north' => 'North'];
    $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.filters.applied', ['region' => 'north']);
    $settings->regions = ['north' => 'North', 'south' => 'South'];
    $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.filters.applied', ['region' => 'north']);
});

it('shows, hides and builds components from page filters', function (): void {
    registerFilteredSales(static fn (Page $page): Page => $page->content([
        Stat::make('South only', 1)->key('south')
            ->visible(static fn (Context $context): bool => ($context->getPageFilters()['region'] ?? null) === 'south'),
        Section::make('Regions')->key('regions')
            ->schema(static fn (Context $context): array => [Text::make('Showing ' . ($context->getPageFilters()['region'] ?? 'all'))]),
    ]));

    $schema = $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');

    expect($schema[0])->toMatchArray(['key' => 'south', 'hidden' => true, 'pageState' => ['pageFilters']])
        ->and($schema[1]['pageState'])->toBe(['pageFilters']);

    $this->postJson('/admin/sales', ['component' => 'south', 'method' => 'filament:refresh', 'pageFilters' => ['region' => 'south']])
        ->assertOk()->assertJsonPath('result.props.value', '1');
    // A component the filters hide again stays in place, following them.
    $this->postJson('/admin/sales', ['component' => 'south', 'method' => 'filament:refresh', 'pageFilters' => ['region' => 'north']])
        ->assertOk()->assertExactJson(['result' => ['type' => 'stat', 'key' => 'south', 'hidden' => true, 'props' => [], 'pageState' => ['pageFilters']]]);
    $this->postJson('/admin/sales', ['component' => 'regions',  'method' => 'filament:refresh', 'pageFilters' => ['region' => 'south']])
        ->assertOk()->assertJsonPath('result.schema.0.props.content', 'Showing south');
});

it('lets a component read page filters on a page without a filters form', function (): void {
    Panel::make('admin')->pages([Page::make('sales')->content([
        Text::make(static fn (Context $context): string => 'Filters: ' . count($context->getPageFilters())),
    ])])->register();

    $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Filters: 0')
        ->assertJsonMissingPath('props.page.schema.0.pageState');
});

it('refreshes the component whose visibility reads filters without subscribing its fixed children', function (): void {
    registerFilteredSales(static fn (Page $page): Page => $page->content([
        Section::make('North')->key('north')
            ->visible(static fn (Context $context): bool => ($context->getPageFilters()['region'] ?? null) === 'north')
            ->schema([Stat::make('Total', 5)->key('total')->poll('5s')]),
        Section::make('Filtered schema')->key('schema')
            ->schema(static function (Context $context): array {
                $context->getPageFilters();

                return [Stat::make('Private', 7)->key('private')->hidden()];
            }),
    ]));

    $schema = $this->get('/admin/sales', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');

    expect($schema[0]['pageState'])->toBe(['pageFilters'])
        ->and($schema[0]['schema'][0])->not->toHaveKey('pageState');

    $this->postJson('/admin/sales', [
        'component' => 'north.total', 'method' => 'filament:refresh',
        'arguments' => ['components' => ['north.total', 'north']],
        'pageFilters' => ['region' => 'south'],
    ])->assertOk()
        ->assertJsonPath('result.0.status', 200)
        ->assertJsonPath('result.0.result.pageState', ['pageFilters'])
        ->assertJsonPath('result.1.status', 200)
        ->assertJsonPath('result.1.result.pageState', ['pageFilters']);
    $this->postJson('/admin/sales', ['component' => 'schema.private', 'method' => 'filament:refresh', 'pageFilters' => ['region' => 'north']])
        ->assertNotFound();
});
