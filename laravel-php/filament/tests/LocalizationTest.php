<?php

use Filament\Forms\Components\Form;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Illuminate\Support\Facades\Lang;

class LocalizedStatusSelect extends Select
{
    public function getType(): string
    {
        return 'status-select';
    }
}

it('uses each request locale for the panel and its browser controls', function (): void {
    Panel::make('admin')->register();
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/localization.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($cases as $case) {
        app()->setLocale($case['locale']);
        $props = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props');

        expect($props['page']['title'])->toBe($case['dashboard'])
            ->and($props['localization']['locale'])->toBe($case['locale'])
            ->and($props['localization']['direction'])->toBe($case['direction']);

        if ($case['translations'] === []) {
            expect($props['localization']['translations'])->toBeEmpty();
        } else {
            expect($props['localization']['translations'])->toMatchArray($case['translations']);
        }
    }
});

it('uses the fallback language for plural forms without changing the request locale', function (): void {
    Panel::make('admin')->register();
    app()->setLocale('fr');
    Lang::setFallback('ar');

    $props = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.localization');

    expect($props['locale'])->toBe('fr')
        ->and($props['pluralLocales']['filament-schemas::components.inbox.outstanding'])->toBe('ar');
});

it('uses application overrides without exposing other language lines', function (): void {
    Panel::make('admin')->register();
    app()->setLocale('ar');
    Lang::addLines(['pages/dashboard.title' => 'الرئيسية'], 'ar', 'filament-panels');
    Lang::addLines(['table.actions.filter.label' => 'تصفية', 'table.private' => 'Private'], 'ar', 'filament-tables');

    $props = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props');

    expect($props['page']['title'])->toBe('الرئيسية')
        ->and($props['localization']['translations'])->toHaveKey('filament-tables::table.actions.filter.label')
        ->and($props['localization']['translations']['filament-tables::table.actions.filter.label'])->toBe('تصفية')
        ->and($props['localization']['translations'])->not->toContain('Private');

    app()->setLocale('en');
    Lang::addLines(['table.actions.filter.label' => 'Refine'], 'en', 'filament-tables');
    $props = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props');

    expect($props['localization']['translations'])->toBe(['filament-tables::table.actions.filter.label' => 'Refine']);
});

it('resolves field defaults and Laravel validation for each request without translating saved values', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')
            ->fillUsing(static fn (): array => ['name' => 'Dashboard'])
            ->submitUsing(static fn () => null)
            ->schema([
                LocalizedStatusSelect::make('active')->boolean(falseLabel: 'No'),
                TextInput::make('name')->label('Name')->required(),
            ]),
    ])])->register();

    Lang::addLines(['validation.required' => 'حقل :attribute مطلوب.'], 'ar');

    foreach (['ar' => ['نعم', 'حقل name مطلوب.'], 'en' => ['Yes', 'The name field is required.']] as $locale => [$yes, $error]) {
        app()->setLocale($locale);
        $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.schema.0.props.state.name', 'Dashboard')
            ->assertJsonPath('props.page.schema.0.schema.0.props.options.0.label', $yes)
            ->assertJsonPath('props.page.schema.0.schema.0.props.options.1.label', 'No');
        $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => '']])
            ->assertOk()->assertJsonPath('errors.name', $error);
    }
});
