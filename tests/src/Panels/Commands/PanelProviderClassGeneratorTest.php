<?php

use Filament\Commands\FileGenerators\PanelProviderClassGenerator;
use Filament\Tests\TestCase;

uses(TestCase::class);

it('generates a panel provider with `DisableBladeIconComponents` first in its middleware list', function (): void {
    $provider = app(
        PanelProviderClassGenerator::class,
        [
            'fqn' => 'App\Providers\Filament\GeneratedPanelProvider',
            'id' => 'generated',
        ],
    )->generate();

    expect($provider)->toMatch('/->middleware\(\[\s*DisableBladeIconComponents::class,/');
});
