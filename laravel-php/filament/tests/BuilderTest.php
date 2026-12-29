<?php

use Filament\Actions\Action;
use Filament\Expression;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Illuminate\Auth\Access\Response;

it('resolves a grouped catalogue beside the builder and its labels and lazy schemas inside each block', function (): void {
    $body = Builder::make('body')->collapsible()->cloneable()->blockIcons()->blockPickerColumns(['md' => 2])->blockPickerColumns(3)
        ->addActionAlignment(addActionAlignment: 'end')
        ->blockPreviews(static fn (Get $get): bool => $get('prefix') === 'Preview')
        ->blocks(static fn (Get $get): array => [
            'Content' => [Block::make('heading')->icon('heroicon-o-h1')->maxItems(2)
                ->columns(static fn (Get $get): int => $get('title') === 'us' ? 2 : 1)
                ->dense(static fn (array $state): bool => $state['title'] === 'us')
                ->label(static fn (?array $state, ?string $uuid, ?int $index): string => $state === null ? 'Heading' : "{$uuid}:{$index} {$state['title']}")
                ->schema(static fn (): Schema => Schema::make()->lazyLoaded()->components([
                    TextInput::make('title')->live(),
                    TextInput::make('subtitle')->default(static fn (Get $get): string => $get('../../../prefix') . $get('title')),
                    Builder::make('links')->blocks([Block::make('link')]),
                ]))],
            Block::make('line_break')->label('editor.break')->translateLabel(),
            Block::make('image')->hidden($get('prefix') === 'About '),
            Block::make('secret')->authorize(false),
        ]);
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([TextInput::make('prefix')->default('About '), $body])
            ->fillUsing(static fn (): array => ['body' => ['first' => ['type' => 'heading', 'data' => ['title' => 'us']]]]),
    ])])->register();

    app('translator')->addLines(['editor.break' => 'New line'], 'en');
    $form = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    $builder = $form['schema'][1];
    expect($form['props']['state']['body.first.data.subtitle'])->toBe('About us')
        ->and($builder['props']['addActionAlignment'])->toBe('end')
        ->and($builder['props']['blocks'])->toBe([
            ['name' => 'line_break', 'label' => 'New line', 'icon' => null, 'group' => null],
            ['name' => 'heading', 'label' => 'Heading', 'icon' => 'heroicon-o-h1', 'group' => 'Content'],
        ])
        ->and($builder['props']['blockPickerWidth'])->toBe('2xl')
        ->and($builder['props']['blockPickerColumns'])->toBe(['default' => 1, 'md' => 2, 'lg' => 3]);
    $item = collect($builder['schema'])->firstWhere('type', 'builder-item');
    expect($item['props']['label'])->toBe('first:0 us')
        ->and($item['schemaLayout'])->toBe(['columns' => ['lg' => 2], 'gap' => 'compact'])
        ->and($item['lazyLoaded']['fields'])->toBe(['body.first.data.title', 'body.first.data.subtitle', 'body.first.data.links'])
        ->and($item['lazyLoaded']['typedCollections'])->toBe(['body.first.data.links']);
});

it('does not let a `cloneable()` expression override the maximum for a block type', function (): void {
    $body = Builder::make('body')->cloneable(Expression::state('type')->isFilled())->blocks([
        Block::make('heading')->maxItems(1),
        Block::make('paragraph'),
    ]);
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([$body])->fillUsing(static fn (): array => ['body' => [
            ['type' => 'heading', 'data' => []], ['type' => 'paragraph', 'data' => []],
        ]]),
    ])])->register();

    $items = collect($this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.schema'))
        ->where('type', 'builder-item')->values();
    expect($items[0]['props']['cloneable'])->toBeFalse()
        ->and($items[0]['expressions']['cloneable'] ?? null)->toBeNull()
        ->and($items[1]['expressions']['cloneable'])->not->toBeNull();
});

it('checks the selected block again for additions and submissions and preserves policy denials', function (): void {
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([Builder::make('body')->blocks([
            Block::make('heading')->schema([TextInput::make('title')->default('New')])->maxItems(1),
            Block::make('secret')->authorize(static fn (): Response => Response::denyAsNotFound()),
        ])]),
    ])])->register();

    $add = fn (string $block, array $state = ['body' => []]) => $this->postJson('/admin/edit', [
        'component' => 'form.body.@addButton.button', 'method' => 'action', 'arguments' => ['block' => $block], 'state' => $state,
    ]);
    $add('secret')->assertNotFound();
    $add('missing')->assertUnprocessable();
    $add('heading', ['body' => ['a'], 'body.a.type' => 'heading'])->assertForbidden();
    $state = $add('heading')->assertOk()->json('state');
    $key = $state['body'][0];
    expect($state["body.{$key}.type"])->toBe('heading')
        ->and($state["body.{$key}.data.title"])->toBe('New');
    $this->postJson('/admin/edit', ['component' => 'form', 'method' => 'submit', 'state' => ['body' => ['a'], 'body.a.type' => 'secret']])->assertNotFound();
});

it('edits only the selected preview and rejects invalid data and stale identities', function (): void {
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([Builder::make('body')->blockPreviews(areInteractive: true)->blocks([
            Block::make('heading')->preview('heading')->dense(static fn (array $state): bool => $state['title'] === 'Two')->schema([
                TextInput::make('title')->required()->live()
                    ->fillUsing(static fn (string $state): string => 'Loaded ' . $state)
                    ->submitUsing(static fn (string $state): string => 'Saved ' . $state),
            ]),
            Block::make('image'),
        ])]),
    ])])->register();

    $state = ['body' => ['a', 'b'], 'body.a.type' => 'heading', 'body.a.data.title' => 'One', 'body.b.type' => 'heading', 'body.b.data.title' => 'Two'];
    $edit = fn (string $title, string $identity = 'heading') => $this->postJson('/admin/edit', [
        'component' => 'form.body.b.@editButton.button', 'method' => 'applySurface', 'state' => $state,
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['identity' => $identity], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['title' => $title], 'arguments' => (object) [],
        ]],
    ]);
    $edit('')->assertOk()->assertJsonStructure(['result' => ['errors' => ['title']]]);
    $edit('Three', 'image')->assertUnprocessable();
    $edit('Three')->assertOk()->assertJsonPath('result.result', true)->assertJsonPath('state', ['body.b.data.title' => 'Three']);
    $this->postJson('/admin/edit', [
        'component' => 'form.body.b.@editButton.button', 'method' => 'prepareSurface', 'state' => $state,
        'arguments' => ['surface' => 'modal', 'mount' => ['identity' => 'heading']],
    ])->assertOk()->assertJsonPath('result.schema.0.props.state.title', 'Two')
        ->assertJsonPath('result.schema.0.schemaLayout.gap', 'compact');
    $this->postJson('/admin/edit', [
        'component' => 'form.body.b.@editButton.button', 'method' => 'surface', 'state' => $state,
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['identity' => 'heading'], 'request' => [
            'component' => 'form', 'method' => 'afterStateUpdated', 'state' => ['title' => 'Three'], 'arguments' => (object) [],
            'updated' => ['title'], 'old' => ['title' => 'Two'],
        ]],
    ])->assertOk()->assertJsonStructure(['result' => ['schemaLayout']])->assertJsonPath('result.schemaLayout', null);
});

it('opens an empty block schema when inserting between existing previews', function (): void {
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([Builder::make('body')->blockPreviews()->blocks([
            Block::make('heading')->schema(static fn (Get $get, array $state): array => [
                TextInput::make('title')->default($get('title') ?? $state['title'] ?? $get('../../../prefix')),
            ]),
        ]), TextInput::make('prefix')]),
    ])])->register();

    $this->postJson('/admin/edit', [
        'component' => 'form.body.a.@addBetweenButton.button', 'method' => 'prepareSurface',
        'state' => ['prefix' => 'New', 'body' => ['a', 'b'], 'body.a.type' => 'heading', 'body.a.data.title' => 'One', 'body.b.type' => 'heading', 'body.b.data.title' => 'Two'],
        'arguments' => ['surface' => 'modal', 'mount' => ['identity' => 'heading', 'block' => 'heading']],
    ])->assertOk()->assertJsonPath('result.schema.0.props.state.title', 'New');
});

it('adds extra actions in the current block and lets later actions replace the same key', function (): void {
    $body = Builder::make('body')->blocks([Block::make('heading'), Block::make('paragraph')])
        ->extraItemActions([Action::make('inspect'), static fn (): Action => Action::make('copy')])
        ->extraItemActions(static fn (Get $get): array => $get('type') === 'heading' ? [Action::make('inspect')->label('Inspect heading')] : []);
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([$body])->fillUsing(static fn (): array => ['body' => [
            ['type' => 'heading', 'data' => []], ['type' => 'paragraph', 'data' => []],
        ]]),
    ])])->register();

    $items = collect($this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.schema'))
        ->where('type', 'builder-item')
        ->map(static fn (array $item): array => collect(collect($item['schema'])->firstWhere('props.slot', 'extraItemActions')['schema'])->pluck('props.label')->all());
    expect($items->values()->all())->toBe([['Inspect heading', 'Copy'], ['Inspect', 'Copy']]);
});
