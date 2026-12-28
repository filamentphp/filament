<?php

use Filament\Context;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Chart;
use Filament\Schemas\Components\EmptyState;
use Illuminate\Support\HtmlString;

it('loads a single authorized snapshot for the plot, options and assistive content', function (): void {
    $report = (object) ['visible' => true, 'reads' => 0];
    Panel::make('admin')->pages([Page::make('orders')->content([
        Chart::make(static fn (): string => 'line')
            ->heading('Sales')->statePath('report')
            ->visible(static fn (): bool => $report->visible)
            ->lazyLoaded(static fn (Chart $component): bool => $component->getStatePath() === 'report')
            ->lazyLoadingPlaceholder(static fn (Chart $component): HtmlString => new HtmlString('<span>' . $component->getStatePath() . '</span>'))
            ->poll(static fn (Chart $component): ?string => $component->getStatePath() === 'report' ? '1m' : null)
            ->data(static function (Context $context) use ($report): array {
                $context->set('period', 'month');

                return ['datasets' => [['data' => [++$report->reads]]]];
            })
            ->empty(static fn (Context $context, array $data): bool => $context->getString('period') === 'month' || $data['datasets'][0]['data'][0] > 1)
            ->emptyState(static fn (EmptyState $emptyState): EmptyState => $emptyState->description('Try a different period.'))
            ->options(static fn (array $data): array => ['scales' => ['y' => ['max' => $data['datasets'][0]['data'][0] * 2]]])
            ->chartAssistiveContent(static fn (array $data): HtmlString => new HtmlString('Sold <strong>' . $data['datasets'][0]['data'][0] . '</strong>')),
    ])])->register();

    app()->setLocale('ar');
    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.heading', 'لا توجد بيانات للعرض')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.description', 'Try a different period.')
        ->assertJsonPath('props.page.schema.0.schema.1.lazyLoaded.placeholder', '<span>report</span>');
    expect($report->reads)->toBe(0);

    $target = 'sales::report::chart.plot';
    $this->postJson('/admin/orders', ['component' => $target, 'method' => 'filament:load'])->assertOk()
        ->assertJsonPath('result.pollingInterval', 60000)
        ->assertJsonPath('result.props.data.datasets.0.data.0', 1)
        ->assertJsonPath('result.props.options.scales.y.max', 2)
        ->assertJsonPath('result.props.chartAssistiveContent.plain', 'Sold 1');
    $refresh = ['component' => $target, 'method' => 'filament:refresh'];
    $this->postJson('/admin/orders', $refresh)->assertOk()
        ->assertJsonPath('result.props', ['emptyStateHeading' => 'لا توجد بيانات للعرض']);
    $report->visible = false;
    $this->postJson('/admin/orders', $refresh)->assertNotFound();
    expect($report->reads)->toBe(2);
});

it('requires a stable key for a deferred chart without evaluating its heading', function (): void {
    Schema::validate([Chart::make('line')->heading(static fn (): never => throw new RuntimeException)->lazyLoaded()]);
})->throws(LogicException::class, 'Give this chart a key() or a fixed heading.');
