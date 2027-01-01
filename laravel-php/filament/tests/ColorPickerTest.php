<?php

use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Form;
use Filament\Page;
use Filament\Panel;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

it('resolves preset colors, the loading placeholder and the format from callbacks during the request', function (): void {
    Panel::make('admin')->pages([Page::make('brand')->content([
        Form::make('form')->schema([
            ColorPicker::make('color')
                ->format(static fn (): string => 'rgb')
                ->presetColors(static fn (): Collection => collect(['rgb(239, 68, 68)' => 'Red', 'rgb(17, 24, 39)']))
                ->loadingPlaceholder(static fn (): HtmlString => new HtmlString('<span>Loading colors…</span>'))
                ->eyeDropper()
                ->copyable(),
        ]),
    ])])->register();

    $this->get('/admin/brand', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.format', 'rgb')
        ->assertJsonPath('props.page.schema.0.schema.0.props.presetColors', [
            ['color' => 'rgb(239, 68, 68)', 'label' => 'Red'],
            ['color' => 'rgb(17, 24, 39)', 'label' => 'rgb(17, 24, 39)'],
        ])
        ->assertJsonPath('props.page.schema.0.schema.0.props.loadingPlaceholder', '<span>Loading colors…</span>')
        ->assertJsonPath('props.page.schema.0.schema.0.props.copyMessage', 'Copied')
        ->assertJsonPath('props.page.schema.0.schema.0.props.eyeDropper', true);
});

it('rejects a format the picker does not write', function (): void {
    Panel::make('admin')->pages([Page::make('brand')->content([
        Form::make('form')->schema([ColorPicker::make('color')->format('oklch')]),
    ])])->register();

    $this->withoutExceptionHandling()->get('/admin/brand', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'Unsupported color picker format [oklch].');

it('describes its input as text that may be empty unless it is required', function (): void {
    expect(ColorPicker::make('color')->describeInput())
        ->toBe(['schema' => ['type' => 'string'], 'required' => false, 'nullable' => true])
        ->and(ColorPicker::make('color')->required()->describeInput())
        ->toBe(['schema' => ['type' => 'string', 'minLength' => 1], 'required' => true, 'nullable' => false]);
});
