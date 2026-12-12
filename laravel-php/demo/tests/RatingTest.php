<?php

use App\Filament\Forms\Rating;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Get;

it('renders and validates the same number of stars for `stars()` callbacks and expressions', function (): void {
    $context = new Context(request());
    $context->set('scale', 'short');

    foreach ([
        static fn (Get $get): int => $get('scale') === 'short' ? 3 : 5,
        Expression::when(Expression::state('scale')->is('short'), then: 3, otherwise: 5),
    ] as $stars) {
        $rating = Rating::make('rating')->stars($stars);
        expect($rating->getProps($context)['stars'])->toBe(3);
        $rules = ['rating' => $rating->getRules($context)];
        expect(validator(['rating' => 3], $rules)->passes())->toBeTrue();

        foreach ([0, 4, 1.5, '3'] as $value) {
            expect(validator(['rating' => $value], $rules)->fails())->toBeTrue();
        }
    }
});

it('rejects a rating with no stars at registration', function (): void {
    Rating::make('rating')->stars(0)->validate();
})->throws(LogicException::class, 'A rating must have at least one star.');
