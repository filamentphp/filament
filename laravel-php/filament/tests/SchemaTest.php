<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Alignment;
use Filament\Breakpoint;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormState;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\IconSize;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Icon;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Contracts\HasDefaultActions;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\DisplayItems;
use Filament\Schemas\HeadingLevel;
use Filament\Schemas\Method;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

it('renders nested components through the public extension API with absolute keys', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Section::make('Welcome')->key('welcome')->description('Start here.')
                ->schema(static fn (): never => throw new RuntimeException('The replaced schema callback ran'))
                ->schema([
                    Section::make('Unkeyed')->schema([
                        Text::make('Old')->content('Choose a page.')->key('intro'),
                        app(StatusCard::class)->key('0')->schema(static fn (): array => ['Nested']),
                    ]),
                ]),
            'Outside',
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
                        ['type' => 'status-card', 'key' => 'welcome.0', 'props' => ['status' => 'Ready', 'disabled' => true], 'schema' => [
                            ['type' => 'text', 'props' => ['content' => 'Nested', 'color' => 'gray', 'size' => null, 'weight' => null, 'badge' => false]],
                        ]],
                    ],
                ]],
            ],
            ['type' => 'text', 'props' => ['content' => 'Outside', 'color' => 'gray', 'size' => null, 'weight' => null, 'badge' => false]],
        ]);
});

it('replaces image settings and sends browser expressions through the public component API', function (): void {
    $avatar = Expression::state('mode')->is('avatar');

    Panel::make('admin')->pages([
        Page::make('images')->content([
            Image::make('/old.png', 'Old')->url('/banner.png')->alt('Banner')
                ->imageSize(72)->imageWidth(null)->imageHeight(null)
                ->circular()->circular(false)->tooltip('Old')->tooltip(null),
            Form::make('settings')->schema([
                TextInput::make('mode')->default('banner'),
                Image::make('/preview.png', Expression::when($avatar, then: '', otherwise: 'Preview'))
                    ->imageWidth(Expression::when($avatar, then: 72, otherwise: '50%'))
                    ->imageHeight(Expression::when($avatar, then: 72, otherwise: null))
                    ->circular($avatar),
            ]),
        ]),
    ])->register();

    $this->get('/admin/images', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props', [
            'url' => '/banner.png', 'alt' => 'Banner', 'imageWidth' => null,
            'imageHeight' => '8rem', 'alignment' => 'start', 'tooltip' => null, 'circular' => false,
        ])
        ->assertJsonPath('props.page.schema.1.schema.1.props.alt', 'Preview')
        ->assertJsonPath('props.page.schema.1.schema.1.props.imageWidth', '50%')
        ->assertJsonPath('props.page.schema.1.schema.1.props.imageHeight', '8rem')
        ->assertJsonPath('props.page.schema.1.schema.1.expressions.alt', [
            'if' => [['eq' => [['state' => 'mode'], ['value' => 'avatar']]], ['value' => ''], ['value' => 'Preview']],
        ]);
});

it('honors conditions on image alignment shortcuts and replaces them with `alignment()`', function (string $shortcut, string $alignment): void {
    Panel::make('admin')->pages([
        Page::make('images')->content([
            Image::make('/office.png', 'Office')->alignRight()->{$shortcut}(false),
            Image::make('/office.png', 'Office')->{$shortcut}(static fn (Request $request): bool => $request->header('X-Align') === 'yes'),
            Image::make('/office.png', 'Office')->{$shortcut}(static fn (): never => throw new RuntimeException('Replaced condition ran'))->alignment(Alignment::End),
        ]),
    ])->register();

    $this->get('/admin/images', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.alignment', 'start')
        ->assertJsonPath('props.page.schema.1.props.alignment', 'start')
        ->assertJsonPath('props.page.schema.2.props.alignment', 'end');

    $this->get('/admin/images', ['X-Inertia' => 'true', 'X-Align' => 'yes'])->assertOk()
        ->assertJsonPath('props.page.schema.1.props.alignment', $alignment);
})->with([
    ['alignStart', 'start'], ['alignCenter', 'center'], ['alignEnd', 'end'],
    ['alignLeft', 'left'], ['alignRight', 'right'],
]);

it('rejects invalid image text from callbacks and inactive expression branches', function (string $setting, bool $expression): void {
    $this->withoutExceptionHandling();

    $value = $expression
        ? Expression::when(Expression::value(true)->is(true), then: 'Valid text', otherwise: false)
        : static fn (): array => ['not text'];

    Panel::make('admin')->pages([
        Page::make('images')->content([Image::make('/office.png', 'Office')->{$setting}($value)]),
    ])->register();

    expect(fn () => $this->get('/admin/images', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, "The image {$setting} must be a string");
})->with(['url', 'alt', 'tooltip'])->with([false, true]);

it('resolves callbacks per request and sends no hidden content or children', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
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
    expect(static fn (): array => Schema::render([$directory], $context))->toThrow(LogicException::class, 'cannot contain');
});

it('refreshes custom display rows from the visible collection after a structural change', function (string $path): void {
    $directory = new class($path) extends StatusCard implements HasDisplayItems
    {
        public function __construct(
            protected string $path,
        ) {}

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
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();

    $this->postJson('/admin/teams', [
        'component' => 'edit.members', 'method' => 'delete', 'arguments' => ['item' => 'first'],
        'state' => ['members' => ['first', 'second'], 'members.first.name' => 'Grace', 'members.second.name' => 'Ada'],
    ])->assertOk()->assertJsonCount(1, 'schema.0.schema.0.schema')
        ->assertJsonPath('schema.0.schema.0.schema.0.schema.0.props.state', 'Ada')
        ->assertJsonPath('schema.0.schema.0.schema.0.schema.0.expressions.state.entryState.0.state', 'members.second.name')
        ->assertJsonPath('schema.0.schema.0.schema.0.schema.1.props.state', null)->assertDontSee('Private');
})->with(['../members', '/members']);

it('distinguishes literal strings from `HtmlString` in schemas, lists and content slots', function (): void {
    $label = '<strong>A &amp; B</strong>';
    $html = new HtmlString($label);
    $content = ['html' => $label, 'plain' => 'A & B'];

    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            $html,
            UnorderedList::make(static fn (): array => [$label, '0', $html]),
            TextEntry::make('plan')->state('Pro')->belowLabel($html),
            TextEntry::make('price')->state('10')->belowContent(static fn (): HtmlString => $html),
            Section::make('Details')->footer(Schema::end($html)),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', $content)
        ->assertJsonPath('props.page.schema.1.schema.0.props.content', $label)
        ->assertJsonPath('props.page.schema.1.schema.1.props.content', '0')
        ->assertJsonPath('props.page.schema.1.schema.2.props.content', $content)
        ->assertJsonPath('props.page.schema.2.schema.0.schema.0.props.content', $content)
        ->assertJsonPath('props.page.schema.3.schema.0.schema.0.props.content', $content)
        ->assertJsonPath('props.page.schema.4.schema.0.schema.0.props.content', $content);
});

it('resolves `HtmlString` content with the current form state', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Form::make('billing')->schema([
                TextInput::make('name')->default('A & B'),
                Text::make(static fn (Get $get): HtmlString => new HtmlString('<b>' . e($get('name')) . '</b>')),
            ]),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.content', ['html' => '<b>A &amp; B</b>', 'plain' => 'A & B']);
});

it('rejects rich content in an inactive `Text` expression branch', function (): void {
    $expression = Expression::when(Expression::value(true)->is(true), then: 'Read', otherwise: ['html' => '<b>Paid</b>', 'plain' => 'Paid']);
    Panel::make('admin')->pages([Page::make('dashboard')->content([Text::make($expression)])])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'Text content expressions must return strings.');
});

it('clears `Text` content without evaluating a replaced callback', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Text::make(content: null)->content('Plain'),
            Text::make(static fn (): never => throw new RuntimeException('Replaced content evaluated'))->content(null),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Plain')
        ->assertJsonPath('props.page.schema.1.props.content', '');
});

it('replaces `Text` styling callbacks and clears optional typography', function (): void {
    $replaced = static fn (): never => throw new RuntimeException('Replaced styling evaluated');
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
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

it('rejects non-boolean expression branches for boolean settings', function (string $componentClass, string $setting, Expression $expression): void {
    $this->withoutExceptionHandling();

    expect(function () use ($componentClass, $setting, $expression): void {
        Panel::make('admin')->pages([
            Page::make('dashboard')->content([
                match ($componentClass) {
                    Action::class => Action::make('help')->url('/help')->{$setting}($expression),
                    Button::class => Action::make('help')->url('/help')->trigger(Button::make()->{$setting}($expression)),
                    Modal::class => Action::make('details')->modal(Modal::make()->{$setting}($expression)),
                    default => $componentClass::make('Published')->{$setting}($expression),
                },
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
    [Action::class, 'requiresConfirmation'],
    [Button::class, 'outlined'],
    [Button::class, 'hiddenLabel'],
    [Modal::class, 'slideOver'],
    [Modal::class, 'stickyHeader'],
    [Modal::class, 'stickyFooter'],
    [Modal::class, 'closeButton'],
    [Modal::class, 'closeByClickingAway'],
    [Modal::class, 'closeByEscaping'],
    [Modal::class, 'autofocus'],
])->with([
    'selected string' => [Expression::when(Expression::all(), then: '0', otherwise: '1')],
    'unselected then' => [Expression::when(Expression::any(), then: 'false', otherwise: false)],
    'unselected otherwise' => [Expression::when(Expression::all(), then: true, otherwise: null)],
    'unselected case' => [Expression::switch(Expression::value('chosen'), cases: [['other', 0], ['chosen', false]], otherwise: true)],
    'unselected fallback' => [Expression::switch(Expression::value('chosen'), cases: [['chosen', true]], otherwise: [])],
]);

it('rejects invalid inherited `disabled()` branches before sending field expressions', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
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
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Section::make('Logic')->aside($text->not())->collapsible(Expression::all($text))->collapsed(Expression::any($text))
            ->visible(Expression::switch(Expression::value('chosen'), cases: [['chosen', true]], otherwise: false)),
        Section::make('Replaced')->hidden($text)->visible(static fn (): string => 'yes')->hidden(false),
        Section::make('Callback')->visible(static fn (): string => '0'),
        Action::make('details')->requiresConfirmation($text)->trigger(Button::make()->outlined($text->not())->badge($text))
            ->modal(Modal::make()->stickyFooter($text)->stickyFooter(Expression::any($text))->eyebrow($text)),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.aside', true)
        ->assertJsonPath('props.page.schema.0.props.collapsible', false)
        ->assertJsonPath('props.page.schema.0.props.collapsed', false)
        ->assertJsonStructure(['props' => ['page' => ['schema' => [0 => ['hiddenWhen', 'expressions' => ['aside', 'collapsible', 'collapsed']]]]]])
        ->assertJsonMissingPath('props.page.schema.1.hiddenWhen')
        ->assertJsonPath('props.page.schema.1.props.heading', 'Replaced')
        ->assertJsonPath('props.page.schema.2.hidden', true)
        ->assertJsonMissingPath('props.page.schema.3.props.requiresConfirmation')
        ->assertJsonMissingPath('props.page.schema.3.expressions.requiresConfirmation')
        ->assertJsonPath('props.page.schema.3.props.outlined', true)
        ->assertJsonPath('props.page.schema.3.expressions.outlined.not.if.1.value', 'false')
        ->assertJsonPath('props.page.schema.3.props.badge', 'false')
        ->assertJsonPath('props.page.schema.3.surfaces.modal.props.stickyFooter', false)
        ->assertJsonPath('props.page.schema.3.surfaces.modal.expressions.stickyFooter.any.0.if.1.value', 'false')
        ->assertJsonPath('props.page.schema.3.surfaces.modal.props.eyebrow', 'false');
});

it('includes rejected `Text` styling values in errors', function (string $setting, string $value, string $source): void {
    $configuration = match ($source) {
        'fixed' => $value,
        'callback' => static fn (): string => $value,
        'expression' => Expression::when(Expression::value(true)->is(true), then: $value, otherwise: 'unused'),
    };
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([Text::make('Invalid')->{$setting}($configuration)]),
    ])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, sprintf('Unsupported %s [%s].', $setting === 'weight' ? 'font weight' : "text {$setting}", var_export($value, true)));
})->with([['color', 'bad name'], ['size', 'huge'], ['weight', 'heavy']])->with(['fixed', 'callback', 'expression']);

it('restores standalone icon defaults for callbacks and browser expressions', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Icon::make('brand-mark')->color('danger')->color(static fn () => null)->size(IconSize::Large)->size('')->tooltip('Old')->tooltip(null),
        Icon::make('brand-mark')->color(Expression::when(Expression::all(), then: 'success', otherwise: null))
            ->size(Expression::when(Expression::all(), then: 'xl', otherwise: '')),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props', ['icon' => 'brand-mark', 'color' => 'primary', 'size' => null])
        ->assertJsonPath('props.page.schema.1.expressions.color.if.2.value', 'primary')
        ->assertJsonPath('props.page.schema.1.expressions.size.if.2.value', null);
});

it('rejects unsupported standalone icon sizes even in inactive branches', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Icon::make('brand-mark')->size(Expression::when(Expression::all(), then: '2xl', otherwise: '3xl')),
    ])])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, "Unsupported icon size ['3xl'].");
});

it('rejects section icon sizes the icon cannot draw', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([Section::make('Billing')->icon('heroicon-credit-card')->iconSize(Expression::when(Expression::value(true)->is(true), then: 'lg', otherwise: '2xl'))]),
    ])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, "Unsupported section icon size ['2xl'].");
});

it('requires a key or a fixed heading to persist whether a section is collapsed', function (): void {
    expect(fn () => Schema::validate([Section::make(static fn (): string => 'Billing')->collapsible()->persistCollapsed()]))
        ->toThrow(LogicException::class, 'A section needs a key() or a fixed heading to persist whether it is collapsed.');

    expect(fn () => Schema::validate([Section::make()->collapsible()->persistCollapsed()]))
        ->toThrow(LogicException::class, 'A section needs a key() or a fixed heading to persist whether it is collapsed.');

    Schema::validate([Section::make('Billing')->collapsible()->persistCollapsed()]);
    Schema::validate([Section::make(Expression::when(Expression::state('draft')->isFilled(), then: 'Draft', otherwise: 'Billing'))->key('billing')->collapsible()->persistCollapsed()]);
    Schema::validate([Section::make()->persistCollapsed()->persistCollapsed(false)]);
});

it('preserves relative tab keys when nested and resolves dynamic labels and badges', function (): void {
    expect(static fn () => Schema::validate([Tab::make(static fn (): string => 'Home')]))
        ->toThrow(LogicException::class, 'A tab needs a key() or a fixed label.');

    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Section::make('Contact')->key('contact')->schema([
                Tabs::make()->persistTabInQueryString()->persistTabInQueryString(null)->tabs(static fn (): array => [
                    Tab::make(static fn (): string => 'Home')->key('home.address')
                        ->badge(0)->badgeTooltip(static fn (string $badge): string => "{$badge} residents"),
                    Tab::make('Work')->statePath('work.address')->badge(1)->badge(null),
                ]),
            ]),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.schema.0.props.tabQueryStringKey')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.key', 'contact.home.address')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.tabKey', 'home.address')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.badgeTooltip', '0 residents')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.tabKey', 'work::work.address::tab')
        ->assertJsonMissingPath('props.page.schema.0.schema.0.schema.1.props.badge');
});

it('isolates tab configuration callbacks from eager and lazy badge reads', function (): void {
    $badge = static fn (Context $context): string => $context->getString('name');
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Form::make('edit')->schema([
                TextInput::make('name')->default('Ada'),
                Tabs::make()->tabs([
                    Tab::make('Profile')->id(static function (Context $context): string {
                        $context->set('name', 'changed');

                        return 'profile';
                    })->badge($badge),
                    Tab::make('Billing')->key('billing')->lazyLoadedBadge(static function (Context $context): bool {
                        $context->set('name', 'changed');

                        return true;
                    })->badge($badge),
                ]),
            ]),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.badge', 'Ada');
    $this->postJson('/admin/dashboard', ['component' => 'edit.billing', 'form' => 'edit', 'method' => 'getBadge', 'state' => ['name' => 'Grace']])
        ->assertOk()
        ->assertJsonPath('result.props.badge', 'Grace');
});

it('infers a section key from a fixed heading only when the section needs one', function (): void {
    expect(Section::make('Rate limiting')->schema([Text::make('Plain')])->getKey())->toBeNull()
        ->and(Section::make('Rate limiting')->persistCollapsed()->getKey())->toBe('rate-limiting::section')
        ->and(Section::make('Rate limiting')->persistCollapsed()->persistCollapsed(false)->getKey())->toBeNull()
        ->and(Section::make('Billing')->statePath('settings')->footer('Prices exclude tax.')->getKey())->toBe('billing::settings::section')
        ->and(Section::make('Billing')->footer('Prices exclude tax.')->footer(null)->getKey())->toBeNull()
        ->and(Section::make('Activity')->lazyLoaded()->getKey())->toBe('activity::section')
        ->and(Section::make('Activity')->schema(Schema::make()->lazyLoaded()->components(['Recent']))->getKey())->toBe('activity::section')
        ->and(Section::make('Sales')->poll('10s')->getKey())->toBe('sales::section')
        ->and(Section::make('Sales')->realtime()->getKey())->toBe('sales::section')
        ->and(Section::make('Tools')->methods(['lookup' => Method::make(static fn (): string => 'Found')])->getKey())->toBe('tools::section')
        ->and(Section::make('Billing')->key('billing')->persistCollapsed()->getKey())->toBe('billing')
        ->and(Section::make('Billing')->key('billing')->key(null)->persistCollapsed()->getKey())->toBe('billing::section')
        ->and(Section::make(static fn (): string => 'Billing')->persistCollapsed()->getKey())->toBeNull()
        ->and(Section::make(Expression::when(Expression::state('draft')->isFilled(), then: 'Draft', otherwise: 'Billing'))->persistCollapsed()->getKey())->toBeNull()
        ->and(Section::make('!!!')->persistCollapsed()->getKey())->toBeNull()
        ->and(Section::make()->persistCollapsed()->getKey())->toBeNull();
});

it('addresses the content of a section by the key inferred from its heading', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Section::make('Rate limiting')->schema([Text::make('Plain')->key('plain')]),
            Section::make('Billing')->afterHeader([Text::make('Summary')->key('summary')])->schema([Text::make('Total')->key('total')]),
            Section::make('Shipping')->afterHeader([Text::make('Summary')->key('summary')]),
        ]),
    ])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.key')
        ->assertJsonPath('props.page.schema.0.schema.0.key', 'plain')
        ->assertJsonPath('props.page.schema.1.key', 'billing::section')
        ->assertJsonPath('props.page.schema.1.schema.0.key', 'billing::section.afterHeader')
        ->assertJsonPath('props.page.schema.1.schema.0.schema.0.key', 'billing::section.afterHeader.summary')
        ->assertJsonPath('props.page.schema.1.schema.1.key', 'billing::section.total')
        ->assertJsonPath('props.page.schema.2.schema.0.schema.0.key', 'shipping::section.afterHeader.summary');
});

it('rejects duplicate static keys without running request callbacks', function (): void {
    expect(fn () => Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Section::make(static fn (): never => throw new RuntimeException('Heading evaluated'))->key('settings')->schema([
                Text::make('First')->key('name'),
                Section::make('Unkeyed')->schema([Text::make('Second')->key('name')]),
            ]),
        ]),
    ])->register())->toThrow(LogicException::class, 'More than one component has the key [settings.name].');

    expect(fn () => Panel::make('admin')->pages([DuplicateKeysPage::class])->register())
        ->toThrow(LogicException::class, 'More than one component has the key [settings.name].');

    expect(fn () => Schema::validate([
        TextInput::make('email')
            ->suffixAction(static fn (): never => throw new RuntimeException('Action evaluated'))
            ->suffixAction(ActionGroup::make('tools')->actions([Action::make('edit'), Action::make('edit')])),
    ]))->toThrow(LogicException::class, 'More than one component has the key [email.@suffixActions.tools.edit].');
});

it('rejects duplicate keys from request-dependent schemas', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Text::make('First')->key('same'),
            Section::make('Dynamic')->schema(static fn (): array => [Text::make('Second')->key('same')]),
        ]),
    ])->register();

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'More than one component has the key [same].');
});

it('snapshots schema configuration without changing component keys', function (): void {
    $schema = Schema::make()->columns(['md' => 2, 'xl' => 3])->dense()->components([Text::make('Original')->key('content')]);
    $first = Section::make('First')->key('first')->schema($schema);
    $second = Section::make('Second')->key('second')->schema($schema);
    $schema->columns(3)->gap(false)->components([Text::make('Changed')]);
    $first->getSchema()->columns(4)->gap()->components([]);

    Panel::make('admin')->pages([Page::make('layout')->content([$first, $second])])->register();
    $response = $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk();

    foreach ([0 => 'first', 1 => 'second'] as $index => $key) {
        $response->assertJsonPath("props.page.schema.{$index}.schemaLayout", ['columns' => ['md' => 2, 'xl' => 3], 'gap' => 'compact'])
            ->assertJsonPath("props.page.schema.{$index}.schema.0.key", $key . '.content')
            ->assertJsonPath("props.page.schema.{$index}.schema.0.props.content", 'Original');
    }
});

it('replaces schema values and callbacks without running replaced callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('layout')->content([
        Section::make('Fixed')->schema(static fn (): never => throw new RuntimeException('Replaced callback'))
            ->schema(Schema::make()->columns()->components([Text::make('Fixed')])),
        Section::make('Dynamic')->schema(Schema::make()->columns(4))
            ->schema(static fn (): Schema => Schema::make()->columns(3)->components([Text::make('Dynamic')])),
    ])])->register();

    $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schemaLayout', ['columns' => ['lg' => 2]])
        ->assertJsonPath('props.page.schema.1.schemaLayout', ['columns' => ['lg' => 3]]);
});

it('merges column and span breakpoints independently of gaps', function (): void {
    $columns = ['default' => 1, 'sm' => 2, '2xl' => 4];
    $span = ['sm' => 'full', 'lg' => 1];
    $schema = Schema::make()->columns(3)->gap(false)->columns($columns)->gap();
    $card = app(StatusCard::class)->columnSpanFull()->columnSpan($span)
        ->schema(Schema::make()->columns(['md' => 2])->dense()->columns(1));

    Panel::make('admin')->pages([Page::make('layout')->content($schema->components([
        $card,
        Form::make('settings')->columnSpan(2)->columnSpanFull(),
        Section::make('Reset')->columnSpanFull()->columnSpan(1)->schema(Schema::make()->gap(false)->gap()),
    ]))])->register();

    $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schemaLayout', ['columns' => ['lg' => 3, ...$columns]])
        ->assertJsonPath('props.page.schema.0.columnSpan', ['default' => 'full', ...$span])
        ->assertJsonPath('props.page.schema.0.schemaLayout', ['columns' => ['md' => 2, 'lg' => 1], 'gap' => 'compact'])
        ->assertJsonPath('props.page.schema.1.columnSpan', ['default' => 'full', 'lg' => 2])
        ->assertJsonPath('props.page.schema.2.columnSpan', ['default' => 1, 'lg' => 1])
        ->assertJsonMissingPath('props.page.schema.2.schemaLayout');
});

it('overrides only the configured child layout settings regardless of `schema()` order', function (): void {
    $shared = Schema::make()->columns(3)->dense()->components([Text::make('Shared')]);

    Panel::make('admin')->pages([Page::make('layout')->content([
        Section::make('Contact')->columns()->columns(['md' => 2])->schema($shared),
        app(StatusCard::class)->schema(static fn (): Schema => $shared)->gap(false),
        Form::make('reset')->gap(false)->gap()->dense(false)->schema($shared)->columns(2)->columns(1),
        Section::make('Original')->schema(static fn (): Schema => $shared),
    ])])->register();

    $this->get('/admin/layout', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schemaLayout', ['columns' => ['lg' => 2, 'md' => 2], 'gap' => 'compact'])
        ->assertJsonPath('props.page.schema.1.schemaLayout', ['columns' => ['lg' => 3], 'gap' => 'none'])
        ->assertJsonPath('props.page.schema.2.schemaLayout', ['columns' => ['lg' => 1]])
        ->assertJsonPath('props.page.schema.3.schemaLayout', ['columns' => ['lg' => 3], 'gap' => 'compact']);
});

it('rejects child layout settings on components without children', function (): void {
    foreach ([Text::make('Title'), EmptyState::make('No results'), Callout::make('Note'), TextInput::make('name'), Select::make('country')] as $component) {
        expect(fn () => $component->columns(2))->toThrow(LogicException::class);
        expect(fn () => $component->dense())->toThrow(LogicException::class);
        expect(fn () => $component->schema(Schema::make()->columns(2)))->toThrow(LogicException::class);
        expect(fn () => $component->schema(Schema::make()->gap(false)))->toThrow(LogicException::class);
    }
});

it('rejects invalid column counts and spans at configuration time', function (array | int $value): void {
    expect(fn (): Schema => Schema::make()->columns($value))->toThrow(LogicException::class);
    expect(fn (): Section => Section::make()->columns($value))->toThrow(LogicException::class);
    expect(fn (): Section => Section::make()->columnSpan($value))->toThrow(LogicException::class);
    expect(fn (): Grid => Grid::make()->columnStart($value))->toThrow(LogicException::class);
})->with([
    0, -1, [[]], [[2]], [['xs' => 2]], [['md' => 2, 'xl' => 0]], [['lg' => -1]],
    [['sm' => '2']], [['sm' => true]], [['sm' => 1.5]], [['sm' => 'auto']], [['@8xl' => 2]], [['!@xs' => 2]],
]);

it('allows `full` only on spans', function (): void {
    expect(fn (): Schema => Schema::make()->columns(['md' => 'full']))->toThrow(LogicException::class);
});

it('replaces only the implicit `Grid` defaults and unsets individual breakpoints with `null`', function (): void {
    $columns = ['@3xs' => 1, '@7xl' => 5, '!@2xl' => 4];
    $grid = Grid::make(2)->columns($columns)->columnSpan('full')->columnStart(2)->columnOrder(-2);

    expect(Grid::make()->getSchema()->getColumns())->toBe(['lg' => 2])
        ->and(Grid::make()->columns($columns)->getSchema()->getColumns())->toBe($columns)
        ->and(Grid::make()->schema(Schema::make()->columns($columns))->getSchema()->getColumns())->toBe($columns)
        ->and(Grid::make(columns: null)->getSchema()->getLayoutProps())->toBe([])
        ->and($grid->getSchema()->getColumns())->toBe(['lg' => 2, ...$columns])
        ->and($grid->columns(null)->getSchema()->getColumns())->toBe($columns)
        ->and($grid->getColumnSpan())->toBe(['default' => 1, 'lg' => 'full'])
        ->and($grid->columnSpan(['lg' => null])->columnSpanFull()->getColumnSpan())->toBe(['default' => 'full'])
        ->and($grid->columnStart(null)->getColumnStart())->toBe([])
        ->and($grid->columnOrder(['md' => 0, 'lg' => null])->getColumnOrder())->toBe(['md' => 0]);
});

it('resolves grid callbacks only on visible renders, in isolation and after filling later fields', function (): void {
    $unused = static fn (): never => throw new LogicException('An unused setting ran.');
    $calls = [];
    $form = Form::make('edit')->columns(static fn (Get $get): int => $get('address.mode') === 'wide' ? 3 : 1)
        ->columnOrder(static fn (Get $get): int => $get('address.mode') === 'wide' ? -1 : 1)
        ->schema([
            Group::make(static fn (): array => [
                Grid::make()->hidden()->columns($unused)->columnSpan($unused)->columnStart($unused)->columnOrder($unused)->gridContainer($unused)->dense($unused),
            ]),
            Group::make([
                app(StatusCard::class)->columns(['md' => $unused])->columns(['md' => static function (StatusCard $component, Get $get, Set $set) use (&$calls): int {
                    $calls[] = [$component->getType(), $get('mode')];
                    $set('mode', 'changed');

                    return 2;
                }])->columns(static fn (Get $get): int => $get('mode') === 'wide' ? 3 : 1)
                    ->gap($unused)->gap(static fn (): ?bool => null)
                    ->dense(static fn (Get $get): bool => $get('mode') === 'wide')
                    ->gridContainer($unused)->gridContainer(false)
                    ->schema(Schema::make()->columns($unused)->gap(static fn (Get $get): bool => $get('mode') === 'wide')->dense($unused)),
                TextInput::make('mode')->default('wide')
                    ->columnSpan(static fn (string $state): int => $state === 'wide' ? 2 : 1)
                    ->columnStart(['@xs' => static fn (Get $get): int => $get('mode') === 'wide' ? 3 : 1])
                    ->columnOrder(['lg' => static fn (): ?int => null]),
            ])->statePath('address'),
        ]);

    Schema::validate([$form]);
    expect($calls)->toBe([]);
    $node = Schema::render([$form], new Context(Request::create('/')))[0];
    [$card, $field] = $node['schema'][1]['schema'];

    expect($calls)->toBe([['status-card', 'wide']])
        ->and($node['columnOrder'])->toBe(['lg' => -1])
        ->and($node['schemaLayout'])->toBe(['columns' => ['lg' => 3]])
        ->and($node['schema'][0]['schema'][0]['hidden'])->toBeTrue()
        ->and($card)->not->toHaveKey('gridContainer')
        ->and($card['schemaLayout'])->toBe(['columns' => ['md' => 2, 'lg' => 3], 'gap' => 'compact'])
        ->and($field['columnSpan'])->toBe(['default' => 1, 'lg' => 2])
        ->and($field['columnStart'])->toBe(['@xs' => 3])
        ->and($field)->not->toHaveKey('columnOrder');
});

it('updates the form grid once per full render and clears it when no settings remain', function (): void {
    $calls = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->columns(static function (Get $get) use (&$calls): ?int {
            $calls[] = $get('mode');

            return $get('mode') === 'wide' ? 3 : null;
        })->schema(Schema::make()->gap(static fn (Get $get): bool => $get('mode') !== 'wide')->components([
            TextInput::make('mode')->default('wide')->live(),
            TextInput::make('name')->live()->partiallyRenderComponentsAfterStateUpdated(['mode']),
        ]))->submitUsing(static fn () => null),
        Form::make('fixed')->columns(2)->columnSpanFull()->gridContainer()->schema([TextInput::make('mode')->live()])->submitUsing(static fn () => null),
    ])])->register();

    $update = ['component' => 'profile', 'method' => 'afterStateUpdated', 'state' => ['mode' => 'normal', 'name' => 'Ada']];
    $this->postJson('/admin/settings', [...$update, 'updated' => ['name'], 'old' => ['name' => '']])
        ->assertOk()->assertJsonStructure(['nodes'])->assertJsonMissingPath('schemaLayout');
    $this->postJson('/admin/settings', [...$update, 'updated' => ['mode'], 'old' => ['mode' => 'wide']])
        ->assertOk()->assertJsonStructure(['schema', 'schemaLayout'])->assertJsonPath('schemaLayout', null);
    $this->postJson('/admin/settings', [...$update, 'method' => 'submit'])
        ->assertOk()->assertJsonPath('submitted.state.mode', 'wide')->assertJsonMissingPath('submitted.schemaLayout')
        ->assertJsonPath('schemaLayout', ['columns' => ['lg' => 3], 'gap' => 'none']);

    expect($calls)->toBe(['normal', 'wide']);

    $this->postJson('/admin/settings', [...$update, 'component' => 'fixed', 'updated' => ['mode'], 'old' => ['mode' => 'wide']])
        ->assertOk()->assertJsonStructure(['schema'])->assertJsonMissingPath('schemaLayout')->assertJsonMissingPath('gridPlacement');
    $this->postJson('/admin/settings', [...$update, 'component' => 'fixed', 'method' => 'submit'])
        ->assertOk()->assertJsonStructure(['submitted' => ['schema']])->assertJsonMissingPath('schemaLayout')->assertJsonMissingPath('gridPlacement');
});

it('replaces the complete form grid placement from its own draft or refilled state only on full renders', function (): void {
    $calls = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->columns(2)->columnOrder(0)
            ->columnSpan(static function (Get $get) use (&$calls): int {
                $calls[] = $get('mode');

                return $get('mode') === 'wide' ? 2 : 1;
            })->columnStart(['md' => static fn (Get $get): ?int => $get('mode') === 'wide' ? 2 : null])
            ->gridContainer(static fn (Get $get): bool => $get('mode') === 'wide')
            ->schema([
                TextInput::make('mode')->default('wide')->live(),
                TextInput::make('name')->live()->partiallyRenderComponentsAfterStateUpdated(['mode']),
            ])->submitUsing(static fn () => null),
        Form::make('other')->columnOrder(static fn (Get $get): ?int => $get('mode') === 'wide' ? -1 : null)
            ->schema([TextInput::make('mode')->live()]),
    ])])->register();

    $update = ['component' => 'profile', 'method' => 'afterStateUpdated', 'state' => ['mode' => 'normal', 'name' => 'Ada']];
    $this->postJson('/admin/settings', [...$update, 'updated' => ['name'], 'old' => ['name' => '']])
        ->assertOk()->assertJsonStructure(['nodes'])->assertJsonMissingPath('gridPlacement');
    $this->postJson('/admin/settings', [...$update, 'updated' => ['mode'], 'old' => ['mode' => 'wide']])
        ->assertOk()->assertJsonMissingPath('schemaLayout')->assertJsonPath('gridPlacement', [
            'columnSpan' => ['default' => 1, 'lg' => 1], 'columnOrder' => ['lg' => 0],
        ]);
    $this->postJson('/admin/settings', [...$update, 'method' => 'submit'])
        ->assertOk()->assertJsonMissingPath('submitted.gridPlacement')->assertJsonPath('gridPlacement', [
            'columnSpan' => ['default' => 1, 'lg' => 2], 'columnStart' => ['md' => 2], 'columnOrder' => ['lg' => 0], 'gridContainer' => true,
        ]);
    expect($calls)->toBe(['normal', 'wide']);

    $this->postJson('/admin/settings', [...$update, 'component' => 'other', 'updated' => ['mode'], 'old' => ['mode' => 'wide']])
        ->assertOk()->assertJsonStructure(['schema', 'gridPlacement'])->assertJsonPath('gridPlacement', null);
});

it('injects resolved entry and collection state into grid callbacks without resolving it twice', function (): void {
    $calls = 0;
    [$entry, $list] = Schema::render([
        TextEntry::make('name')->state(static function () use (&$calls): string {
            $calls++;

            return 'Ada';
        })->columnSpan(static fn (string $state): int => strlen($state))
            ->gridContainer(static fn (string $state): bool => $state === 'Ada'),
        RepeatableEntry::make('people')->state([['name' => 'Ada'], ['name' => 'Grace']])
            ->columnOrder(static fn (array $state): int => count($state))
            ->columns(static fn (Context $context, array $state): int => count($state) + $context->getItemIndex())
            ->schema([TextEntry::make('name')]),
    ], new Context(Request::create('/')));

    expect($calls)->toBe(1)
        ->and($entry['columnSpan'])->toBe(['default' => 1, 'lg' => 3])
        ->and($entry['gridContainer'])->toBeTrue()
        ->and($list['columnOrder'])->toBe(['lg' => 2])
        ->and($list['schema'][1]['schemaLayout']['columns'])->toBe(['lg' => 3]);
});

it('keeps ordered grid expressions scoped to each row and never templates layout callbacks', function (): void {
    $wide = Expression::state('mode')->is('wide');
    $form = Form::make('edit')->schema([
        Repeater::make('fixed')->defaultItems(0)->schema([Group::make([
            Grid::make()->schema([TextInput::make('mode')])
                ->columnOrder(Expression::when($wide, then: -1, otherwise: 0))->columnOrder(['md' => 2])
                ->columnStart(Expression::switch(Expression::state('mode'), otherwise: 1, cases: [['wide', ['@sm' => 2]]])),
        ])]),
        Repeater::make('dynamic')->dense(static fn (Repeater $component, array $state): bool => $component->getName() === 'dynamic' && count($state) === 1)
            ->schema(Schema::make()->columns(static fn (Get $get): int => $get('mode') === 'wide' ? 2 : 1)->components([
                TextInput::make('mode')->default('wide'),
            ])),
        Repeater::make('placement')->defaultItems(0)->schema([
            TextInput::make('city')->columnOrder(['md' => static fn (): never => throw new LogicException('Rendered a template.')]),
        ]),
    ]);
    $node = $form->render(new Context(Request::create('/')), 'edit');
    $local = $node['props']['localItems'];
    $grid = $local['schema'][0]['schema'][0]['schema'][0]['schema'][0];

    expect($local['fields']->fixed['mode'])->toBe('create')
        ->and($local['fields']->dynamic['mode'])->toBe('server')
        ->and($local['fields']->placement['mode'])->toBe('server')
        ->and($node['schema'][1]['schema'][0]['schemaLayout'])->toBe(['columns' => ['lg' => 2], 'gap' => 'compact'])
        ->and($grid['columnOrder'][0]['if'][0])->toBe($wide->toArray('fixed.__fi__'))
        ->and($grid['columnOrder'][0]['if'][1]['value']->lg)->toBe(-1)
        ->and($grid['columnOrder'][1])->toBe(['md' => 2])
        ->and($grid['columnStart'][0]['switch'])->toBe(['state' => 'fixed.__fi__.mode'])
        ->and($grid['columnStart'][0]['cases'][0][1]['value']->{'@sm'})->toBe(2)
        ->and($grid['columnStart'][0]['otherwise']['value']->lg)->toBe(1);
});

it('validates every grid expression result at configuration and server values when rendered', function (): void {
    $condition = Expression::state('mode')->is('wide');
    $context = new Context(Request::create('/'));
    $grid = Grid::make()->columnStart(static fn (): int => 0);

    Schema::validate([$grid]);
    expect(static fn (): Grid => Grid::make($condition))->toThrow(LogicException::class)
        ->and(static fn (): Grid => Grid::make(Expression::when($condition, then: ['@md' => 0], otherwise: 2)))->toThrow(LogicException::class)
        ->and(static fn (): Group => Group::make()->columnOrder(['sm' => 'first']))->toThrow(LogicException::class)
        ->and(static fn (): array => Schema::render([$grid], $context))->toThrow(LogicException::class)
        ->and(static fn () => Repeater::make('rows')->grid(['@lg' => null]))->toThrow(LogicException::class);
});

it('omits inherited headings but sends explicit `HeadingLevel::H2` and clamps only the lower bound', function (): void {
    $schema = Schema::make();
    expect($schema->getRootHeadingLevel())->toBe(2)
        ->and($schema->getLayoutProps())->toBe([])
        ->and($schema->rootHeadingLevel(-1)->getLayoutProps())->toBe(['schemaLayout' => ['rootHeadingLevel' => 1]])
        ->and($schema->rootHeadingLevel(7)->getLayoutProps())->toBe(['schemaLayout' => ['rootHeadingLevel' => 7]]);

    foreach ([Section::make('Heading'), EmptyState::make('Heading'), Callout::make('Heading')] as $component) {
        $context = new Context(Request::create('/'));
        expect($component->getProps($context))->not->toHaveKey('headingLevel')
            ->and($component->headingLevel(HeadingLevel::H2)->getProps($context)['headingLevel'])->toBe('h2');
    }
});

it('isolates `grow()` callback writes from other presentation settings', function (): void {
    Panel::make('admin')->pages([Page::make('profile')->content([
        Form::make('edit')->schema([
            Section::make('Details')->statePath('details')->schema([
                TextInput::make('name')->default('Ada'),
                TextInput::make('city')->default('York'),
                TextInput::make('role')->default('member'),
                Text::make(static fn (Get $get): string => $get('name') . ' / ' . $get('city') . ' / ' . $get('role'))
                    ->grow(static function (Context $context, Set $set, FormState $formState): bool {
                        $context->set('name', 'Grace');
                        $set('city', 'London');
                        $formState->set('details.role', 'owner');

                        return true;
                    }),
            ]),
        ]),
    ])])->register();

    $this->get('/admin/profile', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.3.grow', true)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.3.props.content', 'Ada / York / member')
        ->assertJsonPath('props.page.schema.0.props.state', ['details.name' => 'Ada', 'details.city' => 'York', 'details.role' => 'member']);
});

it('accepts breakpoint enums and strings in `Flex::from()` and its callbacks', function (Breakpoint $breakpoint, string $expected): void {
    $nodes = Schema::render([
        Flex::make()->from($breakpoint),
        Flex::make()->from($expected),
        Flex::make()->from(static fn (): Breakpoint => $breakpoint),
        Flex::make()->from(static fn (): string => $expected),
    ], new Context(Request::create('/')));

    foreach ($nodes as $node) {
        expect(((array) $node['props'])['from'])->toBe($expected);
    }
})->with([
    [Breakpoint::Default, 'default'],
    [Breakpoint::Sm, 'sm'],
    [Breakpoint::Md, 'md'],
    [Breakpoint::Lg, 'lg'],
    [Breakpoint::Xl, 'xl'],
    [Breakpoint::TwoXl, '2xl'],
]);

it('replaces dynamic `Flex` settings and restores their defaults with `null`', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Replaced callback ran');
    $node = Schema::render([
        Flex::make(static fn (): array => [Text::make('Profile')->grow($unused)->grow(null)])
            ->from(Breakpoint::Xl)->from($unused)->from(null)
            ->alignment($unused)->alignEnd(false)
            ->verticalAlignment($unused)->verticallyAlignCenter(false),
    ], new Context(Request::create('/')))[0];

    expect((array) $node['props'])->toBe(['from' => 'default', 'alignment' => 'start', 'verticalAlignment' => 'start'])
        ->and($node['schema'][0])->not->toHaveKey('grow');
});

it('rejects unsupported `Flex` expression results even in dormant branches', function (string $method, string $invalid, string $valid): void {
    $component = Flex::make()->{$method}(Expression::when(Expression::state('mode')->is('never'), then: $invalid, otherwise: $valid));

    expect(fn (): array => Schema::render([$component], new Context(Request::create('/'))))
        ->toThrow(LogicException::class, 'Unsupported flex');
})->with([
    ['from', 'xs', 'md'],
    ['alignment', 'middle', 'start'],
    ['verticalAlignment', 'between', 'end'],
]);

it('checks fixed slot keys without evaluating callbacks and injects the owning component', function (): void {
    $section = Section::make('Billing')->key('billing')
        ->afterHeader(static fn (): never => throw new RuntimeException('Replaced slot evaluated'))
        ->afterHeader([Text::make('Summary')->key('summary')])
        ->footer(static fn (Section $component): array => [Text::make($component->getKey())]);
    Schema::validate([$section]);
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        $section,
        (clone $section)->key('shipping'),
    ])])->register();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.*.schema.1.schema.0.props.content', ['billing', 'shipping']);

    expect(fn () => Schema::validate([
        Section::make('Billing')->key('billing')->afterHeader([
            Text::make('First')->key('same'), Text::make('Second')->key('same'),
        ]),
    ]))->toThrow(LogicException::class, '[billing.afterHeader.same]');
});

it('removes section content with `null` without evaluating its callback', function (string $position): void {
    $section = Section::make('Billing')->key('billing')
        ->{$position}(static fn (): never => throw new RuntimeException('Removed slot evaluated'))
        ->{$position}(null);

    expect($section->getSlots())->toBe([]);
})->with(['afterHeader', 'footer', 'beforeLabel', 'afterLabel', 'aboveContent', 'belowContent']);

it('rejects invalid slot names', function (string $name): void {
    expect(fn (): Section => Section::make('Billing')->slot($name, []))->toThrow(LogicException::class);
})->with(['', '1header', 'header.note', '../header', 'héader']);

it('keeps form root schemas fixed', function (): void {
    expect(fn (): Form => Form::make('settings')->schema(static fn (): Schema => Schema::make()))->toThrow(LogicException::class);
});

it('rejects children and schema callbacks on text without evaluating them', function (): void {
    foreach ([[], Schema::make()] as $schema) {
        $text = Text::make('Content');
        expect($text->schema($schema))->toBe($text);
        expect($text->getSchema()->getComponents())->toBe([]);
    }

    foreach ([[Text::make('Child')], Schema::make()->components([Text::make('Child')]), static fn (): never => throw new RuntimeException('Leaf schema evaluated')] as $schema) {
        expect(fn (): Text => Text::make('Content')->schema($schema))->toThrow(LogicException::class);
    }
});

it('only accepts components in the slots of an empty state or a callout', function (Component $component, array $slots): void {
    $fields = [TextInput::make('note')->required()];

    expect(fn (): Component => $component->schema($fields))->toThrow(LogicException::class)
        ->and(fn (): Component => $component->schema(static fn (): never => throw new RuntimeException('Leaf schema evaluated')))->toThrow(LogicException::class)
        ->and(fn (): Component => $component->slot('header', $fields))->toThrow(LogicException::class);

    foreach ($slots as $slot) {
        expect((clone $component)->slot($slot, $fields)->getSlots()[0]->getSchema()->getComponents())->toBe($fields);
    }
})->with([
    'empty state' => [fn (): EmptyState => EmptyState::make('No results'), ['footer']],
    'callout' => [fn (): Callout => Callout::make('Note'), ['footer', 'controls']],
]);

it('isolates `Callout` footer alignment and action configuration callbacks from each other', function (): void {
    $context = new Context(Request::create('/'), new FormState(['name' => 'Ada']));
    $edit = static function (Get $get, Set $set): Action {
        $name = $get('name');
        $set('name', 'Grace');

        return Action::make('edit')->label("Edit {$name}")->url('/edit');
    };
    $view = static fn (Get $get): Action => Action::make('view')->label("View {$get('name')}")->url('/view');

    $nodes = Schema::render([
        Callout::make('Profile')
            ->footerActionsAlignment(static function (Set $set): Alignment {
                $set('name', 'Ben');

                return Alignment::End;
            })
            ->actions([$edit])
            ->footerActions([$view])
            ->controlActions([$edit, $view]),
    ], $context);

    expect(data_get($nodes, '0.schema.0.schemaLayout.alignment'))->toBe('end')
        ->and(data_get($nodes, '0.schema.*.schema.*.props.label'))->toBe(['Edit Ada', 'View Ada', 'Edit Ada', 'View Ada'])
        ->and($context->get('name'))->toBe('Ada');
});

it('renders action triggers and executes their own actions without a form', function (): void {
    $calls = 0;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('refresh')->iconButton()->link()->button()->key('refresh')->modal(Modal::make()->slideOver(static fn (): never => throw new RuntimeException('Replaced callback ran'))->slideOver()->slideOver(false)->heading('Refresh data?'))
            ->url('/unused')->action(function () use (&$calls): string {
                $calls++;

                return 'Refreshed';
            }),
        Action::make('documentation')->button()->iconButton()->link()->action(static fn (): never => throw new RuntimeException('Replaced action ran'))->url('/docs'),
        Action::make('open-documentation')->link()->button()->iconButton()->icon('heroicon-arrow-top-right-on-square')->url('/docs'),
        Action::make('disabled')->disabled()->action(static fn (): never => throw new RuntimeException('Disabled action ran')),
        Action::make('hidden')->hidden()->action(static fn (): never => throw new RuntimeException('Hidden action ran')),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.trigger', 'button')
        ->assertJsonPath('props.page.schema.0.props.url', null)
        ->assertJsonPath('props.page.schema.0.props.surface', 'modal')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.props.heading', 'Refresh data?')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.props.slideOver', false)
        ->assertJsonPath('props.page.schema.1.props.trigger', 'link')
        ->assertJsonPath('props.page.schema.1.props.action', null)
        ->assertJsonPath('props.page.schema.2.props.trigger', 'iconButton')
        ->assertJsonPath('props.page.schema.2.props.icon', 'heroicon-arrow-top-right-on-square');
    expect($calls)->toBe(0);
    $this->postJson('/admin/dashboard', ['component' => 'refresh', 'method' => 'action', 'state' => (object) []])
        ->assertOk()->assertJsonPath('result', 'Refreshed');
    expect($calls)->toBe(1);

    foreach (['disabled' => 403, 'hidden' => 404] as $key => $status) {
        $this->postJson('/admin/dashboard', ['component' => $key, 'method' => 'action', 'state' => (object) []])->assertStatus($status);
    }
});

it('resolves colors on the opening action and clears them with `color(null)`', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('rename')->color(Color::Indigo)->schema([TextInput::make('title')])->action(static fn (): null => null),
        Action::make('view')->link()->color(static fn (): string => 'navy'),
        Action::make('publish')->color(Expression::when(Expression::state('status')->is('draft'), then: Color::Success, otherwise: null)),
        Action::make('cancel')->color(static fn (): never => throw new RuntimeException('Replaced color ran'))->color(null)->close(),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.color', 'indigo')
        ->assertJsonPath('props.page.schema.1.props.color', 'navy')
        ->assertJsonPath('props.page.schema.2.props.color', null)
        ->assertJsonPath('props.page.schema.2.expressions.color.if.1.value', 'success')
        ->assertJsonMissingPath('props.page.schema.3.props.color');
});

it('rejects invalid action color names', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('view')->color('bad name'),
    ])])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, "Unsupported action color ['bad name'].");
});

it('renders an action schema without an operation as modal content rather than inline children', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Unused confirmation ran');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('details')->columnSpanFull()->requiresConfirmation($unused)->modal(Modal::make()->lazy(false))
            ->schema(Schema::make()->columns(['md' => 2])->dense()->components([Text::make('Details')])),
        Action::make('help')->requiresConfirmation($unused)->modal(Modal::make()->heading('Help')),
        Action::make('go')->url('/')->modal(Modal::make()->schema(static fn (): array => []))->requiresConfirmation($unused),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.schema')
        ->assertJsonMissingPath('props.page.schema.0.schemaLayout')
        ->assertJsonPath('props.page.schema.0.columnSpan', ['default' => 'full'])
        ->assertJsonMissingPath('props.page.schema.0.props.requiresConfirmation')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.applyForm', null)
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schemaLayout', ['columns' => ['md' => 2], 'gap' => 'compact'])
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.props.content', 'Details')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.1.schema.0.props.label', 'Close')
        ->assertJsonMissingPath('props.page.schema.1.props.requiresConfirmation')
        ->assertJsonMissingPath('props.page.schema.2.props.requiresConfirmation');
    expect(fn (): Action => Action::make('continue')->slot('footer', []))->toThrow(LogicException::class)
        ->and(fn (): Action => Action::make('continue')->columns(2))->toThrow(LogicException::class)
        ->and(fn (): Action => Action::make('continue')->dense())->toThrow(LogicException::class);
});

it('replaces confirmation and parent cancellation settings independently', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('archive')->modal(Modal::make()->heading('Archive?'))->requiresConfirmation()->action(static fn (): bool => true)
            ->cancelParentActions('edit')->cancelParentActions()->cancelParentActionsOnClose('edit'),
        Action::make('save')->requiresConfirmation()->requiresConfirmation(false)->submit()
            ->cancelParentActions()->cancelParentActions(false)->cancelParentActionsOnClose()->cancelParentActionsOnClose(false),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.surfaces.modal.props.heading', 'Archive?')
        ->assertJsonPath('props.page.schema.0.props.requiresConfirmation', true)
        ->assertJsonPath('props.page.schema.0.props.cancelParentActions', true)
        ->assertJsonPath('props.page.schema.0.props.cancelParentActionsOnClose', 'edit')
        ->assertJsonMissingPath('props.page.schema.1.props.cancelParentActions')
        ->assertJsonMissingPath('props.page.schema.1.props.cancelParentActionsOnClose')
        ->assertJsonMissingPath('props.page.schema.1.props.actionName')
        ->assertJsonMissingPath('props.page.schema.1.props.surface')
        ->assertJsonPath('props.page.schema.1.props.submit', true);

    expect(fn () => Schema::validate([Action::make('save')->requiresConfirmation()->submit('editor')->cancelParentActions()]))
        ->toThrow(LogicException::class, 'Only an independent action can cancel parent actions on success.');

    foreach (['cancelParentActions', 'cancelParentActionsOnClose'] as $method) {
        expect(fn () => Schema::validate([Action::make('delete')->{$method}('')]))->toThrow(LogicException::class, 'A parent action key cannot be empty.');
    }
});

it('keeps confirmation conditions independent when replacing or sharing a modal', function (): void {
    $modal = Modal::make()->heading('Continue?');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('status')->default('Draft'),
            Action::make('save')->submit()->modal($modal)
                ->modal(static function (Modal $modal): void {
                    $modal->heading('Save?')->slideOver();
                })
                ->modal(static fn (Modal $modal): Modal => $modal
                    ->description('Save changes')->submitActionLabel('Save')->cancelActionLabel('Back')
                    ->submitAction(static fn (Action $action): Action => $action->link())
                    ->extraFooterActions([Action::make('help')->url('/help')])
                    ->cancelAction(false))
                ->requiresConfirmation(Expression::state('status')->is('Published')),
            Action::make('leave')->url('/')->requiresConfirmation(static fn (Get $get): bool => $get('status') === 'Draft')
                ->modal(Modal::make()->heading('Replaced')->slideOver())->modal($modal),
            Action::make('remove')->requiresConfirmation(false)->modal($modal)->close(),
        ]),
    ])])->register();

    $response = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk();
    $save = $response->json('props.page.schema.0.schema.1');
    expect($save['props']['requiresConfirmation'])->toBeFalse()
        ->and($save['expressions']['requiresConfirmation'])->toBe(['eq' => [['state' => 'status'], ['value' => 'Published']]])
        ->and($save['surfaces']['modal']['props'])->toMatchArray(['heading' => 'Save?', 'description' => 'Save changes', 'slideOver' => true, 'submitActionLabel' => 'Save', 'cancelActionLabel' => 'Back'])
        ->and($save['surfaces']['modal']['content']['schema'][0]['schema'][0]['props']['trigger'])->toBe('link')
        ->and($save['surfaces']['modal']['content']['schema'][0]['schema'][1]['key'])->toBe('footer.help');
    $response->assertJsonPath('props.page.schema.0.schema.2.props.requiresConfirmation', true)
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.props.heading', 'Continue?')
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.props.slideOver', false)
        ->assertJsonPath('props.page.schema.0.schema.3.props.requiresConfirmation', false)
        ->assertJsonPath('props.page.schema.0.schema.3.surfaces.modal.props.heading', 'Continue?');
});

it('customizes the default confirmation and accepts a replacement from `modal()`', function (): void {
    $confirm = Action::make('save')->requiresConfirmation()->action(static fn (): bool => true)
        ->modal(static fn (Modal $modal): Modal => $modal->heading('Save?')->width('lg'));

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        $confirm,
        (clone $confirm)->key('replace')
            ->modal(static fn (Modal $modal): Modal => Modal::make()->heading('Replace?'))
            ->modal(static fn (Modal $modal): Modal => $modal->submitActionLabel('Replace')),
        (clone $confirm)->key('clear')->modal(null),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.surfaces.modal.props.heading', 'Save?')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.props.width', 'lg')
        ->assertJsonPath('props.page.schema.1.surfaces.modal.props.heading', 'Replace?')
        ->assertJsonPath('props.page.schema.1.surfaces.modal.props.submitActionLabel', 'Replace')
        ->assertJsonMissingPath('props.page.schema.1.surfaces.modal.props.width')
        ->assertJsonPath('props.page.schema.2.props.requiresConfirmation', true)
        ->assertJsonPath('props.page.schema.2.surfaces.modal.props.heading', 'Save')
        ->assertJsonPath('props.page.schema.2.surfaces.modal.props.description', 'Are you sure you would like to do this?')
        ->assertJsonMissingPath('props.page.schema.2.surfaces.modal.props.width');

    expect(fn (): Action => $confirm->modal(static fn (): bool => false))
        ->toThrow(LogicException::class, 'A modal callback must return a modal or nothing.');
});

it('customizes default modal actions without changing their addresses', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Unused customization ran');
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('archive')->submit()->modal(Modal::make()
            ->cancelAction(static function (Action $action): void {
                $action->key('changed')->label('Keep');
            })
            ->extraFooterActions([Action::make('help')->url('/help')])
            ->submitAction($unused)->submitAction(null)),
        Action::make('help')->modal(Modal::make()->submitAction($unused)->cancelAction($unused)->cancelAction(null)),
        Action::make('publish')->submit()->modal(Modal::make()
            ->cancelAction(false)
            ->submitAction(static fn (): Action => Action::make('publish-now')->submit())),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.0.props.modalLabel', 'submit')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.0.props.label', 'Confirm')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.1.key', 'footer.help')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.2.key', 'footer.cancel')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.2.props.close', true)
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.2.props.label', 'Keep')
        ->assertJsonMissingPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.2.props.modalLabel')
        ->assertJsonCount(1, 'props.page.schema.1.surfaces.modal.content.schema.0.schema')
        ->assertJsonPath('props.page.schema.1.surfaces.modal.content.schema.0.schema.0.props.label', 'Close')
        ->assertJsonCount(1, 'props.page.schema.2.surfaces.modal.content.schema.0.schema')
        ->assertJsonPath('props.page.schema.2.surfaces.modal.content.schema.0.schema.0.key', 'footer.submit')
        ->assertJsonPath('props.page.schema.2.surfaces.modal.content.schema.0.schema.0.props.label', 'Publish now');
});

it('uses confirmation content and custom footers in either call order', function (bool $modalFirst): void {
    $action = Action::make('archive');
    $modal = Modal::make()->lazy(false)->heading('Archive this project?')->schema([Text::make('Existing files remain available.')])
        ->submitAction(static fn (): never => throw new RuntimeException('Unused customization ran'))
        ->extraFooterActions([Action::make('keep-project')])
        ->footerActions([Action::make('keep-project')->close(), Action::make('archive-project')->submit()]);

    if ($modalFirst) {
        $action->modal($modal)->action(static fn (): string => 'Archived');
    } else {
        $action->action(static fn (): string => 'Archived')->modal($modal);
    }
    Panel::make('admin')->pages([Page::make('dashboard')->content([$action])])->register();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.surface', 'modal')
        ->assertJsonPath('props.page.schema.0.props.action.method', 'action')
        ->assertJsonMissingPath('props.page.schema.0.props.confirmation')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.action', true)
        ->assertJsonPath('props.page.schema.0.surfaces.modal.defaultFooter', false)
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.props.content', 'Existing files remain available.')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.1.schema.1.props.submit', true);
    $this->postJson('/admin/dashboard', ['component' => 'archive', 'method' => 'action'])->assertOk()->assertJsonPath('result', 'Archived');
})->with([false, true]);

it('runs a named action only through its validated form in either call order', function (bool $formFirst): void {
    $calls = [];
    $handler = static function (array $data, Set $set, Get $get, Action $component, array $arguments) use (&$calls): void {
        $calls[] = [$data, $get('title'), $component->getKey(), $arguments];
        $set('title', $data['title']);
    };
    $modal = Modal::make()->lazy(false);
    $action = Action::make('editTitle')->requiresConfirmation()->modal($modal);

    if (! $formFirst) {
        $action->action($handler);
    }
    $action->schema([TextInput::make('obsolete')->required()])->fillForm(['obsolete' => 'old'])
        ->fillForm(['title' => Expression::state('title')])
        ->schema([TextInput::make('title')->required()->submitUsing(static fn (string $state): string => strtoupper($state))]);

    if ($formFirst) {
        $action->action(static fn (): never => throw new RuntimeException('Replaced'))->action($handler);
    }
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([TextInput::make('title'), TextInput::make('other')->required(), $action]),
        Action::make('help')->modal($modal),
    ])])->register();

    $request = ['component' => 'settings.editTitle', 'method' => 'applySurface', 'state' => ['title' => 'Draft'],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['data' => 'forged'], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['title' => '', 'extra' => 'forged'], 'arguments' => (object) [],
        ]],
    ];

    foreach (['action' => 404, 'surface' => 403, 'readSurface' => 403] as $method => $status) {
        $this->postJson('/admin/dashboard', [...$request, 'method' => $method])->assertStatus($status);
    }
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonStructure(['result' => ['errors' => ['title']]]);
    expect($calls)->toBe([]);
    $request['arguments']['request']['state']['title'] = 'revised';
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('state.title', 'REVISED');
    expect($calls)->toBe([[['title' => 'REVISED'], 'Draft', 'editTitle', ['data' => 'forged']]]);

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.2.props.label', 'Edit title')
        ->assertJsonPath('props.page.schema.0.schema.2.props.action', null)
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.applyForm', 'form')
        ->assertJsonPath('props.page.schema.0.schema.2.props.actionName', 'editTitle')
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.content.fill.form', ['title' => ['state' => 'title']])
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.content.schema.0.props.submitActionLabel', null)
        ->assertJsonPath('props.page.schema.1.surfaces.modal.applyForm', null);
    $action->modal(null);
    $this->postJson('/admin/dashboard', [...$request, 'method' => 'action'])->assertNotFound();
})->with([false, true]);

it('prepares a dynamic action schema and normal form fill in the opening owner context', function (): void {
    $subject = (object) ['prefix' => 'Project'];
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->subject($subject)->schema([
            TextInput::make('title'),
            Action::make('edit')->requiresConfirmation(static fn (): never => throw new RuntimeException('Unused confirmation ran'))
                ->fillForm(static fn (Get $get, object $subject, array $arguments): array => ['title' => $subject->prefix . ' ' . $get('title') . $arguments['suffix']])
                ->schema(static fn (Get $get, array $arguments): Schema => Schema::make()->columns(2)->components([
                    TextInput::make('title')->label($get('title') . $arguments['suffix'])->fillUsing(static fn (string $state): string => strtoupper($state)),
                ]))
                ->action(static fn (array $data): array => $data),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.schema.1.surfaces.modal.content')
        ->assertJsonMissingPath('props.page.schema.0.schema.1.props.requiresConfirmation');
    $this->postJson('/admin/dashboard', [
        'component' => 'settings.edit', 'method' => 'prepareSurface', 'state' => ['title' => 'Draft'],
        'arguments' => ['surface' => 'modal', 'mount' => ['suffix' => '!']],
    ])->assertOk()->assertJsonPath('result.schema.0.props.state.title', 'PROJECT DRAFT!')
        ->assertJsonPath('result.schema.0.schemaLayout', ['columns' => ['lg' => 2]])
        ->assertJsonMissingPath('result.schemaLayout')
        ->assertJsonPath('result.schema.0.schema.0.props.label', 'Draft!')
        ->assertJsonMissingPath('result.fill');
});

it('rejects competing action handlers or form definitions before rendering', function (): void {
    $action = Action::make('archive')->action(static fn (): null => null);
    expect(fn () => Schema::validate([(clone $action)->modal(Modal::make()->applyUsing('editor', static fn (): null => null))]))
        ->toThrow(LogicException::class, 'Configure the operation on the action or the modal form, not both.');
    $action->schema([TextInput::make('title')]);

    foreach ([(clone $action)->action(null), (clone $action)->schema(null)] as $invalid) {
        expect(fn () => Schema::validate([$invalid->fillForm([])]))->toThrow(LogicException::class, 'fillForm() requires');
        Schema::validate([$invalid->fillForm(null)]);
    }

    foreach ([Modal::make()->schema([Text::make('Details')]), Modal::make()->fill(['form' => ['title' => 'Draft']]), Modal::make()->applyUsing('editor', static fn (): null => null)] as $modal) {
        expect(fn () => Schema::validate([(clone $action)->modal($modal)]))->toThrow(LogicException::class, 'Configure the form');
    }

    foreach ([(clone $action)->url('/'), (clone $action)->close(), (clone $action)->submit(), (clone $action)->action(Method::make(static fn (): null => null))] as $invalid) {
        expect(fn () => Schema::validate([$invalid]))->toThrow(LogicException::class, 'requires a writing action');
    }
});

it('reserves native form, action and surface methods before dispatch', function (): void {
    $method = Method::write(static fn (): never => throw new RuntimeException('Ran before validation'));

    foreach (['submit', 'afterStateUpdated'] as $name) {
        expect(fn () => Schema::validate([Form::make('editor')->methods([$name => $method])]))->toThrow(LogicException::class, 'cannot override');
    }
    $action = Action::make('edit')->schema([TextInput::make('title')])->action($method);

    foreach (['prepareSurface', 'surface', 'readSurface', 'applySurface', 'action'] as $name) {
        expect(fn () => Schema::validate([(clone $action)->methods([$name => $method])]))->toThrow(LogicException::class);
    }
});

it('bubbles a disappearing action to the same instance in its own state container', function (): void {
    $draft = Section::make('Draft')
        ->schema(static fn (Get $get): array => $get('status') === 'open' ? [
            Action::make('finish')->action(static fn (Set $set) => $set('status', 'closed')),
        ] : [])
        ->afterStateUpdated(static fn (Set $set) => $set('note', 'Finished'));

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('billing.status'), TextInput::make('billing.note'),
            TextInput::make('shipping.status'), TextInput::make('shipping.note'),
            Section::make('Billing')->statePath('billing')->schema([$draft]),
            Section::make('Shipping')->statePath('shipping')->schema([$draft]),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.finish', 'method' => 'action',
        'state' => ['billing.status' => 'closed', 'billing.note' => '', 'shipping.status' => 'open', 'shipping.note' => ''],
    ])->assertOk()->assertJsonPath('state', ['shipping.status' => 'closed', 'shipping.note' => 'Finished']);
});

it('rejects an action submission when the owner rolls back a change beyond its item limit', function (bool $shared): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->maxItemsForProcessing($shared ? 2 : 1)->schema([
            Repeater::make('members')->schema([TextInput::make('name')]),
            ...($shared ? [Repeater::make('members')->key('roles')->maxItemsForProcessing(1)->schema([TextInput::make('role')])] : []),
            Action::make('invite')->schema([
                TextInput::make('name')->required()->afterStateUpdated(static fn (Set $set) => $set('slug', 'grace')),
                TextInput::make('slug'),
                TextInput::make('guest'),
            ])
                ->action(static function (Action $action, array $data, Set $set): void {
                    $members = ['first' => ['name' => $data['slug']]];

                    if (filled($data['guest'])) {
                        $members['second'] = ['name' => $data['guest']];
                    }

                    $set('members', $members);
                    $action->replace('review', ['name' => $data['name']]);
                }),
        ]),
    ])])->register();
    $request = [
        'component' => 'settings.invite', 'method' => 'applySurface', 'state' => ['members' => []],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Grace', 'slug' => '', 'guest' => 'Ada'], 'arguments' => (object) [], 'updated' => ['name'],
        ]],
    ];
    $response = $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonMissingPath('state.members')->assertJsonMissingPath('result.submitted')
        ->assertJsonMissingPath('result.completion')->assertJsonStructure(['result' => ['formErrors', 'schema']])
        ->assertJsonMissingPath('result.replacement')->assertJsonMissingPath('replacement')
        ->assertJsonPath('result.state.slug', 'grace');

    $request['arguments']['request']['state'] = ['name' => 'Grace', 'guest' => '', ...$response->json('result.state')];
    $request['arguments']['request']['updated'] = ['guest'];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonStructure(['result' => ['submitted']])
        ->assertJsonPath('result.replacement', ['action' => 'review', 'arguments' => ['name' => 'Grace']])
        ->assertJsonPath('result.completion.close', true)->assertJsonMissingPath('replacement')
        ->assertJsonFragment(['members.first.name' => 'grace']);
})->with(['form limit' => false, 'shared repeater limit' => true]);

it('rejects internal isolated methods as action handlers', function (): void {
    expect(fn (): Action => Action::make('run')->action(Method::isolated(static fn (): null => null)))
        ->toThrow(LogicException::class, 'Action handlers must be reading or writing methods.');
});

it('allows content-only surface writing actions to replace their own subject', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('open')->modal(Modal::make()->schema([
            Action::make('replace')->subject((object) ['title' => 'Initial'])
                ->action(static function (Context $context): string {
                    $context->replaceSubject((object) ['title' => 'Replacement']);

                    return $context->getSubject()->title;
                }),
        ])),
    ])])->register();
    $request = [
        'component' => 'open', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'replace', 'method' => 'action', 'state' => (object) [], 'arguments' => (object) [],
        ]],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.result', 'Replacement');
    $request['method'] = 'readSurface';
    $this->postJson('/admin/dashboard', $request)->assertForbidden();
});

it('validates an isolated surface draft before applying it to the parent draft', function (): void {
    $submitted = 0;
    $applied = [];
    $events = [];
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->fillUsing(static fn (): array => ['title' => 'Original', 'unrelated' => 'Valid'])
            ->submitUsing(function () use (&$submitted): void {
                $submitted++;
            })
            ->schema([
                TextInput::make('title'),
                TextInput::make('unrelated')->required(),
                Action::make('edit')->label('Edit title')
                    ->modal(Modal::make()->slideOver(static fn (): bool => true)->heading('Edit title')
                        ->schema(static function (Get $get) use (&$events): array {
                            $title = $get('title');

                            return [Form::make('editor')->submitActionLabel(null)
                                ->fillUsing(static fn (): array => ['title' => $title])
                                ->schema([TextInput::make('title')->required()->maxLength(20)])
                                ->submitUsing(static function (array $data, Get $get) use (&$events): string {
                                    $events[] = ['submit', $get('title'), $get('unrelated')];

                                    return 'Saved ' . $data['title'];
                                })];
                        })
                        ->applyUsing(form: 'editor', callback: static function (array $data, mixed $result, Get $get, Set $set) use (&$applied, &$events): string {
                            $events[] = ['apply', $get('title'), $get('unrelated')];
                            $applied[] = $data;
                            $set('title', $data['title']);

                            return $result;
                        })),
            ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.2.props.surface', 'modal')
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.props.slideOver', true)
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.applyForm', 'editor')
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.modal.defaultFooter', true)
        ->assertJsonMissingPath('props.page.schema.0.schema.2.surfaces.modal.content');
    $preparation = $this->postJson('/admin/dashboard', [
        'component' => 'settings.edit', 'method' => 'prepareSurface',
        'state' => ['title' => 'Unsaved', 'unrelated' => ''],
        'arguments' => ['surface' => 'modal', 'mount' => (object) []],
    ])->assertOk();

    $request = ['component' => 'settings.edit', 'method' => 'applySurface',
        'state' => ['title' => 'Unsaved', 'unrelated' => ''],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => ['title' => ''],
            'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
        ]],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonStructure(['result' => ['errors' => ['title']]])->assertJsonMissingPath('state');
    expect($applied)->toBe([])->and($submitted)->toBe(0)->and($events)->toBe([]);

    $request['arguments']['request']['state'] = ['title' => 'Changed', 'unrelated' => 'Forged'];
    $this->postJson('/admin/dashboard', $request)->assertOk()
        ->assertJsonMissingPath('result.errors')->assertJsonMissingPath('result.applied')
        ->assertJsonPath('result.result', 'Saved Changed')->assertJsonPath('result.completion.close', true)
        ->assertJsonPath('result.submitted.state.title', 'Changed')->assertJsonPath('state.title', 'Changed');
    expect($applied)->toBe([['title' => 'Changed']])->and($submitted)->toBe(0)
        ->and($events)->toBe([['submit', 'Changed', null], ['apply', 'Unsaved', '']]);

    $request['method'] = 'action';
    $this->postJson('/admin/dashboard', $request)->assertNotFound();
    expect($applied)->toHaveCount(1);

    $preparation->assertJsonPath('result.schema.0.props.state.title', 'Unsaved')
        ->assertJsonPath('result.schema.0.key', 'editor')
        ->assertJsonPath('result.schema.0.props.submitActionLabel', null)
        ->assertJsonMissingPath('result.schemaLayout')
        ->assertJsonPath('result.schema.1.type', 'slot')
        ->assertJsonPath('result.schema.1.props.slot', 'footer')
        ->assertJsonPath('result.schema.1.schema.0.props.label', 'Submit')
        ->assertJsonPath('result.schema.1.schema.0.props.submit', true)
        ->assertJsonPath('result.schema.1.schema.1.props.modalLabel', 'cancel');
});

it('initializes explicit surface forms only from chosen owner values and mount arguments', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->fillUsing(static fn (): array => ['mode' => 'basic', 'title' => 'Ada', 'secret' => 'Private'])
            ->schema([
                TextInput::make('mode'),
                TextInput::make('title'),
                TextInput::make('secret'),
                Action::make('edit')->modal(Modal::make()->slideOver(Expression::state('mode')->is('advanced'))
                    ->schema(static function (Get $get, array $arguments): array {
                        $chosen = ['mode' => $get('mode'), 'title' => $get('title')];

                        return [Form::make('editor')->fillUsing(static fn (array $arguments): array => [...$chosen, 'record' => $arguments['record']])
                            ->schema([
                                TextInput::make('mode'),
                                TextInput::make('title')->fillUsing(static fn (string $state): string => strtoupper($state)),
                                TextInput::make('secret')->default('Not inherited'),
                                TextInput::make('record'),
                                Section::make('Details')->key('details')->schema(static fn (Get $get): array => $get('mode') === 'advanced'
                                    ? [TextInput::make('details')->required()]
                                    : []),
                                Text::make($arguments['record'])->key('selection'),
                            ])];
                    })),
            ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.3.surfaces.modal.props.slideOver', false)
        ->assertJsonPath('props.page.schema.0.schema.3.surfaces.modal.expressions.slideOver', ['eq' => [['state' => 'mode'], ['value' => 'advanced']]])
        ->assertJsonMissingPath('props.page.schema.0.schema.3.surfaces.modal.content');

    foreach (['basic', 'advanced'] as $mode) {
        $response = $this->postJson('/admin/dashboard', [
            'component' => 'settings.edit', 'method' => 'prepareSurface',
            'state' => ['mode' => $mode, 'title' => 'Grace', 'secret' => 'Unsaved private'],
            'arguments' => ['surface' => 'modal', 'mount' => ['record' => 'Selected']],
        ])->assertOk();
        $editor = collect($response->json('result.schema'))->firstWhere('key', 'editor');
        expect($editor['props']['state'])->toMatchArray(['title' => 'GRACE', 'mode' => $mode, 'secret' => 'Not inherited', 'record' => 'Selected'])
            ->and($editor['schema'][5]['props']['content'])->toBe('Selected')
            ->and($editor['schema'][4]['schema'] ?? [])->toHaveCount($mode === 'advanced' ? 1 : 0);
    }
});

it('does not dispatch an action against an ancestor item replaced by its pending hooks', function (bool $modal): void {
    $called = 0;
    $action = Action::make('edit')->action(function (Set $set) use (&$called): void {
        $called++;
        $set('name', 'Changed');
    });

    if ($modal) {
        $action->action(null)->modal(Modal::make()->schema([
            Form::make('editor')->submitActionLabel(null)->schema([TextInput::make('name')]),
        ])->applyUsing(form: 'editor', callback: static function (Set $set) use (&$called): void {
            $called++;
            $set('name', 'Changed');
        }));
    }
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('mode')->afterStateUpdated(static fn (Set $set) => $set('members.same._record', 42)),
            Repeater::make('members')->recordIdentity()->schema([
                Repeater::make('children')->recordIdentity()->schema([TextInput::make('name'), $action]),
            ]),
        ]),
    ])])->register();
    $request = [
        'component' => 'settings.members.same.children.child.edit',
        'method' => $modal ? 'applySurface' : 'action',
        'state' => ['mode' => 'replace', 'members' => ['same'], 'members.same._record' => 17,
            'members.same.children' => ['child'], 'members.same.children.child._record' => 9,
            'members.same.children.child.name' => 'Original'],
        'arguments' => $modal ? ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor', 'method' => 'submit',
            'state' => ['name' => 'Draft for original record'], 'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
        ]] : (object) [],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk();
    expect($called)->toBe(1);

    $request['updated'] = ['mode'];
    $request['old'] = ['mode' => 'keep'];
    $this->postJson('/admin/dashboard', $request)->assertUnprocessable()->assertJsonValidationErrors('arguments');
    expect($called)->toBe(1);
})->with(['ordinary action' => false, 'modal Apply' => true]);

it('accepts `false` as a successful surface result and rejects validation errors before the handoff', function (): void {
    $reject = false;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')
            ->modal(Modal::make()->schema([
                Form::make('editor')->submitActionLabel(null)->schema([TextInput::make('title')->required()])
                    ->submitUsing(static function () use (&$reject): bool {
                        if ($reject) {
                            throw ValidationException::withMessages(['title' => 'This draft cannot be applied.']);
                        }

                        return false;
                    }),
            ])->applyUsing(form: 'editor', callback: static fn (bool $result): bool => $result)),
    ])])->register();

    $request = [
        'component' => 'edit', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor', 'method' => 'submit',
            'state' => ['title' => 'Valid draft'], 'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
        ]],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.result', false)
        ->assertJsonPath('result.completion.close', true)->assertJsonPath('result.submitted.state.title', 'Valid draft')
        ->assertJsonMissingPath('result.applied');

    $reject = true;
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.errors.title', 'This draft cannot be applied.')
        ->assertJsonMissingPath('result.completion')->assertJsonMissingPath('result.submitted');
});

it('prepares surface content only on request and rejects malformed or unavailable surface calls', function (): void {
    $prepared = 0;
    $action = Action::make('edit')
        ->modal(Modal::make()->schema([
            Form::make('editor')->schema([TextInput::make('title')->required()])
                ->fillUsing(static function (array $arguments) use (&$prepared): array {
                    $prepared++;

                    return ['title' => $arguments['record'] ?? 'Default'];
                }),
        ]));
    Panel::make('admin')->pages([Page::make('dashboard')->content([$action])])->register();
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.surfaces.modal.content');
    expect($prepared)->toBe(0);
    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal', 'mount' => ['record' => 'Selected']]])
        ->assertOk()->assertJsonFragment(['title' => 'Selected']);
    expect($prepared)->toBe(1);
    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'surface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => ['component' => 'editor', 'method' => 'submit', 'state' => 'invalid']]])
        ->assertUnprocessable();
    $action->disabled();
    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'surface'])->assertForbidden();
    $action->hidden();
    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'prepareSurface'])->assertNotFound();
});

it('checks object shapes and byte limits inside nested surface requests', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('outer')->modal(Modal::make()->schema([
            Action::make('inner')->modal(Modal::make()->schema([Form::make('editor')])),
        ])),
    ])])->register();

    $submit = ['component' => 'editor', 'method' => 'submit', 'arguments' => (object) [], 'state' => (object) []];
    $call = fn (array $request) => $this->postJson('/admin/dashboard', [
        'component' => 'outer', 'method' => 'surface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'inner', 'method' => 'surface', 'state' => (object) [],
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => $request],
        ]],
    ]);
    $call($submit)->assertOk()->assertJsonStructure(['result' => ['result' => ['submitted']]]);

    foreach (['state' => [], 'arguments' => [], 'old' => [], 'updated' => (object) [], 'component' => str_repeat('é', 513), 'method' => str_repeat('é', 513)] as $name => $value) {
        $call([...$submit, $name => $value])->assertUnprocessable();
    }
});

it('applies nested surfaces only to their immediate parent drafts', function (): void {
    $applied = null;
    $parentHooks = 0;
    $inner = Action::make('inner')->label('Edit nickname')
        ->modal(Modal::make()->heading('Nickname')->schema([
            Form::make('nickname')->submitActionLabel(null)->schema([TextInput::make('title')->required()]),
        ])->applyUsing(form: 'nickname', callback: static function (array $data, Get $get, Set $set): string {
            $previous = $get('title');
            $set('title', $data['title']);

            return $previous;
        }));
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('title')->afterStateUpdated(static function () use (&$parentHooks): void {
                $parentHooks++;
            }),
            Action::make('outer')->label('Edit')->modal(Modal::make()->schema([
                Form::make('editor')->submitActionLabel(null)->schema([TextInput::make('title')->required(), $inner]),
            ])->applyUsing(form: 'editor', callback: static function (array $data) use (&$applied): void {
                $applied = $data;
            })),
        ]),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'settings.outer', 'method' => 'surface',
        'state' => ['title' => 'Parent draft'], 'updated' => ['title'], 'old' => ['title' => 'Original'],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor.inner', 'method' => 'applySurface', 'state' => ['title' => 'Outer draft'],
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
                'component' => 'nickname', 'method' => 'submit', 'state' => ['title' => 'Nested draft'],
                'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
            ]], 'updated' => [], 'old' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('result.state.title', 'Nested draft')
        ->assertJsonPath('result.result.result', 'Outer draft')->assertJsonPath('result.result.completion.close', true)
        ->assertJsonMissingPath('state');
    expect($applied)->toBeNull()->and($parentHooks)->toBe(0);
});

it('keeps nested surface reads read-only without running pending parent or surface hooks', function (): void {
    $hooks = 0;
    $actions = 0;
    $hook = static function () use (&$hooks): void {
        $hooks++;
    };
    $nested = Action::make('nested')
        ->modal(Modal::make()->schema([
            Form::make('nested-editor')->fillUsing(static fn (): array => ['title' => 'Prepared'])->schema([TextInput::make('title')]),
        ])->applyUsing(form: 'nested-editor', callback: static function () use (&$actions): void {
            $actions++;
        }));
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('parent')->afterStateUpdated($hook),
            Action::make('edit')->modal(Modal::make()->schema([
                Form::make('editor')->schema([
                    TextInput::make('title')->afterStateUpdated($hook)->methods([
                        'lookup' => Method::make(static fn (): string => 'Found'),
                        'write' => Method::write($hook),
                    ]),
                    $nested,
                ]),
            ])->applyUsing(form: 'editor', callback: $hook)),
        ]),
    ])])->register();

    $request = ['component' => 'settings.edit', 'method' => 'readSurface',
        'state' => ['parent' => 'Unsaved'], 'updated' => ['parent'], 'old' => ['parent' => ''],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor.title', 'method' => 'lookup', 'state' => ['title' => 'Unsaved'],
            'arguments' => (object) [], 'updated' => ['title'], 'old' => ['title' => ''],
        ]],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertExactJson(['result' => ['result' => 'Found']]);
    $request['arguments']['request']['component'] = 'editor.nested';
    $request['arguments']['request']['method'] = 'prepareSurface';
    $request['arguments']['request']['arguments'] = ['surface' => 'modal', 'mount' => (object) []];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonFragment(['title' => 'Prepared']);

    foreach ([['editor.title', 'write'], ['editor', 'submit'], ['editor', 'afterStateUpdated'], ['editor.nested', 'surface'], ['editor.nested', 'applySurface']] as [$component, $method]) {
        $request['arguments']['request']['component'] = $component;
        $request['arguments']['request']['method'] = $method;
        $this->postJson('/admin/dashboard', $request)->assertForbidden();
    }
    expect($hooks)->toBe(0)->and($actions)->toBe(0);
});

it('mounts and applies a named surface on a generic custom component', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('title'),
            app(StatusCard::class)->key('card')->surface('details', Modal::make()->unsavedChangesAlert()
                ->schema(static function (Get $get): array {
                    $title = $get('title');

                    return [Text::make('Review this draft.'), Form::make('editor')->submitActionLabel(null)
                        ->fillUsing(static fn (array $arguments): array => ['title' => $title . ' ' . $arguments['record']])
                        ->schema([TextInput::make('title')->required()->rules(static fn (array $arguments): array => $arguments['record'] === 'Selected' ? ['string'] : ['prohibited'])])
                        ->submitUsing(static fn (array $arguments): array => $arguments)];
                })
                ->applyUsing(form: 'editor', callback: static function (array $data, array $result, Set $set, array $arguments): array {
                    $set('title', $data['title']);

                    return [$result, $arguments];
                })),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.type', 'status-card')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.details.key', 'details')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.details.unsavedChangesAlert', true)
        ->assertJsonMissingPath('props.page.schema.0.schema.1.props.surface');
    $this->postJson('/admin/dashboard', [
        'component' => 'settings.card', 'method' => 'prepareSurface', 'state' => ['title' => 'Unsaved'],
        'arguments' => ['surface' => 'details', 'mount' => ['record' => 'Selected']],
    ])->assertOk()->assertJsonFragment(['title' => 'Unsaved Selected']);
    $this->postJson('/admin/dashboard', [
        'component' => 'settings.card', 'method' => 'applySurface', 'state' => ['title' => 'Unsaved'],
        'arguments' => ['surface' => 'details', 'key' => 'details', 'mount' => ['record' => 'Selected', 'source' => 'Card'], 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => ['title' => 'Changed'],
            'arguments' => ['record' => 'Submitted', 'another' => true], 'updated' => [], 'old' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('state.title', 'Changed')->assertJsonPath('result.result', [
        ['record' => 'Submitted', 'source' => 'Card', 'another' => true],
        ['record' => 'Selected', 'source' => 'Card'],
    ])
        ->assertJsonPath('result.completion.close', true);
});

it('resolves a custom field’s default actions from current state unless explicitly overridden', function (): void {
    $rating = new class('quality') extends TextInput implements HasDefaultActions
    {
        public function getDefaultActions(?Context $context = null): array
        {
            if ($context?->get('scale') !== '5') {
                return [];
            }

            return ['help' => Modal::make()->heading('Rating scale')->schema([Text::make('Out of five')])];
        }
    };

    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('scale')->default('5'),
            $rating,
            $rating::make('price')->surface('help', Modal::make()->heading('Price scale')),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.help.props.heading', 'Rating scale')
        ->assertJsonPath('props.page.schema.0.schema.2.surfaces.help.props.heading', 'Price scale');

    $request = [
        'component' => 'settings.quality', 'method' => 'prepareSurface',
        'state' => ['scale' => '5', 'quality' => null, 'price' => null], 'arguments' => ['surface' => 'help'],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.schema.0.props.content', 'Out of five');
    $request['state']['scale'] = '10';
    $this->postJson('/admin/dashboard', $request)->assertNotFound();
});

it('renders and applies surfaces owned directly by an initialized form', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->fillUsing(static fn (): array => ['title' => 'Initial'])
            ->schema([TextInput::make('title'), TextInput::make('internal')->hidden()->default('Private')])
            ->surface('help', Modal::make()->heading(static fn (Get $get): string => $get('title'))
                ->description(Expression::when(Expression::state('internal')->is('Private'), then: 'Leaked', otherwise: null))
                ->lazy(false)->schema(static fn (Get $get): array => [Text::make($get('title'))]))
            ->surface('details', Modal::make()->schema(static function (Get $get): array {
                $title = $get('title');

                return [Form::make('editor')->fillUsing(static fn (): array => ['title' => $title])
                    ->schema([TextInput::make('title')->required()])];
            })->applyUsing(form: 'editor', callback: static function (array $data, Set $set): void {
                $set('title', $data['title']);
            })),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.surfaces.help.props.heading', 'Initial')
        ->assertJsonPath('props.page.schema.0.surfaces.help.props.description', null)
        ->assertJsonPath('props.page.schema.0.surfaces.help.content.schema.0.props.content', 'Initial');
    $this->postJson('/admin/dashboard', [
        'component' => 'settings', 'method' => 'prepareSurface', 'state' => ['title' => 'Unsaved'],
        'arguments' => ['surface' => 'details', 'mount' => (object) []],
    ])->assertOk()->assertJsonPath('result.schema.0.props.state.title', 'Unsaved');
    $this->postJson('/admin/dashboard', [
        'component' => 'settings', 'method' => 'applySurface', 'state' => ['title' => 'Unsaved'],
        'arguments' => ['surface' => 'details', 'key' => 'details', 'mount' => (object) [], 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => ['title' => 'Changed'],
            'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('state.title', 'Changed')
        ->assertJsonPath('surfaces.help.content.schema.0.props.content', 'Changed')
        ->assertJsonPath('surfaces.help.props.description', null)
        ->assertJsonPath('result.completion.close', true);
    $this->postJson('/admin/dashboard', [
        'component' => 'settings', 'method' => 'submit', 'state' => ['title' => 'Submitted'],
        'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
    ])->assertOk()->assertJsonPath('surfaces.help.content.schema.0.props.content', 'Initial');
});

it('isolates child writes and validation failures from pending owner hooks and draft state', function (): void {
    $parentHooks = 0;
    $childHooks = 0;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            TextInput::make('title')->afterStateUpdated(static function (Set $set) use (&$parentHooks): void {
                $parentHooks++;
                $set('title', 'Owner hook ran');
            }),
            Section::make('Owner')->key('owner')->afterStateUpdated(static function () use (&$parentHooks): void {
                $parentHooks++;
            })->schema([
                Action::make('edit')->modal(Modal::make()->schema([
                    Form::make('editor')->schema([
                        TextInput::make('title')->required()->afterStateUpdated(static function () use (&$childHooks): void {
                            $childHooks++;
                        })->methods([
                            'write' => Method::write(static fn (Set $set) => $set('title', 'Child write')),
                            'reject' => Method::write(static fn (): never => throw ValidationException::withMessages(['title' => 'Child rejected.'])),
                        ]),
                    ]),
                    Form::make('scratch')->schema([TextInput::make('title')->required()]),
                ])->applyUsing(form: 'editor', callback: static fn (): never => throw new RuntimeException('Isolated Apply ran'))),
            ]),
        ]),
    ])])->register();

    $request = [
        'component' => 'settings.owner.edit', 'method' => 'surface',
        'state' => ['title' => 'Parent draft'], 'updated' => ['title'], 'old' => ['title' => 'Original'],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor.title', 'method' => 'write', 'state' => ['title' => 'Child draft'],
            'arguments' => (object) [], 'updated' => ['title'], 'old' => ['title' => 'Original child'],
        ]],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.state.title', 'Child write')
        ->assertJsonMissingPath('state')->assertJsonMissingPath('schema');
    expect($parentHooks)->toBe(0)->and($childHooks)->toBe(2);

    $request['arguments']['request']['method'] = 'reject';
    $this->postJson('/admin/dashboard', $request)->assertUnprocessable()->assertJsonValidationErrors('title');
    expect($parentHooks)->toBe(0)->and($childHooks)->toBe(3);

    $request['arguments']['request']['component'] = 'scratch';
    $request['arguments']['request']['method'] = 'submit';
    $request['arguments']['request']['state'] = ['title' => ''];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonStructure(['result' => ['errors' => ['title']]])
        ->assertJsonMissingPath('state')->assertJsonMissingPath('result.completion');
    expect($parentHooks)->toBe(0)->and($childHooks)->toBe(3);

    $request['arguments']['request']['component'] = 'editor';
    $request['arguments']['request']['method'] = 'submit';
    $this->postJson('/admin/dashboard', $request)->assertForbidden();
    expect($parentHooks)->toBe(0)->and($childHooks)->toBe(3);
});

it('retains the normalized browser draft when a surface stays open without refilling', function (): void {
    $fills = 0;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->modal(Modal::make()->closeAfterSubmit(false)
            ->schema([
                Form::make('editor')->submitActionLabel(null)
                    ->dense(static fn (Get $get): bool => $get('title') === 'CHANGED')
                    ->gridContainer(static fn (Get $get): bool => $get('title') === 'CHANGED')
                    ->fillUsing(static function () use (&$fills): array {
                        $fills++;

                        return ['title' => 'Initial'];
                    })
                    ->schema([
                        TextInput::make('title')->required()->afterStateUpdated(static fn (Set $set, mixed $state) => $set('title', strtoupper($state))),
                        Text::make(static fn (Get $get): string => $get('title'))->key('preview'),
                    ]),
            ])
            ->footerActions([Action::make('save')->submit('editor'), Action::make('cancel')->close()])
            ->applyUsing(form: 'editor', callback: static fn (array $data): string => $data['title'])),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'edit', 'method' => 'prepareSurface',
        'arguments' => ['surface' => 'modal', 'mount' => (object) []],
    ])->assertOk()->assertJsonFragment(['title' => 'Initial']);
    expect($fills)->toBe(1);

    $request = [
        'component' => 'edit', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => ['title' => 'changed'],
            'arguments' => (object) [], 'updated' => ['title'], 'old' => ['title' => 'Initial'],
        ]],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.result', 'CHANGED')
        ->assertJsonPath('result.completion.close', false)->assertJsonPath('result.submitted.state.title', 'CHANGED')
        ->assertJsonPath('result.schemaLayout.gap', 'compact')->assertJsonMissingPath('result.submitted.schemaLayout')
        ->assertJsonPath('result.gridPlacement', ['gridContainer' => true])->assertJsonMissingPath('result.submitted.gridPlacement')
        ->assertJsonPath('result.submitted.schema.1.props.content', 'CHANGED')->assertJsonMissingPath('result.applied');
    expect($fills)->toBe(1);

    $request['arguments']['request']['state']['title'] = 'CHANGED';
    $request['arguments']['request']['updated'] = [];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.submitted.state.title', 'CHANGED');
    expect($fills)->toBe(1);
});

it('checks surface keys and fixed footer addresses at registration', function (): void {
    expect(fn () => Schema::validate([Action::make('help')->modal(Modal::make()->extraFooterActions([Action::make('cancel')]))]))
        ->toThrow(LogicException::class, 'More than one component has the key [footer.cancel]');

    expect(fn () => Schema::validate([Action::make('help')->modal(Modal::make()->key(''))]))
        ->toThrow(LogicException::class, 'A surface key cannot be empty.');

    expect(fn () => Schema::validate([Action::make('help')->modal(Modal::make()
        ->schema([Text::make('Help')->key('footer.more')])
        ->footerActions([Action::make('more')->url('/help')]))]))
        ->toThrow(LogicException::class, 'More than one component has the key [footer.more]');
});

it('rejects unknown surfaces stale instance keys and invalid apply targets', function (): void {
    $calls = 0;
    $modal = Modal::make()->schema([
        Form::make('editor')->submitActionLabel(null)->schema([TextInput::make('title')->methods(['lookup' => Method::make(static fn (): string => 'Found')])]),
        Form::make('other')->schema([TextInput::make('title')]),
    ])->applyUsing(form: 'editor', callback: static function () use (&$calls): void {
        $calls++;
    });
    Panel::make('admin')->pages([Page::make('dashboard')->content([Action::make('edit')->modal($modal)])])->register();
    $request = ['component' => 'edit', 'method' => 'applySurface', 'arguments' => [
        'surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => ['title' => 'Draft'],
            'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
        ],
    ]];

    foreach ([['other', 'submit'], ['editor.title', 'lookup'], ['editor', 'afterStateUpdated'], ['missing', 'submit']] as [$component, $method]) {
        $invalid = $request;
        $invalid['arguments']['request']['component'] = $component;
        $invalid['arguments']['request']['method'] = $method;
        $this->postJson('/admin/dashboard', $invalid)->assertForbidden();
    }

    foreach ([null, 'missing'] as $surface) {
        $invalid = $request;
        $invalid['arguments']['surface'] = $surface;
        $this->postJson('/admin/dashboard', $invalid)->assertNotFound();
    }
    $invalid = $request;
    unset($invalid['arguments']['key']);
    $this->postJson('/admin/dashboard', $invalid)->assertUnprocessable()->assertJsonValidationErrors('key');
    $modal->key('replacement');
    $this->postJson('/admin/dashboard', $request)->assertNotFound();
    $request['arguments']['key'] = 'replacement';
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.completion.close', true);
    expect($calls)->toBe(1);
});

it('protects hidden and disabled explicit surface forms from submission', function (bool $hidden): void {
    $calls = 0;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->modal(Modal::make()->schema([
            Form::make('editor')->hidden($hidden)->disabled(! $hidden)->schema([TextInput::make('title')])
                ->submitUsing(static function () use (&$calls): void {
                    $calls++;
                }),
        ])),
    ])])->register();

    $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'surface', 'arguments' => [
        'surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'editor', 'method' => 'submit', 'state' => ['title' => 'Forged'],
            'arguments' => (object) [], 'updated' => [], 'old' => (object) [],
        ],
    ]])->assertStatus($hidden ? 404 : 403);
    expect($calls)->toBe(0);
})->with(['hidden' => true, 'disabled' => false]);

it('serializes read-only surface content without an implicit form', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('help')->modal(Modal::make()->lazy(false)->heading('About drafts')->schema([
            Section::make('Drafts')->schema([Text::make('Apply edits to the draft before saving the page.')]),
        ])),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.surface', 'modal')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.applyForm', null)
        ->assertJsonFragment(['content' => 'Apply edits to the draft before saving the page.']);
});

it('serializes initialized surface forms and compiles scoped opening bindings without refilling', function (): void {
    $fills = 0;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('settings')->schema([
            Section::make('Member')->statePath('member')->schema([
                TextInput::make('name')->default('Owner'),
                Action::make('edit')->modal(Modal::make()->lazy(false)
                    ->fill(['editor' => ['name' => Expression::state('name'), 'note' => null]])
                    ->schema([
                        Form::make('editor')->fillUsing(static function () use (&$fills): array {
                            $fills++;

                            return ['name' => 'baseline', 'note' => 'baseline note', 'other' => 'untouched'];
                        })->schema([
                            TextInput::make('name')->fillUsing(static fn (string $state): string => strtoupper($state)),
                            TextInput::make('note'),
                            TextInput::make('other'),
                        ]),
                    ])),
            ]),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.surfaces.modal.content.fill.editor.name', ['state' => 'member.name'])
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.surfaces.modal.content.fill.editor.note', ['value' => null])
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.surfaces.modal.content.schema.0.props.state', ['name' => 'BASELINE', 'note' => 'baseline note', 'other' => 'untouched']);
    expect($fills)->toBe(1);
});

it('renders only the lazy branches needed by modal opening bindings', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->modal(Modal::make()->lazy(false)
            ->fill(['details.editor' => ['name' => 'Owner']])
            ->schema([
                Section::make('Details')->key('details')->schema(Schema::make()->lazyLoaded()->components([
                    Form::make('editor')->schema([
                        Section::make('Member')->key('member')->schema(Schema::make()->lazyLoaded()->components([TextInput::make('name')])),
                        Section::make('Extra')->key('extra')->schema(Schema::make()->lazyLoaded()->components([TextInput::make('note')])),
                    ]),
                ])),
            ])),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.0.schema.0.schema.0.props.name', 'name')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.content.schema.0.schema.0.schema.1.lazyLoaded.target', 'schema');
});

it('rejects unavailable protected structural and identity opening targets', function (string $form, string $path): void {
    $this->withoutExceptionHandling();
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->modal(Modal::make()->lazy(false)
            ->fill([$form => [$path => 'replacement']])
            ->schema([
                Section::make('Editor')->key('wrapper')->schema([
                    Form::make('editor')->fillUsing(static fn (): array => ['items' => ['first' => ['_record' => 7, 'name' => 'Ada']]])->schema([
                        TextInput::make('hidden')->hidden(),
                        TextInput::make('disabled')->disabled(),
                        Section::make('Protected')->disabled()->schema([TextInput::make('protected')]),
                        Repeater::make('items')->recordIdentity()->schema([TextInput::make('_record'), TextInput::make('name')]),
                    ]),
                ]),
            ])),
    ])])->register();

    expect(fn () => $this->get('/admin/dashboard', ['X-Inertia' => 'true']))->toThrow(LogicException::class, 'Surface fill()');
})->with([
    'suffix form' => ['editor', 'disabled'],
    'missing form' => ['missing', 'disabled'],
    'hidden' => ['wrapper.editor', 'hidden'],
    'disabled' => ['wrapper.editor', 'disabled'],
    'ancestor disabled' => ['wrapper.editor', 'protected'],
    'missing field' => ['wrapper.editor', 'missing'],
    'collection' => ['wrapper.editor', 'items'],
    'identity' => ['wrapper.editor', 'items.first._record'],
]);

it('rejects fields outside explicit surface forms', function (bool $serialized): void {
    $this->withoutExceptionHandling();
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->modal(Modal::make()->lazy(! $serialized)->schema([
            TextInput::make('title'),
        ])),
    ])])->register();

    expect(fn () => $serialized
        ? $this->get('/admin/dashboard', ['X-Inertia' => 'true'])
        : $this->postJson('/admin/dashboard', ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal', 'mount' => (object) []]]))
        ->toThrow(LogicException::class, 'Surface fields must belong to an explicit form');
})->with(['lazy' => false, 'serialized' => true]);

class StatusCard extends Component
{
    public function getType(): string
    {
        return 'status-card';
    }

    public function getProps(Context $context): array
    {
        return ['status' => 'Ready', 'disabled' => true];
    }
}

class DuplicateKeysPage extends Page
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('First')->key('settings.name'),
            Text::make('Second')->key('settings.name'),
        ]);
    }
}
