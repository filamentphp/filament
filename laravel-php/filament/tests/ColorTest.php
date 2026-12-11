<?php

use Filament\Color;
use Filament\Context;
use Filament\Page;
use Filament\Schema\Components\Text;

it('rejects malformed and duplicate registrations and untyped color configuration', function (): void {
    expect(fn () => Color::single('bad; color: red'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Color::palette('brand'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Color::palette('brand', 100, 100))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Color::palette('brand', 1001))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Page::make('colors')->colors(Color::single('navy'), Color::pair('navy')))->toThrow(InvalidArgumentException::class);

    $context = app(Context::class);
    expect(fn () => Text::make('Invalid callback')->color(static fn (): string => 'navy')->getProps($context))
        ->toThrow(LogicException::class)
        ->and(fn () => Text::make('Invalid')->color('navy')->getProps($context))->toThrow(LogicException::class);
});
