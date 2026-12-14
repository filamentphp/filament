<?php

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\DisplayItems;
use Filament\Schemas\Gap;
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

it('scopes a custom display schema to each subject without exposing source keys or allowing writable children', function (): void {
    $directory = new class extends StatusCard implements HasDisplayItems
    {
        public function getItemType(): string
        {
            return 'person';
        }

        public function getDisplayItems(Context $context): DisplayItems
        {
            return DisplayItems::make(['private.key' => ['name' => 'Ada'], 'other' => ['name' => 'Grace']]);
        }
    };
    $directory->schema(static fn (Context $context, array $subject): array => [
        Text::make($subject['name'] . ' ' . $context->getItemIndex())->key('name'),
    ]);
    $context = new Context(Request::create('/'));
    $node = Schema::render([$directory], $context)[0];
    expect($node['props']->status)->toBe('Ready')
        ->and($node['schema'][0]['type'])->toBe('person')
        ->and($node['schema'][0]['schema'][0]['props']->content)->toBe('Ada 0')
        ->and($node['schema'][1]['schema'][0]['props']->content)->toBe('Grace 1')
        ->and(json_encode($node))->not->toContain('private.key');

    $directory->schema([TextInput::make('name')]);
    expect(static fn () => Schema::validate([$directory]))->toThrow(LogicException::class, 'cannot contain');
    $directory->schema(static fn (): array => [TextInput::make('name')]);
    expect(static fn () => Schema::render([$directory], $context))->toThrow(LogicException::class, 'cannot contain');
});

it('refreshes custom display rows from the visible collection after a structural change', function (string $path): void {
    $directory = new class($path) extends StatusCard implements HasDisplayItems
    {
        public function __construct(protected string $path) {}

        public function getItemType(): string
        {
            return 'person';
        }

        public function getDisplayItems(Context $context): DisplayItems
        {
            return DisplayItems::fromState($context, $this->path);
        }
    };
    $form = Form::make('edit')->schema([
        Section::make()->statePath('preview')->schema([$directory->schema([TextEntry::make('name'), TextEntry::make('secret')])]),
        Repeater::make('members')->schema([TextInput::make('name'), TextInput::make('secret')->hidden()->default('Private')]),
    ]);
    Panel::make('admin')->pages([Page::make('teams')->schema([$form])])->register();

    $this->postJson('/admin/teams', [
        'component' => 'edit.members', 'method' => 'delete', 'arguments' => ['item' => 'first'],
        'state' => ['members' => ['first', 'second'], 'members.first.name' => 'Grace', 'members.second.name' => 'Ada'],
    ])->assertOk()->assertJsonCount(1, 'schema.0.schema.0.schema')
        ->assertJsonPath('schema.0.schema.0.schema.0.schema.0.props.state', 'Ada')
        ->assertJsonPath('schema.0.schema.0.schema.0.schema.0.expressions.state.entryState.0.state', 'members.second.name')
        ->assertJsonPath('schema.0.schema.0.schema.0.schema.1.props.state', null)->assertDontSee('Private');
})->with(['../members', '/members']);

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

it('rejects non-boolean expression branches for `Text` and `Section` flags', function (string $componentClass, string $setting, Expression $expression): void {
    $this->withoutExceptionHandling();

    expect(function () use ($componentClass, $setting, $expression): void {
        Panel::make('admin')->pages([
            Page::make('dashboard')->schema([
                $componentClass::make('Published')->{$setting}($expression),
            ]),
        ])->register();

        $this->get('/admin/dashboard', ['X-Inertia' => 'true']);
    })->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
})->with([
    [Text::class, 'badge'],
    [Section::class, 'aside'],
    [Section::class, 'collapsible'],
    [Section::class, 'collapsed'],
    [Section::class, 'hidden'],
    [Section::class, 'visible'],
])->with([
    'selected string' => [Expression::when(Expression::all(), then: '0', otherwise: '1')],
    'unselected then' => [Expression::when(Expression::any(), then: 'false', otherwise: false)],
    'unselected otherwise' => [Expression::when(Expression::all(), then: true, otherwise: null)],
    'unselected case' => [Expression::switch(Expression::value('chosen'), cases: [['other', 0], ['chosen', false]], otherwise: true)],
    'unselected fallback' => [Expression::switch(Expression::value('chosen'), cases: [['chosen', true]], otherwise: [])],
]);

it('rejects invalid inherited `disabled()` branches before sending field expressions', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->schema([
        Form::make('profile')->schema([
            Section::make('Locked')->disabled(Expression::all())->schema([
                Section::make('Details')->disabled(Expression::when(Expression::all(), then: false, otherwise: 'false'))
                    ->schema([TextInput::make('name')]),
            ]),
        ]),
    ])])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
});

it('keeps explicit boolean logic and replaced visibility declarations', function (): void {
    $text = Expression::when(Expression::all(), then: 'false', otherwise: 'true');
    Panel::make('admin')->pages([Page::make('dashboard')->schema([
        Section::make('Logic')->aside($text->not())->collapsible(Expression::all($text))->collapsed(Expression::any($text))
            ->visible(Expression::switch(Expression::value('chosen'), cases: [['chosen', true]], otherwise: false)),
        Section::make('Replaced')->hidden($text)->visible(static fn (): string => 'yes')->hidden(false),
        Section::make('Callback')->visible(static fn (): string => '0'),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.aside', true)
        ->assertJsonPath('props.page.schema.0.props.collapsible', false)
        ->assertJsonPath('props.page.schema.0.props.collapsed', false)
        ->assertJsonStructure(['props' => ['page' => ['schema' => [0 => ['hiddenWhen', 'expressions' => ['aside', 'collapsible', 'collapsed']]]]]])
        ->assertJsonMissingPath('props.page.schema.1.hiddenWhen')
        ->assertJsonPath('props.page.schema.1.props.heading', 'Replaced')
        ->assertJsonPath('props.page.schema.2.hidden', true);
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
    $schema = Schema::make()->columns(['md' => 2, 'xl' => 3])->gap(Gap::Compact)->components([Text::make('Original')->key('content')]);
    $first = Section::make('First')->key('first')->schema($schema);
    $second = Section::make('Second')->key('second')->schema($schema);
    $schema->columns(3)->gap(Gap::None)->components([Text::make('Changed')]);
    $first->getSchema()->columns(4)->gap(Gap::Default)->components([]);

    Panel::make('admin')->pages([Page::make('layout')->schema([$first, $second])])->register();
    $response = $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk();

    foreach ([0 => 'first', 1 => 'second'] as $index => $key) {
        $response->assertJsonPath("props.page.schema.{$index}.schemaLayout", ['columns' => ['md' => 2, 'xl' => 3], 'gap' => 'compact'])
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
        ->assertJsonPath('props.page.schema.0.schemaLayout', ['columns' => ['lg' => 2]])
        ->assertJsonPath('props.page.schema.1.schemaLayout', ['columns' => ['lg' => 3]]);
});

it('replaces columns, gaps and spans independently and preserves explicit breakpoint values', function (): void {
    $columns = ['default' => 1, 'sm' => 2, '2xl' => 4];
    $span = ['sm' => 'full', 'lg' => 1];
    $schema = Schema::make()->columns(3)->gap(Gap::None)->columns($columns)->gap(Gap::Default);
    $card = app(StatusCard::class)->columnSpanFull()->columnSpan($span)
        ->schema(Schema::make()->columns(['md' => 2])->gap(Gap::Compact)->columns(1));

    Panel::make('admin')->pages([Page::make('layout')->schema($schema->components([
        $card,
        Form::make('settings')->columnSpan(2)->columnSpanFull(),
        Section::make('Reset')->columnSpanFull()->columnSpan(1)->schema(Schema::make()->gap(Gap::None)->gap(Gap::Default)),
    ]))])->register();

    $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schemaLayout', ['columns' => $columns])
        ->assertJsonPath('props.page.schema.0.columnSpan', $span)
        ->assertJsonPath('props.page.schema.0.schemaLayout', ['gap' => 'compact'])
        ->assertJsonPath('props.page.schema.1.columnSpan', ['default' => 'full'])
        ->assertJsonMissingPath('props.page.schema.2.columnSpan')
        ->assertJsonMissingPath('props.page.schema.2.schemaLayout');
});

it('overrides only the configured child layout settings regardless of `schema()` order', function (): void {
    $shared = Schema::make()->columns(3)->gap(Gap::Compact)->components([Text::make('Shared')]);

    Panel::make('admin')->pages([Page::make('layout')->schema([
        Section::make('Contact')->columns(4)->columns(['md' => 2])->schema($shared),
        app(StatusCard::class)->schema(static fn (): Schema => $shared)->gap(Gap::None),
        Form::make('reset')->gap(Gap::None)->gap(Gap::Default)->schema($shared)->columns(2)->columns(1),
        Section::make('Original')->schema(static fn (): Schema => $shared),
    ])])->register();

    $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schemaLayout', ['columns' => ['md' => 2], 'gap' => 'compact'])
        ->assertJsonPath('props.page.schema.1.schemaLayout', ['columns' => ['lg' => 3], 'gap' => 'none'])
        ->assertJsonMissingPath('props.page.schema.2.schemaLayout')
        ->assertJsonPath('props.page.schema.3.schemaLayout', ['columns' => ['lg' => 3], 'gap' => 'compact']);
});

it('rejects child layout settings on components without children', function (): void {
    foreach ([Text::make('Title'), TextInput::make('name'), Select::make('country')] as $component) {
        expect(fn () => $component->columns(2))->toThrow(LogicException::class);
        expect(fn () => $component->gap(Gap::Compact))->toThrow(LogicException::class);
        expect(fn () => $component->schema(Schema::make()->columns(2)))->toThrow(LogicException::class);
        expect(fn () => $component->schema(Schema::make()->gap(Gap::None)))->toThrow(LogicException::class);
    }
});

it('rejects invalid column counts and spans at configuration time', function (array | int $value): void {
    expect(fn () => Schema::make()->columns($value))->toThrow(LogicException::class);
    expect(fn () => Section::make()->columns($value))->toThrow(LogicException::class);
    expect(fn () => Section::make()->columnSpan($value))->toThrow(LogicException::class);
})->with([
    0, -1, [[]], [[2]], [['xs' => 2]], [['md' => 2, 'xl' => 0]], [['lg' => -1]],
    [['sm' => '2']], [['sm' => true]], [['sm' => 1.5]], [['sm' => null]], [['sm' => 'auto']],
]);

it('allows `full` only on spans', function (): void {
    expect(fn () => Schema::make()->columns(['md' => 'full']))->toThrow(LogicException::class);
});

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
