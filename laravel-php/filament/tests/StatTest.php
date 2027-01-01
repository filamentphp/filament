<?php

use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Stat;
use Illuminate\Support\HtmlString;

it('shows zero and other filled values, and a translated placeholder for blank ones', function (): void {
    Panel::make('admin')->pages([Page::make('stats')->content([
        Stat::make('Zero', 0),
        Stat::make('Zero text', '0'),
        Stat::make('False', false),
        Stat::make('Null', value: null),
        Stat::make('Empty', '')->placeholder(''),
        Stat::make('Whitespace', '   ')->placeholder('Unknown'),
    ])])->register();

    app()->setLocale('ar');
    $schema = $this->get('/admin/stats', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');

    expect(array_column(array_column($schema, 'props'), 'value'))->toBe(['0', '0', 'false', null, null, null])
        ->and($schema[3]['props']['placeholder'])->toBe('لا توجد بيانات')
        ->and($schema[4]['props']['placeholder'])->toBe('لا توجد بيانات')
        ->and($schema[5]['props']['placeholder'])->toBe('Unknown');
});

it('formats a value with the last of `numeric()`, `money()` and `formatStateUsing()`, keeping its unit', function (): void {
    $stat = static fn (): Stat => Stat::make('Revenue', 1234.5)->suffix(' net');

    Panel::make('admin')->pages([Page::make('stats')->content([
        $stat()->money('eur')->numeric(decimalPlaces: 1),
        $stat()->value(123456)->numeric()->money('eur', divideBy: 100),
        $stat()->money('eur')->formatStateUsing(static fn (float $state): string => "~{$state}"),
        Stat::make('Refunds', 0)->money('gbp')->prefix('-'),
        Stat::make('Notes', new HtmlString('<b>5</b>'))->formatStateUsing(static fn (): string => 'five'),
        Stat::make('Hidden', 5)->formatStateUsing(static fn (): ?string => null)->suffix(' net'),
    ])])->register();

    $schema = $this->get('/admin/stats', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');

    expect(array_map(static fn (array $component): array => [$component['props']['prefix'], $component['props']['value'], $component['props']['suffix']], $schema))->toBe([
        [null, '1,234.5', ' net'],
        [null, '€1,234.56', ' net'],
        [null, '~1234.5', ' net'],
        ['-', '£0.00', null],
        [null, ['html' => '<b>5</b>', 'plain' => '5'], null],
        [null, null, null],
    ]);
});

it('describes a trend only when the developer gives no description', function (): void {
    Panel::make('admin')->pages([Page::make('stats')->content([
        Stat::make('Up', 1)->chart(collect([2, null, 5])),
        Stat::make('Flat', 1)->chart([4, 1, 4]),
        Stat::make('Single', 1)->chart([null, 4]),
        Stat::make('Described', 1)->chart([5, 2])->description('Fewer returns'),
        Stat::make('Revenue', 1)->chart(['Mon' => '12.50', 'Tue' => '7']),
    ])])->register();

    app()->setLocale('ar');
    $schema = $this->get('/admin/stats', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');

    expect(array_column(array_column($schema, 'props'), 'description'))
        ->toBe(['ارتفاع إجمالي', 'لا تغيير إجمالي', null, 'Fewer returns', 'انخفاض إجمالي'])
        ->and($schema[4]['props']['chart'])->toBe(['values' => [12.5, 7], 'labels' => ['Mon', 'Tue']]);
});

it('reads its value and trend on each load and refresh, and stops when the stat is hidden', function (): void {
    $report = (object) ['visible' => true, 'reads' => 0];

    Panel::make('admin')->pages([Page::make('stats')->content([
        Stat::make('Orders', static fn (): int => ++$report->reads)
            ->chart(static fn (): array => [$report->reads, $report->reads * 2])
            ->color(static fn (): string => $report->reads > 1 ? 'danger' : 'success')
            ->visible(static fn (): bool => $report->visible)
            ->lazyLoaded()
            ->poll('5s'),
    ])])->register();

    $this->get('/admin/stats', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.key', 'orders::stat')
        ->assertJsonPath('props.page.schema.0.lazyLoaded.target', 'component');
    expect($report->reads)->toBe(0);

    $this->postJson('/admin/stats', ['component' => 'orders::stat', 'method' => 'filament:load'])->assertOk()
        ->assertJsonPath('result.props.value', '1')
        ->assertJsonPath('result.props.chart.values', [1, 2])
        ->assertJsonPath('result.props.chartColor', 'success');
    $this->postJson('/admin/stats', ['component' => 'orders::stat', 'method' => 'filament:refresh'])->assertOk()
        ->assertJsonPath('result.props.value', '2')
        ->assertJsonPath('result.props.chartColor', 'danger');

    $report->visible = false;
    $this->postJson('/admin/stats', ['component' => 'orders::stat', 'method' => 'filament:refresh'])->assertNotFound();
    expect($report->reads)->toBe(2);
});

it('requires a stable key for a refreshed stat without evaluating its label', function (): void {
    Schema::validate([Stat::make(static fn (): never => throw new RuntimeException, 1)->realtime()]);
})->throws(LogicException::class, 'Give this stat a key() or a fixed label.');

it('rejects a chart point that is not a finite number', function (): void {
    Panel::make('admin')->pages([Page::make('stats')->content([
        Stat::make('Revenue', 1)->chart([1, '1e999']),
    ])])->register();

    $this->withoutExceptionHandling()->get('/admin/stats', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'A stat chart must be an array of finite numbers, numeric strings or null.');
