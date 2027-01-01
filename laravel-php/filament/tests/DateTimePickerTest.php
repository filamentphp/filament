<?php

use Filament\Expression;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TimePicker;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Carbon;

it('keeps the app calendar day for model timestamps and partial dates, even with a field timezone', function (): void {
    config(['app.timezone' => 'Pacific/Honolulu']);
    $this->travelTo(Carbon::parse('2025-01-01 00:30:47', 'UTC'));
    $saved = [];
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->submitUsing(static function (array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            DatePicker::make('birthday')->native(false)->format('m-d')->timezone('Asia/Tokyo')->defaultFocusedDate('02-29'),
            DatePicker::make('day')->format('Y-m-d\TH:i:s.uP')->timezone('Asia/Tokyo')->default('2025-01-01T00:00:00.000000Z'),
            DatePicker::make('epoch')->format('U')->timezone('Asia/Tokyo')->default('1752505200'),
        ]),
    ])])->register();

    $state = ['birthday' => null, 'day' => '2024-12-31', 'epoch' => '2025-07-15'];
    $this->get('/admin/events', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', $state)
        ->assertJsonPath('props.page.schema.0.schema.0.props.defaultFocusedDate', '2024-02-29');
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonMissingPath('errors');
    expect($saved)->toBe(['birthday' => null, 'day' => '2024-12-31T00:00:00.000000-10:00', 'epoch' => '1752505200']);
});

it('keeps the stored instant through a refresh and uses the earlier occurrence for a new ambiguous time', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->submitUsing(static function (array $data) use (&$saved): void {
            $saved[] = $data;
        })->schema([
            DateTimePicker::make('start')->native(false)->timezone('America/New_York')
                ->default('2026-11-01 06:30:00')->displayFormat('j F Y H:i')->locale('fr'),
            DatePicker::make('day')->format('d/m/Y')->timezone('America/Los_Angeles')->default('01/11/2026'),
            TimePicker::make('alarm')->seconds(false)->timezone('Asia/Kathmandu')->default('20:00'),
        ]),
    ])])->register();

    $state = ['start' => '2026-11-01T01:30:00-05:00', 'day' => '2026-11-01', 'alarm' => '01:45'];
    $this->get('/admin/events', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', $state)
        ->assertJsonPath('props.page.schema.0.schema.0.props.displayText', '1 novembre 2026 01:30');
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['day'], 'state' => $state])
        ->assertOk()->assertJsonMissingPath('state.alarm')->assertJsonMissingPath('state.start');
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonMissingPath('errors');
    $state['start'] = '2026-11-01T01:30';
    $this->postJson('/admin/events', ['component' => 'form.start', 'method' => 'format', 'arguments' => ['value' => '2026-07-02T12:20'], 'state' => $state])
        ->assertOk()->assertJsonPath('result', '2 juillet 2026 12:20');
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonMissingPath('errors');

    expect($saved)->toBe([
        ['start' => '2026-11-01 06:30:00', 'day' => '01/11/2026', 'alarm' => '20:00'],
        ['start' => '2026-11-01 05:30:00', 'day' => '01/11/2026', 'alarm' => '20:00'],
    ]);
});

it('converts zoned limits to the field timezone and submits model timestamps at the configured precision', function (): void {
    $this->travelTo(Carbon::parse('2026-03-06 01:00:00', 'UTC'));
    $saved = [];
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->submitUsing(static function (array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            DateTimePicker::make('start')->timezone('America/New_York')
                ->minDate(static fn (): Carbon => Carbon::parse('2026-03-05 09:30:23', 'Asia/Tokyo'))
                ->maxDate('2026-03-05T18:00:00+03:00')->default('2026-03-05T15:00:00.123456Z'),
            TimePicker::make('alarm')->format('H:i:s.v')->step(0.001)->default('09:30:21.123'),
        ]),
    ])])->register();

    $state = ['start' => '2026-03-05T10:00:00', 'alarm' => '09:30:21.123'];
    $this->get('/admin/events', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', $state)
        ->assertJsonPath('props.page.schema.0.schema.0.props.minDate', '2026-03-04T19:30:23')
        ->assertJsonPath('props.page.schema.0.schema.0.props.maxDate', '2026-03-05T10:00:00');
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonMissingPath('errors');
    expect($saved)->toBe(['start' => '2026-03-05 15:00:00', 'alarm' => '09:30:21.123']);

    $state['start'] = '13:30:00';
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['alarm'], 'state' => $state])
        ->assertOk()->assertJsonPath('state.start', '2026-03-05T13:30:00');
});

it('only resolves suggestions when the browser can enable the picker', function (): void {
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->schema([
            TimePicker::make('alarm')->readOnly(Expression::all())->datalist(['08:00', '09:00']),
            Section::make('Locked')->disabled()->schema([
                TimePicker::make('start')->datalist(static fn (): never => throw new RuntimeException('Not editable')),
            ]),
            Section::make('Conditional')->disabled(Expression::state('alarm')->is(null))->schema([
                TimePicker::make('end')->datalist(['17:00']),
            ]),
        ]),
    ])])->register();

    $this->get('/admin/events', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.readOnly', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.datalist', ['08:00', '09:00'])
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.datalist', [])
        ->assertJsonPath('props.page.schema.0.schema.2.schema.0.props.disabled', true)
        ->assertJsonPath('props.page.schema.0.schema.2.schema.0.props.datalist', ['17:00']);
});

it('rejects missing clock times, invalid dates and forged limits before submitting', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('events')->content([
        Form::make('form')->submitUsing(static function (array $data) use (&$saved): void {
            $saved[] = $data;
        })->schema([
            DateTimePicker::make('start')->timezone('America/New_York')->native(false)->minutesStep(15),
            DatePicker::make('day')->minDate('2026-03-02')->maxDate('2026-03-07')->disabledDates(['2026-03-04'])
                ->validationMessages(['not_in' => 'Unavailable.']),
            TimePicker::make('alarm')->minDate('09:05')->minutesStep(15)->seconds(false),
        ]),
    ])])->register();

    foreach ([
        ['2026-03-08T02:30', '2026-02-30', '24:00'],
        ['2026-03-08T03:31', '2026-03-01', '09:15'],
        ['2026-11-01T01:30+02:00', '2026-03-08', '08:50'],
        [['not a date'], '2026-03-04', '12:99'],
    ] as [$start, $day, $alarm]) {
        $response = $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => compact('start', 'day', 'alarm')]);
        $response->assertOk()->assertJsonStructure(['errors' => ['start', 'day', 'alarm']]);
    }

    $response->assertJsonPath('errors.day', 'Unavailable.');
    $this->postJson('/admin/events', ['component' => 'form', 'method' => 'submit', 'state' => [
        'start' => '2026-03-08T03:30', 'day' => '2026-03-07', 'alarm' => '09:20',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($saved)->toBe([['start' => '2026-03-08 07:30:00', 'day' => '2026-03-07', 'alarm' => '09:20']]);
});
