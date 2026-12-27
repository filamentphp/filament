<?php

namespace Filament\Tests\SpatieSettingsPlugin\Commands\Legacy;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Filament\Support\Commands\FileGenerators\FileGenerationFlag;
use Filament\Tests\TestCase;
use Spatie\LaravelSettings\Settings as BaseSettings;

use function PHPUnit\Framework\assertFileExists;

uses(TestCase::class)->group('serial');

beforeEach(function (): void {
    config()->set('filament.file_generation.flags', [
        FileGenerationFlag::PANEL_CLUSTER_CLASSES_OUTSIDE_DIRECTORIES,
        FileGenerationFlag::PARTIAL_IMPORTS,
    ]);

    $this->withoutMockingConsoleOutput();
});

it('can generate a page class', function (): void {
    $this->artisan('make:filament-settings-page', [
        'name' => 'ManageSettings',
        'settings' => Settings::class,
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Pages/ManageSettings.php'));
    expect(file_get_contents($path))
        ->toMatchSnapshot();
});

it('can generate a page class in a nested directory', function (): void {
    $this->artisan('make:filament-settings-page', [
        'name' => 'Site/ManageSettings',
        'settings' => Settings::class,
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Pages/Site/ManageSettings.php'));
    expect(file_get_contents($path))
        ->toMatchSnapshot();
});

it('can generate a page class in a cluster', function (): void {
    $this->artisan('make:filament-cluster', [
        'name' => 'Site',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    require_once app_path('Filament/Clusters/Site.php');

    $this->artisan('make:filament-settings-page', [
        'name' => 'ManageSettings',
        'settings' => Settings::class,
        '--cluster' => app()->getNamespace() . 'Filament\\Clusters\\Site',
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Clusters/Site/Pages/ManageSettings.php'));
    expect(file_get_contents($path))
        ->toMatchSnapshot();
});

it('can generate a page class with a generated form schema', function (): void {
    $this->artisan('make:filament-settings-page', [
        'name' => 'ManageSettings',
        'settings' => Settings::class,
        '--generate' => true,
        '--panel' => 'admin',
        '--no-interaction' => true,
    ]);

    assertFileExists($path = app_path('Filament/Pages/ManageSettings.php'));
    expect(file_get_contents($path))
        ->toMatchSnapshot();
});

class Settings extends BaseSettings
{
    public string $string;

    public ?string $nullableString = null;

    public bool $bool;

    public int $int;

    public ?int $nullableInt = null;

    public float $float;

    public ?float $nullableFloat = null;

    public DateTimeInterface $dateTimeInterface;

    public DateTime $dateTime;

    public DateTimeImmutable $dateTimeImmutable;

    public CarbonInterface $carbonInterface;

    public Carbon $carbon;

    public CarbonImmutable $carbonImmutable;

    public ?DateTimeInterface $nullableDateTimeInterface = null;

    public ?DateTime $nullableDateTime = null;

    public ?DateTimeImmutable $nullableDateTimeImmutable = null;

    public ?CarbonInterface $nullableCarbonInterface = null;

    public ?Carbon $nullableCarbon = null;

    public ?CarbonImmutable $nullableCarbonImmutable = null;

    public SettingsPropertyEnum $enum;

    public ?SettingsPropertyEnum $nullableEnum = null;

    public string $image;

    public ?string $nullableImage = null;

    public string $id;

    public float $cost;

    public static function group(): string
    {
        return 'settings';
    }
}

enum SettingsPropertyEnum: string
{
    case One = 'one';

    case Two = 'two';

    case Three = 'three';
}
