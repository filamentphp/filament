<?php

namespace Filament\Testing;

use Illuminate\Foundation\Testing\TestCase;
use Orchestra\Testbench\TestCase as Testbench;

function page(TestCase | Testbench $test, string $url): TestPage
{
    return app(TestPage::class, ['test' => $test, 'url' => $url]);
}
