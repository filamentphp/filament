<?php

use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Page;
use Filament\Schemas\Components\Text;

enum PlanColor: string
{
    case Premium = 'brand-2';
    case Invalid = 'Brand';
}

enum NumericColor: int
{
    case Red = 1;
}

it('renders application enum values in fixed colors, callbacks and browser expressions', function (): void {
    $page = Page::make('plans')->content([
        Text::make('Fixed')->color(PlanColor::Premium),
        Text::make('Callback')->color(static fn (): PlanColor => PlanColor::Premium),
        Text::make('Expression')->color(Expression::when(Expression::state('plan')->is('free'), then: Color::Indigo, otherwise: PlanColor::Premium)),
    ]);

    $schema = $page->getProps(app(Context::class), '/plans')['schema'];

    expect($schema[0]['props']->color)->toBe('brand-2')
        ->and($schema[1]['props']->color)->toBe('brand-2')
        ->and($schema[2]['props']->color)->toBe('brand-2')
        ->and($schema[2]['expressions']->color['if'][1])->toBe(['value' => 'indigo'])
        ->and($schema[2]['expressions']->color['if'][2])->toBe(['value' => 'brand-2']);
});

it('restores gray when a callback or expression returns `null` without losing the alternative', function (): void {
    $page = Page::make('colors')->content([
        Text::make('Callback')->color(static fn (): ?string => null),
        Text::make('Expression')->color(Expression::when(Expression::state('plan')->is('pro'), then: 'brand', otherwise: null)),
        Text::make('Plan')->color(Expression::switch(Expression::state('plan'), otherwise: null, cases: [[null, Color::Indigo], ['free', null]])),
    ]);

    $schema = $page->getProps(app(Context::class), '/colors')['schema'];

    expect($schema[0]['props']->color)->toBe('gray')
        ->and($schema[1]['props']->color)->toBe('gray')
        ->and($schema[1]['expressions']->color['if'][1])->toBe(['value' => 'brand'])
        ->and($schema[1]['expressions']->color['if'][2])->toBe(['value' => 'gray'])
        ->and($schema[2]['props']->color)->toBe('indigo')
        ->and($schema[2]['expressions']->color['cases'])->toBe([[null, ['value' => 'indigo']], ['free', ['value' => 'gray']]])
        ->and($schema[2]['expressions']->color['otherwise'])->toBe(['value' => 'gray']);
});

it('rejects malformed names and integer-backed colors', function (): void {
    foreach (['', '1brand', "brand\n", PlanColor::Invalid, NumericColor::Red, static fn (): NumericColor => NumericColor::Red] as $color) {
        expect(fn (): array => Text::make('Invalid')->color($color)->getProps(app(Context::class)))
            ->toThrow(LogicException::class, 'Unsupported text color');
    }
});
