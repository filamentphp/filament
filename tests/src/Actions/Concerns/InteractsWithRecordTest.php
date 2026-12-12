<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Tests\TestCase;

uses(TestCase::class);

describe('title case model labels', function (): void {
    it('capitalizes each word of the model label', function (): void {
        app()->setLocale('en');

        $action = Action::make('send')
            ->modelLabel('message item')
            ->pluralModelLabel('message items');

        expect($action->getTitleCaseModelLabel())
            ->toBe('Message Item')
            ->and($action->getTitleCasePluralModelLabel())
            ->toBe('Message Items');
    });

    it('capitalizes `i` as `İ` for Turkish', function (): void {
        app()->setLocale('tr');

        $action = Action::make('send')
            ->modelLabel('ileti')
            ->pluralModelLabel('iletiler');

        expect($action->getTitleCaseModelLabel())
            ->toBe('İleti')
            ->and($action->getTitleCasePluralModelLabel())
            ->toBe('İletiler');
    });
});
