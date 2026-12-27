<?php

declare(strict_types=1);

namespace Filament\Tests\Tables;

use Filament\Tests\TestCase as BaseTestCase;

class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            TablesServiceProvider::class,
        ];
    }
}
