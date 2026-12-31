<?php

use Filament\Contracts\HasColor;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Get;
use Filament\Forms\SelectOption;
use Filament\Heroicon;
use Filament\Page;
use Filament\Panel;
use Filament\Size;

enum ToggleButtonsTestPriority: int implements HasColor, HasIcon, HasLabel
{
    case Low = 0;
    case High = 1;
    case Urgent = 2;

    public function getLabel(): ?string
    {
        return $this === self::Urgent ? 'Urgent!' : null;
    }

    public function getColor(): string
    {
        return $this === self::Low ? 'gray' : 'danger';
    }

    public function getIcon(): ?Heroicon
    {
        return $this === self::Urgent ? Heroicon::OutlinedFire : null;
    }
}

it('submits `false`, zero and enum cases from single and multiple toggle buttons with their own types', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['liked' => false, 'tags' => [0, 'php'], 'priorities' => [ToggleButtonsTestPriority::Low]])->schema([
            ToggleButtons::make('liked')->boolean()->required(),
            ToggleButtons::make('level')->options([0 => 'Normal', 1 => 'High'])->default(0),
            ToggleButtons::make('tags')->multiple()->options([SelectOption::make(0, 'None'), SelectOption::make('php', 'PHP'), SelectOption::make('go', 'Go')]),
            ToggleButtons::make('priorities')->multiple()->options(ToggleButtonsTestPriority::class),
            ToggleButtons::make('optional')->multiple()->options(['a' => 'A']),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['liked' => '0', 'level' => '0', 'tags' => ['0', 'php'], 'priorities' => ['0'], 'optional' => []])
        ->assertJsonPath('props.page.schema.0.schema.0.props.multiple', false)
        ->assertJsonPath('props.page.schema.0.schema.2.props.multiple', true);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'liked' => '0', 'level' => '0', 'tags' => ['go', '0'], 'priorities' => ['2', '0'], 'optional' => [],
    ]])->assertOk()->assertJsonMissingPath('errors');

    expect($submitted)->toBe([
        'liked' => false,
        'level' => '0',
        'tags' => ['go', 0],
        'priorities' => [ToggleButtonsTestPriority::Urgent, ToggleButtonsTestPriority::Low],
        'optional' => [],
    ]);
});

it('rejects values the browser sends that are not enabled options, even with styling or a missing button', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('plan')->default('free'),
            ToggleButtons::make('status')
                ->options(static fn (Get $get): array => $get('plan') === 'free' ? ['draft' => 'Draft'] : ['draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived'])
                ->disableOptionWhen(static fn (string $value): bool => $value === 'archived')
                ->colors(['secret' => 'danger'])
                ->tooltips(['archived' => 'Archived posts can’t be chosen.']),
            ToggleButtons::make('tags')->multiple()->options(['php' => 'PHP', 'go' => 'Go', SelectOption::make('rust', 'Rust')->disabled()]),
        ]),
    ])])->register();

    $invalid = [
        ['status' => 'published', 'tags' => []],
        ['status' => 'archived', 'tags' => []],
        ['status' => 'secret', 'tags' => []],
        ['status' => ['draft'], 'tags' => []],
        ['status' => null, 'tags' => ['php', 'php']],
        ['status' => null, 'tags' => ['rust']],
        ['status' => null, 'tags' => 'php'],
        ['status' => null, 'tags' => ['php', 'go', 'unknown']],
    ];

    foreach ($invalid as $state) {
        $key = is_string($state['status']) || is_array($state['status']) ? 'status' : 'tags';
        $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['plan' => 'free', ...$state]])
            ->assertOk()->assertJsonPath("errors.{$key}", "The selected {$key} is invalid.");
    }

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['plan' => 'pro', 'status' => 'published', 'tags' => ['go', 'php']]])
        ->assertOk()->assertJsonMissingPath('errors');
});

it('lets a required multiple choice be empty while editing but rejects it on submit', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            ToggleButtons::make('tags')->multiple()->required()->options(['php' => 'PHP', 'go' => 'Go'])->live(),
            ToggleButtons::make('status')->required()->options(['draft' => 'Draft']),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => ['tags' => [], 'status' => null], 'updated' => ['tags']])
        ->assertOk()->assertJsonMissingPath('errors.tags');

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['tags' => [], 'status' => null]])
        ->assertOk()
        ->assertJsonPath('errors.tags', 'The tags field is required.')
        ->assertJsonPath('errors.status', 'The status field is required.');
});

it('sends colors, icons and labels from enums and `boolean()`, which nonempty settings replace', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            ToggleButtons::make('priority')->options(ToggleButtonsTestPriority::class),
            ToggleButtons::make('override')->options(ToggleButtonsTestPriority::class)
                ->colors([0 => 'info'])
                ->icons(static fn (): array => [1 => Heroicon::OutlinedArrowUp]),
            ToggleButtons::make('reset')->options(ToggleButtonsTestPriority::class)->colors(['0' => 'info'])->colors(null),
            ToggleButtons::make('liked')->boolean(trueLabel: 'Absolutely!'),
            ToggleButtons::make('feedback')->boolean()->colors([1 => 'primary'])->icons([]),
        ]),
    ])])->register();

    $props = fn (int $index): string => "props.page.schema.0.schema.{$index}.props";

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath($props(0) . '.options', [['value' => '0', 'label' => 'Low'], ['value' => '1', 'label' => 'High'], ['value' => '2', 'label' => 'Urgent!']])
        ->assertJsonPath($props(0) . '.colors', ['0' => 'gray', '1' => 'danger', '2' => 'danger'])
        ->assertJsonPath($props(0) . '.icons', ['2' => 'heroicon-o-fire'])
        ->assertJsonPath($props(1) . '.colors', ['0' => 'info'])
        ->assertJsonPath($props(1) . '.icons', ['1' => 'heroicon-o-arrow-up'])
        ->assertJsonPath($props(3) . '.options', [['value' => '1', 'label' => 'Absolutely!'], ['value' => '0', 'label' => 'No']])
        ->assertJsonPath($props(3) . '.colors', ['1' => 'success', '0' => 'danger'])
        ->assertJsonPath($props(3) . '.icons', ['1' => 'forms::components.toggle-buttons.boolean.true', '0' => 'forms::components.toggle-buttons.boolean.false'])
        ->assertJsonPath($props(4) . '.colors', ['1' => 'primary'])
        ->assertJsonPath($props(4) . '.icons', [])
        ->assertJsonPath($props(2) . '.colors', ['0' => 'gray', '1' => 'danger', '2' => 'danger']);

    app()->setLocale('ar');

    try {
        $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath($props(4) . '.options', [['value' => '1', 'label' => 'نعم'], ['value' => '0', 'label' => 'لا']]);
    } finally {
        app()->setLocale('en');
    }
});

it('sends layout, size and tooltip settings and their defaults', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            ToggleButtons::make('plain')->options(['a' => 'A']),
            ToggleButtons::make('styled')->options(['a' => 'A', 'b' => 'B'])
                ->grouped()
                ->inline()
                ->fullWidth()
                ->hiddenButtonLabels()
                ->size(Size::Small)
                ->tooltips(['b' => 'Second'])
                ->columns(['default' => 1, 'md' => 2])
                ->gridDirection('row'),
            ToggleButtons::make('reset')->options(['a' => 'A'])->size('lg')->size(null)->grouped()->grouped(false),
        ]),
    ])])->register();

    $props = fn (int $index): string => "props.page.schema.0.schema.{$index}.props";

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();

    expect($response->json($props(0)))->toMatchArray([
        'multiple' => false, 'inline' => false, 'grouped' => false, 'fullWidth' => false, 'hiddenButtonLabels' => false,
        'size' => 'md', 'colors' => [], 'icons' => [], 'tooltips' => [],
    ])->not->toHaveKeys(['columns', 'gridDirection']);

    expect($response->json($props(1)))->toMatchArray([
        'inline' => true, 'grouped' => true, 'fullWidth' => true, 'hiddenButtonLabels' => true,
        'size' => 'sm', 'tooltips' => ['b' => 'Second'], 'columns' => ['default' => 1, 'md' => 2], 'gridDirection' => 'row',
    ]);

    expect($response->json($props(2)))->toMatchArray(['size' => 'md', 'grouped' => false]);
});

it('keeps the first choice when `multiple()` turns off or on and gives new repeater items a list default in the browser', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['mode' => 'one', 'tags' => ['go', 'php'], 'members' => []])->schema([
            TextInput::make('mode')->live(),
            ToggleButtons::make('tags')->multiple(static fn (Get $get): bool => $get('mode') === 'many')->options(['php' => 'PHP', 'go' => 'Go']),
            Repeater::make('members')->schema([
                ToggleButtons::make('picked')->multiple()->options(['a' => 'A', 'b' => 'B'])->default(['b']),
            ]),
        ]),
    ])])->register();

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.tags', 'go');

    expect(json_encode($response->json('props.page.schema.0.props.localItems')))->toContain('"members.__fi__.picked":["b"]');

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => ['mode' => 'many', 'tags' => 'go', 'members' => []], 'updated' => ['mode']])
        ->assertOk()->assertJsonPath('state.tags', ['go']);
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => ['mode' => 'one', 'tags' => ['php', 'go'], 'members' => []], 'updated' => ['mode']])
        ->assertOk()->assertJsonPath('state.tags', 'php');
});
