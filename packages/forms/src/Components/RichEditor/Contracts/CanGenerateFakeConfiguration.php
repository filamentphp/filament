<?php

declare(strict_types=1);

namespace Filament\Forms\Components\RichEditor\Contracts;

use Faker\Generator;

interface CanGenerateFakeConfiguration
{
    /**
     * @return array<string, mixed>
     */
    public static function generateFakeConfiguration(Generator $faker): array;
}
