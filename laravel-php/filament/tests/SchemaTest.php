<?php

use Filament\Laravel\Context;
use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Filament\Laravel\Schema\Component;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;

it('renders nested components through the public extension API with absolute keys', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Section::make('Welcome')->key('welcome')->description('Start here.')
                ->schema(static fn (): never => throw new RuntimeException('The replaced schema callback ran'))
                ->schema([
                    Section::make('Unkeyed')->schema([
                        Text::make('Old')->content('Choose a page.')->key('intro'),
                        app(StatusCard::class)->key('0'),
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
                        ['type' => 'text', 'key' => 'welcome.intro', 'props' => ['content' => 'Choose a page.']],
                        ['type' => 'status-card', 'key' => 'welcome.0', 'props' => ['status' => 'Ready']],
                    ],
                ]],
            ],
            ['type' => 'text', 'props' => ['content' => 'Outside']],
        ]);
});

it('resolves callbacks per request and sends no hidden content or children', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->schema([
            Section::make('Old')->heading(static fn (Context $context): string => $context->request->header('X-Heading', 'Welcome'))
                ->description(static fn (Context $context): ?string => $context->request->header('X-Description'))
                ->schema([Text::make('Unused')->key('duplicate'), Text::make('Unused')->key('duplicate')])
                ->schema(static fn (Context $context): array => [
                    Text::make(static fn (Context $context): string => $context->request->header('X-Content', 'Ready')),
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
    public function getSchema(): array
    {
        return [
            Text::make('First')->key('settings.name'),
            Text::make('Second')->key('settings.name'),
        ];
    }
}
