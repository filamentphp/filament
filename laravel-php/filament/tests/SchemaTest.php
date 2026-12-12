<?php

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schema\Components\Component;
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;
use Illuminate\Http\Request;

it('renders nested components through the public extension API with absolute keys', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Section::make('Welcome')->key('welcome')->description('Start here.')
                ->schema(static fn (): never => throw new RuntimeException('The replaced schema callback ran'))
                ->schema([
                    Section::make('Unkeyed')->schema([
                        Text::make('Old')->content('Choose a page.')->key('intro'),
                        app(StatusCard::class)->key('0')->schema(static fn (): array => [Text::make('Nested')]),
                    ]),
                ]),
            Text::make('Outside'),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.page.schema', [
            [
                'type' => 'section',
                'key' => 'welcome',
                'props' => ['heading' => 'Welcome', 'description' => 'Start here.'],
                'schema' => [[
                    'type' => 'section',
                    'props' => ['heading' => 'Unkeyed', 'description' => null],
                    'schema' => [
                        ['type' => 'text', 'key' => 'welcome.intro', 'props' => ['content' => 'Choose a page.', 'color' => 'gray', 'size' => null, 'weight' => null, 'badge' => false]],
                        ['type' => 'status-card', 'key' => 'welcome.0', 'props' => ['status' => 'Ready'], 'schema' => [
                            ['type' => 'text', 'props' => ['content' => 'Nested', 'color' => 'gray', 'size' => null, 'weight' => null, 'badge' => false]],
                        ]],
                    ],
                ]],
            ],
            ['type' => 'text', 'props' => ['content' => 'Outside', 'color' => 'gray', 'size' => null, 'weight' => null, 'badge' => false]],
        ]);
});

it('resolves callbacks per request and sends no hidden content or children', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Section::make('Old')->heading(static fn (Request $http): string => $http->header('X-Heading', 'Welcome'))
                ->description(static fn ($request): ?string => $request->header('X-Description'))
                ->schema([Text::make('Unused')->key('duplicate'), Text::make('Unused')->key('duplicate')])
                ->schema(static fn (Context $context): array => [
                    Text::make(static fn (Request $http, Text $component): string => $http->header('X-Content', 'Ready')),
                    Text::make('Classified')->key('secret')
                        ->visible(static fn (Context $context): bool => $context->request->header('X-Secret') === 'yes'),
                ]),
            Section::make(static fn (): never => throw new RuntimeException('Hidden heading evaluated'))
                ->key('hidden')
                ->hidden(static fn (Context $context): bool => $context->request->header('X-Show') !== 'yes')
                ->schema(static fn (): never => throw new RuntimeException('Hidden children evaluated')),
        ]),
    ])->register();

    foreach (['First', 'Second'] as $content) {
        $response = $this->get('/admin/dashboard', [
            'X-Inertia' => 'true', 'X-Heading' => $content, 'X-Content' => $content,
        ])->assertOk()
            ->assertJsonPath('props.page.schema.0.props.heading', $content)
            ->assertJsonPath('props.page.schema.0.props.description', null)
            ->assertJsonPath('props.page.schema.0.schema.0.props.content', $content)
            ->assertJsonPath('props.page.schema.0.schema.1.hidden', true)
            ->assertJsonMissingPath('props.page.schema.0.schema.1.props.content')
            ->assertJsonMissingPath('props.page.schema.1.schema');

        expect($response->getContent())->not->toContain('Classified');
        expect(json_decode($response->getContent())->props->page->schema[1]->props)->toBeObject()->toEqual((object) []);
    }

    $this->get('/admin/dashboard', ['X-Inertia' => 'true', 'X-Secret' => 'yes'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.content', 'Classified')
        ->assertJsonMissingPath('props.page.schema.0.schema.1.hidden');
});

it('replaces `Text` styling callbacks and clears optional typography', function (): void {
    $replaced = static fn (): never => throw new RuntimeException('Replaced styling evaluated');
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Text::make('Reset')
                ->color($replaced)->color('info')
                ->size($replaced)->size(null)
                ->weight($replaced)->weight(null)
                ->badge($replaced)->badge(false),
            Text::make('Hidden')->hidden()
                ->color($replaced)->size($replaced)->weight($replaced)->badge($replaced),
            Text::make('Truthy')->badge(static fn (): string => 'yes'),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props', [
            'content' => 'Reset', 'color' => 'info', 'size' => null, 'weight' => null, 'badge' => false,
        ])
        ->assertJsonMissingPath('props.page.schema.0.expressions')
        ->assertJsonPath('props.page.schema.1.hidden', true)
        ->assertJsonMissingPath('props.page.schema.1.props.color')
        ->assertJsonPath('props.page.schema.2.props.badge', true);
});

it('rejects non-boolean `Text::badge()` expression results', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Text::make('Published')->badge(Expression::when(Expression::all(), then: '0', otherwise: '1')),
        ]),
    ])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
});

it('includes rejected `Text` styling values in errors', function (string $setting, string $value, string $source): void {
    $configuration = match ($source) {
        'fixed' => $value,
        'callback' => static fn (): string => $value,
        'expression' => Expression::when(Expression::value(true)->is(true), then: $value, otherwise: 'unused'),
    };
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([Text::make('Invalid')->{$setting}($configuration)]),
    ])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, "Unsupported text {$setting} ['{$value}'].");
})->with([['color', 'bad name'], ['size', 'huge'], ['weight', 'heavy']])->with(['fixed', 'callback', 'expression']);

it('rejects duplicate static keys without running request callbacks', function (): void {
    expect(fn () => Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Section::make(static fn (): never => throw new RuntimeException('Heading evaluated'))->key('settings')->schema([
                Text::make('First')->key('name'),
                Section::make('Unkeyed')->schema([Text::make('Second')->key('name')]),
            ]),
        ]),
    ])->register())->toThrow(LogicException::class, 'More than one component has the key [settings.name].');

    expect(fn () => Panel::make('admin')->pages([DuplicateKeysPage::class])->register())
        ->toThrow(LogicException::class, 'More than one component has the key [settings.name].');
});

it('rejects duplicate keys from request-dependent schemas', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Text::make('First')->key('same'),
            Section::make('Dynamic')->schema(static fn (): array => [Text::make('Second')->key('same')]),
        ]),
    ])->register();

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'More than one component has the key [same].');
});

it('snapshots schema configuration without changing component keys', function (): void {
    $schema = Schema::make()->columns(2)->components([Text::make('Original')->key('content')]);
    $first = Section::make('First')->key('first')->schema($schema);
    $second = Section::make('Second')->key('second')->schema($schema);
    $schema->columns(3)->components([Text::make('Changed')]);
    $first->getSchema()->columns(4)->components([]);

    Panel::make('admin')->pages([Page::make('layout')->schema([$first, $second])])->register();
    $response = $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk();

    foreach ([0 => 'first', 1 => 'second'] as $index => $key) {
        $response->assertJsonPath("props.page.schema.{$index}.schemaColumns", 2)
            ->assertJsonPath("props.page.schema.{$index}.schema.0.key", $key . '.content')
            ->assertJsonPath("props.page.schema.{$index}.schema.0.props.content", 'Original');
    }
});

it('replaces schema values and callbacks without running replaced callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('layout')->schema([
        Section::make('Fixed')->schema(static fn (): never => throw new RuntimeException('Replaced callback'))
            ->schema(Schema::make()->columns(2)->components([Text::make('Fixed')])),
        Section::make('Dynamic')->schema(Schema::make()->columns(4))
            ->schema(static fn (): Schema => Schema::make()->columns(3)->components([Text::make('Dynamic')])),
    ])])->register();

    $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schemaColumns', 2)
        ->assertJsonPath('props.page.schema.1.schemaColumns', 3);
});

it('rejects non-positive schema columns', function (int $columns): void {
    expect(fn () => Schema::make()->columns($columns))->toThrow(LogicException::class);
})->with([0, -1]);

it('checks fixed slot keys without evaluating callbacks and injects the owning component', function (): void {
    $section = Section::make('Billing')->key('billing')
        ->header(static fn (): never => throw new RuntimeException('Replaced slot evaluated'))
        ->header([Text::make('Summary')->key('summary')])
        ->footer(static fn (Section $component): array => [Text::make($component->getKey())]);
    Schema::validate([$section]);
    Panel::make('admin')->pages([Page::make('dashboard')->schema([$section])])->register();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.content', 'billing');

    expect(fn () => Schema::validate([
        Section::make('Billing')->key('billing')->header([
            Text::make('First')->key('same'), Text::make('Second')->key('same'),
        ]),
    ]))->toThrow(LogicException::class, '[billing.header.same]');
});

it('rejects invalid slot names', function (string $name): void {
    expect(fn () => Section::make('Billing')->slot($name, []))->toThrow(LogicException::class);
})->with(['', '1header', 'header.note', '../header', 'héader']);

it('keeps form root schemas fixed', function (): void {
    expect(fn () => Form::make('settings')->schema(static fn (): Schema => Schema::make()))->toThrow(LogicException::class);
});

it('rejects children and schema callbacks on text without evaluating them', function (): void {
    foreach ([[], Schema::make()] as $schema) {
        $text = Text::make('Content');
        expect($text->schema($schema))->toBe($text);
        expect($text->getSchema()->getComponents())->toBe([]);
    }

    foreach ([[Text::make('Child')], Schema::make()->components([Text::make('Child')]), static fn (): never => throw new RuntimeException('Leaf schema evaluated')] as $schema) {
        expect(fn () => Text::make('Content')->schema($schema))->toThrow(LogicException::class);
    }
});

class StatusCard extends Component
{
    public function getType(): string
    {
        return 'status-card';
    }

    public function getProps(Context $context): array
    {
        return ['status' => 'Ready'];
    }
}

class DuplicateKeysPage extends Page
{
    public function getSchema(): Schema
    {
        return Schema::make()->components([
            Text::make('First')->key('settings.name'),
            Text::make('Second')->key('settings.name'),
        ]);
    }
}
