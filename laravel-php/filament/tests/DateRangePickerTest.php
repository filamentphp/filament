<?php

use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateRangePicker;
use Filament\Forms\Components\Form;
use Filament\Forms\Enums\DateRangePreset;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;

it('keeps a date range as one object through edits and formats both endpoints in the field locale', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->submitUsing(static function (array $data) use (&$saved): void {
            $saved[] = $data;
        })->schema([
            DateRangePicker::make('period')->native()->date(false)->time()
                ->format('d/m/Y')->displayFormat('j F Y')->locale('fr')->timezone('America/Los_Angeles')
                ->default(['28/02/2028', '29/02/2028'])
                ->fillUsing(static fn (array $state): array => ['start' => $state[0], 'end' => $state[1]])
                ->submitUsing(static fn (array $state): array => [$state['start'], $state['end']]),
        ]),
    ])])->register();

    $initial = ['start' => '2028-02-28', 'end' => '2028-02-29'];
    $this->get('/admin/events', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.period', $initial)
        ->assertJsonPath('props.page.schema.0.schema.0.props.displayText', '28 février 2028 – 29 février 2028')
        ->assertJsonPath('props.page.schema.0.schema.0.props.presets', [])
        ->assertJsonPath('props.page.schema.0.schema.0.props.native', false)
        ->assertJsonPath('props.page.schema.0.schema.0.props.date', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.time', false);

    $period = ['start' => '2028-03-29', 'end' => '2028-04-01'];
    $state = compact('period');
    $this->postJson('/admin/events', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['period'], 'old' => ['period' => $initial], 'state' => $state,
    ])->assertOk()->assertJsonMissingPath('state.period');
    $this->postJson('/admin/events', [
        'component' => 'form.period', 'method' => 'format', 'arguments' => ['value' => $period], 'state' => $state,
    ])->assertOk()->assertJsonPath('result', '29 mars 2028 – 1 avril 2028');
    $this->postJson('/admin/events', [
        'component' => 'form.period', 'method' => 'format', 'state' => $state,
        'arguments' => ['value' => ['start' => '2028-02-29', 'end' => '2028-02-30']],
    ])->assertOk()->assertJsonPath('result', null);
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => $state])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($saved)->toBe([['period' => ['29/03/2028', '01/04/2028']]]);
});

it('resolves ordered presets and day limits from the current form and replaces earlier settings', function (): void {
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->schema([
            DatePicker::make('day')->default('2026-05-02'),
            DateRangePicker::make('all')->presets()->minDays(1)->maxDays(90),
            DateRangePicker::make('period')->presets()->presets(static fn (): array => [
                DateRangePreset::WeekToDate,
                'Sale' => static fn (Get $get): array => [$get('day'), CarbonImmutable::parse('2026-05-08')],
                DateRangePreset::Yesterday,
            ])->minDays(static fn (): int => 2)->maxDays(4)->maxDays(null)->closeOnDateSelection(false),
            DateRangePicker::make('none')->presets()->presets(false),
        ]),
    ])])->register();

    $this->get('/admin/events', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.presets', [
            'today', 'yesterday', 'weekToDate', 'pastSevenDays', 'pastThirtyDays', 'monthToDate', 'previousMonth', 'yearToDate',
        ])
        ->assertJsonPath('props.page.schema.0.schema.2.props.presets', [
            'weekToDate', ['label' => 'Sale', 'start' => '2026-05-02', 'end' => '2026-05-08'], 'yesterday',
        ])
        ->assertJsonPath('props.page.schema.0.schema.2.props.minDays', 2)
        ->assertJsonPath('props.page.schema.0.schema.2.props.maxDays', null)
        ->assertJsonPath('props.page.schema.0.schema.2.props.closeOnDateSelection', false)
        ->assertJsonPath('props.page.schema.0.schema.3.props.presets', []);
});

it('checks fixed presets at registration without evaluating callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->schema([
            DateRangePicker::make('period')->presets([
                'Dynamic' => static fn (): never => throw new RuntimeException('Too early'),
                'Sale' => ['2026-04-10', '2026-04-01'],
            ]),
        ]),
    ])])->register();
})->throws(LogicException::class, 'The [Sale] preset needs valid dates in chronological order.');

it('rejects malformed ranges even when optional and counts inclusive calendar days across a clock change', function (): void {
    config(['app.timezone' => 'America/New_York']);
    $saved = [];
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->submitUsing(static function (array $data) use (&$saved): void {
            $saved[] = $data;
        })->schema([
            DateRangePicker::make('period')->minDate('2026-03-07')->maxDate('2026-03-18')
                ->disabledDates(['2026-03-12'])->minDays(1)->maxDays(static fn (): int => 3)
                ->validationMessages(['max' => 'At most :max days.']),
        ]),
    ])])->register();

    foreach ([
        '', ' ', false, 0, [], '2026-03-07', ['2026-03-07', '2026-03-08'],
        ['start' => '2026-03-07', 'end' => null],
        ['start' => '2026-03-07', 'end' => '2026-03-08', 'extra' => 'untrusted'],
        ['start' => '2026-03-07', 'end' => ['2026-03-08']],
        ['start' => '2026-03-07', 'end' => '2026-03-08T00:00'],
        ['start' => '2026-03-07', 'end' => '2026-3-8'],
        ['start' => '2026-03-07', 'end' => '2026-02-30'],
        ['start' => '2026-03-06', 'end' => '2026-03-07'],
        ['start' => '2026-03-11', 'end' => '2026-03-12'],
        ['start' => '2026-03-12', 'end' => '2026-03-13'],
        ['start' => '2026-03-07', 'end' => '2026-03-10'],
    ] as $period) {
        $response = $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => compact('period')]);
        $response->assertOk()->assertJsonStructure(['errors' => ['period']]);
    }

    $response->assertJsonPath('errors.period', 'At most 3 days.');
    $valid = [['start' => '2026-03-07', 'end' => '2026-03-09'], ['start' => '2026-03-18', 'end' => '2026-03-18'], null];

    foreach ($valid as $period) {
        $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => compact('period')])
            ->assertOk()->assertJsonMissingPath('errors');
    }

    expect(array_column($saved, 'period'))->toBe($valid);
});
