<?php

use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Trigger;
use Filament\Schemas\Method;
use Filament\Schemas\TableColumn;
use Filament\VerticalAlignment;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

it('fills transformed item sources and submits nested ordered data through field callbacks', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['teams' => [['title' => '  Engineering  ', 'members' => [['name' => 'Ada']]]]])
            ->submitUsing(function (array $data) use (&$submitted): void {
                $submitted = $data;
            })
            ->schema([
                Repeater::make('teams')->fillUsing(static fn (array $state): array => [...$state, ['title' => 'Support', 'members' => []]])
                    ->submitUsing(static fn (array $state): array => ['groups' => $state])->schema([
                        TextInput::make('title')->fillUsing(static fn (string $state): string => trim($state)),
                        Repeater::make('members')->schema([
                            TextInput::make('name')->fillUsing(static fn (string $state): string => strtoupper($state))->submitUsing(static fn (string $state): string => strtolower($state)),
                            TextInput::make('role')->default('member'),
                            TextInput::make('secret')->hidden()->default('private'),
                        ]),
                    ]),
                Repeater::make('empty')->defaultItems(0),
            ]),
    ])])->register();

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    $state = $response->json('props.page.schema.0.props.state');
    expect($state)->toBe([
        'teams' => ['0', '1'], 'teams.0.title' => 'Engineering', 'teams.0.members' => ['0'],
        'teams.0.members.0.name' => 'ADA', 'teams.0.members.0.role' => 'member',
        'teams.1.title' => 'Support', 'teams.1.members' => [], 'empty' => [],
    ]);
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['teams' => ['groups' => [
        ['title' => 'Engineering', 'members' => [['name' => 'ada', 'role' => 'member']]],
        ['title' => 'Support', 'members' => []],
    ]], 'empty' => []]);
});

it('starts with `defaultItems()` empty items or the `default()` items, filling their field defaults, only when the form has no value', function (): void {
    $schema = static fn (): array => [TextInput::make('name'), TextInput::make('role')->default('member')];
    $form = static fn (?array $fill): Form => Form::make('form')->fillUsing(static fn (): array => $fill ?? [])->schema([
        Repeater::make('members')->schema($schema()),
        Repeater::make('guests')->defaultItems(2)->schema($schema()),
        Repeater::make('owners')->defaultItems(2)->default([['name' => 'Ada'], ['name' => 'Grace', 'role' => 'owner']])->schema($schema()),
        Repeater::make('admins')->default([['name' => 'Ada']])->defaultItems(0)->schema($schema()),
    ]);
    Panel::make('admin')->pages([
        Page::make('new')->content([$form(null)]),
        Page::make('edit')->content([$form(['members' => [], 'guests' => [['name' => 'Alan']], 'owners' => [], 'admins' => []])]),
    ])->register();

    expect($this->get('/admin/new', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state'))->toBe([
        'members' => ['0'], 'members.0.name' => '', 'members.0.role' => 'member',
        'guests' => ['0', '1'], 'guests.0.name' => '', 'guests.0.role' => 'member', 'guests.1.name' => '', 'guests.1.role' => 'member',
        'owners' => ['0', '1'], 'owners.0.name' => 'Ada', 'owners.0.role' => 'member', 'owners.1.name' => 'Grace', 'owners.1.role' => 'owner',
        'admins' => [],
    ]);
    expect($this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state'))->toBe([
        'members' => [], 'guests' => ['0'], 'guests.0.name' => 'Alan', 'guests.0.role' => 'member', 'owners' => [], 'admins' => [],
    ]);
});

it('checks the strictest processing limit before allocating or filling default items', function (): void {
    $render = static fn (Form $form): array => Schema::render([$form], new Context(Request::create('/')));
    $members = Repeater::make('members')->key('names')->defaultItems(static fn (): int => PHP_INT_MAX);
    $roles = Repeater::make('members')->key('roles')->maxItemsForProcessing(2);

    expect(fn () => $render(Form::make('form')->schema([$members, $roles])))
        ->toThrow(LogicException::class, 'The members field may not have more than 2 items.');

    $members->defaultItems(static fn (): int => -1);
    expect(fn () => $render(Form::make('form')->schema([$members])))
        ->toThrow(LogicException::class, 'The members field needs a non-negative default item count.');

    $calls = 0;
    $members->default(static fn (): array => [[], []])->fillUsing(static function (array $state) use (&$calls): array {
        $calls++;

        return $state;
    });
    $form = Form::make('form')->maxItemsForProcessing(5)->schema([
        Repeater::make('teams')->defaultItems(2)->schema([$members]),
    ]);

    expect(fn () => $render($form))->toThrow(LogicException::class, 'The form may not have more than 5 items.')
        ->and($calls)->toBe(1);

    $siblings = [$members, Repeater::make('guests')];

    foreach ([$siblings, array_reverse($siblings)] as $fields) {
        $calls = 0;
        $form = Form::make('form')->maxItemsForProcessing(4)->schema([
            Repeater::make('teams')->default([['guests' => [[], []]]])->schema($fields),
        ]);
        expect(fn () => $render($form))->toThrow(LogicException::class, 'The form may not have more than 4 items.')
            ->and($calls)->toBe(0);
    }

    $form = Form::make('form')->maxItemsForProcessing(3)
        ->fillUsing(static fn (): array => ['tags' => (object) ['first' => 'news', 'second' => 'php']])
        ->schema([$members, Repeater::make('tags')->simple(TextInput::make('tag'))]);
    expect(fn () => $render($form))->toThrow(LogicException::class, 'The form may not have more than 3 items.')
        ->and($calls)->toBe(0);
});

it('resolves `table()` once for all rows and counts hidden and grouped components as cells', function (): void {
    $calls = 0;
    $repeater = Repeater::make('members')
        ->table(static function (array $state) use (&$calls): array {
            $calls++;

            return [
                TableColumn::make('Member (' . count($state) . ')')->markAsRequired(static fn (array $state): bool => $state[0]['name'] === 'Ada'),
                TableColumn::make('Role')->markAsRequired()->markAsRequired(false),
            ];
        })->schema(static fn (): array => [
            Section::make()->schema([TextInput::make('name'), TextInput::make('email')]),
            TextInput::make('role')->hidden(),
        ]);
    $form = Form::make('edit')->fillUsing(static fn (): array => ['members' => [['name' => 'Ada'], ['name' => 'Grace']]])->schema([$repeater]);
    Schema::validate([$form]);
    expect($calls)->toBe(0);

    $node = Schema::render([$form], new Context(Request::create('/')))[0]['schema'][0];
    expect($calls)->toBe(1)
        ->and($node['props']->table[0])->toMatchArray(['label' => 'Member (2)', 'required' => true])
        ->and($node['props']->table[1])->not->toHaveKey('required')
        ->and($node['schema'][0]['schema'][0]['schema'][0]['props']->required)->toBeFalse()
        ->and($node['schema'][1]['schema'][1]['hidden'])->toBeTrue();
});

it('applies `TableColumn` alignment shortcuts while their condition holds, and lets the last alignment call win', function (): void {
    $columns = [
        TableColumn::make('A')->alignRight()->width(200),
        TableColumn::make('B')->alignCenter(static fn (array $state): bool => count($state) > 1)->verticallyAlignEnd(),
        TableColumn::make('C')->alignCenter(static fn (array $state): bool => count($state) > 5)->verticallyAlignCenter(false),
        TableColumn::make('D')->alignBetween()->alignment(Alignment::End)->verticalAlignment(VerticalAlignment::Center),
        TableColumn::make('E')->alignEnd(false)->verticallyAlignCenter(),
    ];
    $form = Form::make('edit')->fillUsing(static fn (): array => ['members' => [['a' => 1], ['a' => 2]]])->schema([
        Repeater::make('members')->table($columns)->schema(array_map(TextInput::make(...), ['a', 'b', 'c', 'd', 'e'])),
    ]);

    $table = Schema::render([$form], new Context(Request::create('/')))[0]['schema'][0]['props']->table;

    expect(array_map(static fn (array $column): array => [$column['alignment'], $column['verticalAlignment'], $column['width']], $table))->toBe([
        ['right', 'start', '200px'],
        ['center', 'end', null],
        ['start', 'start', null],
        ['end', 'center', null],
        ['start', 'center', null],
    ]);
});

it('lets the last of `simple()` and `table()` choose the layout and submitted item shape', function (): void {
    $context = new Context(Request::create('/'));
    $repeater = Repeater::make('contacts')->table(static fn (): never => throw new RuntimeException('Replaced table evaluated'))
        ->simple(TextInput::make('email'));
    expect($repeater->getSimpleItem())->toBe('email')
        ->and($repeater->getProps($context))->not->toHaveKey('table');

    expect($repeater->table([])->getSimpleItem())->toBe('email')
        ->and($repeater->table(null)->getSimpleItem())->toBe('email');

    $repeater->table([TableColumn::make('Email')]);
    expect($repeater->getSimpleItem())->toBeNull()
        ->and($repeater->getProps($context))->toHaveKey('table')
        ->and($repeater->getProps($context)['simple'])->toBeFalse();

    foreach ([null, [], static fn (): ?array => null] as $columns) {
        expect($repeater->table($columns)->getProps($context))->not->toHaveKey('table');
    }

    $repeater->simple(TextInput::make('email'))->table(static fn (): array => []);
    expect($repeater->getSimpleItem())->toBeNull();
});

it('derives `table()` columns from fixed field labels and required indicators without items, and lets explicit columns or removal replace them', function (): void {
    $repeater = Repeater::make('members')->table()->schema([
        TextInput::make('name')->label('Full name')->required(),
        TextInput::make('email_address')->markAsRequired(),
        TextInput::make('role')->required()->markAsRequired(false),
        TextInput::make('secret')->hidden(),
    ]);
    $form = Form::make('edit')->fillUsing(static fn (): array => ['members' => []])->schema([$repeater]);
    Schema::validate([$form]);
    $render = static fn (): array => Schema::render([$form], new Context(Request::create('/')))[0]['schema'][0];

    $node = $render();
    expect($node['schema'] ?? [])->toBe([])
        ->and(array_map(static fn (array $column): array => [$column['label'], $column['required'] ?? false], $node['props']->table))->toBe([
            ['Full name', true],
            ['Email address', true],
            ['Role', false],
            ['Secret', false],
        ])
        ->and($repeater->shouldRenderWithItem())->toBeTrue();

    $repeater->table([TableColumn::make('Member'), TableColumn::make('Email'), TableColumn::make('Role'), TableColumn::make('Secret')]);
    expect(array_column($render()['props']->table, 'label'))->toBe(['Member', 'Email', 'Role', 'Secret']);

    foreach ([false, null] as $columns) {
        expect($repeater->table()->table($columns)->shouldRenderWithItem())->toBeFalse()
            ->and($render()['props'])->not->toHaveKey('table');
    }

    $repeater->table()->simple(TextInput::make('email'));
    expect($repeater->getSimpleItem())->toBe('email')
        ->and($render()['props'])->not->toHaveKey('table');
});

it('rejects deriving `table()` columns from schemas that need callbacks or expressions, without running them', function (Closure $configure, string $message): void {
    $repeater = $configure(Repeater::make('members')->table());

    expect(static fn () => Schema::validate([Form::make('edit')->schema([$repeater])]))
        ->toThrow(LogicException::class, "Repeater [members] can't derive {$message}. Pass one TableColumn per component to table() instead.");
})->with([
    'schema callback' => [static fn (Repeater $repeater): Repeater => $repeater->schema(static fn (): never => throw new RuntimeException('Schema evaluated')), 'table() columns from a schema callback'],
    'empty schema' => [static fn (Repeater $repeater): Repeater => $repeater->schema([]), 'table() columns from an empty schema'],
    'layout component' => [static fn (Repeater $repeater): Repeater => $repeater->schema([Section::make()->schema([TextInput::make('name')])]), 'table() columns from a [section] component'],
    'label callback' => [static fn (Repeater $repeater): Repeater => $repeater->schema([TextInput::make('name')->label(static fn (): never => throw new RuntimeException('Label evaluated'))]), 'a table() column from field [name], whose label or required indicator is set by a callback or expression'],
    'required expression' => [static fn (Repeater $repeater): Repeater => $repeater->schema([TextInput::make('name')->required(Expression::state('role')->isFilled())]), 'a table() column from field [name], whose label or required indicator is set by a callback or expression'],
    'required indicator callback' => [static fn (Repeater $repeater): Repeater => $repeater->schema([TextInput::make('name')->required()->markAsRequired(static fn (): bool => false)]), 'a table() column from field [name], whose label or required indicator is set by a callback or expression'],
    'relationship name callback without a label' => [static fn (Repeater $repeater): Repeater => $repeater->schema([Select::make('author_id')->relationship(static fn (): never => throw new RuntimeException('Relationship evaluated'), 'name')]), 'a table() column from field [author_id], whose label or required indicator is set by a callback or expression'],
]);

it('derives a `table()` column from a relationship select with a callback name once it has a fixed label', function (): void {
    expect(Select::make('author_id')->relationship(static fn (): string => 'author', 'name')->label('Author')->hasFixedTableColumn())->toBeTrue()
        ->and(Select::make('author_id')->relationship('author', 'name')->hasFixedTableColumn())->toBeTrue();
});

it('checks fixed column counts at startup and dynamic columns and each resolved row when rendering', function (): void {
    $repeater = Repeater::make('members')->table([TableColumn::make('Name')]);
    expect(static fn () => Schema::validate([$repeater->schema([])]))->toThrow(LogicException::class, 'one column');

    $form = Form::make('edit')->fillUsing(static fn (): array => ['members' => [[], []]])->schema([$repeater]);
    $repeater->schema(static fn (Context $context): array => $context->getItemIndex() === 0 ? [TextInput::make('name')] : []);
    Schema::validate([$form]);
    expect(static fn () => Schema::render([$form], new Context(Request::create('/'))))->toThrow(LogicException::class, 'one column');

    $repeater->schema([TextInput::make('name')])->table(static fn (): array => [TableColumn::make('Name'), TableColumn::make('Role')]);
    Schema::validate([$form]);
    expect(static fn () => Schema::render([$form], new Context(Request::create('/'))))->toThrow(LogicException::class, 'one column');
});

it('checks tables built by a dynamic section after sibling defaults settle, even without rows', function (): void {
    $mode = TextInput::make('mode')->default('full');
    $form = Form::make('edit')->schema([
        $mode,
        Section::make()->schema(static fn (Get $get): array => [
            Repeater::make('members')->table([TableColumn::make('Name'), TableColumn::make('Role')])->schema([
                TextInput::make('name'),
                ...($get('mode') === 'full' ? [TextInput::make('role')] : []),
            ]),
        ]),
    ]);
    Schema::validate([$form]);
    $render = static fn (): array => Schema::render([$form], new Context(Request::create('/')));
    expect($render()[0]['schema'][1]['schema'][0]['props']->table)->toHaveCount(2);

    $mode->default('compact');
    expect($render)->toThrow(LogicException::class, 'one column');
});

it('checks the current table columns when `partiallyRenderComponentsAfterStateUpdated()` targets a keyed row but keeps leaf patches local', function (): void {
    $form = Form::make('edit')->schema([
        TextInput::make('mode')->live()->partiallyRenderComponentsAfterStateUpdated(['/members.a']),
        Repeater::make('members')
            ->table(static fn (Get $get): array => $get('mode') === 'compact'
                ? [TableColumn::make('Name')]
                : [TableColumn::make('Name'), TableColumn::make('Role')])
            ->schema(static fn (Get $get): array => [
                TextInput::make('name')->live()->partiallyRenderAfterStateUpdated(),
                ...($get('/mode') === 'full' ? [TextInput::make('role')] : []),
            ]),
    ]);
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();
    $update = fn (string $mode, string $updated) => $this->postJson('/admin/teams', [
        'component' => 'edit', 'method' => 'afterStateUpdated', 'updated' => [$updated],
        'state' => ['mode' => $mode, 'members' => ['a'], 'members.a.name' => 'Ada'],
    ]);

    $leaf = $update('full', 'members.a.name')->assertOk()->assertJsonMissingPath('schema')->json('nodes');
    expect(array_keys($leaf))->toBe(['edit.members.a.name']);

    $this->withoutExceptionHandling();
    expect(fn () => $update('invalid', 'mode'))->toThrow(LogicException::class, 'one column');

    $nodes = $update('compact', 'mode')->assertOk()->assertJsonMissingPath('schema')->json('nodes');
    expect(array_keys($nodes))->toBe(['edit.members'])
        ->and($nodes['edit.members']['props']['table'])->toHaveCount(1)
        ->and($nodes['edit.members']['schema'][0]['schema'])->toHaveCount(1);
});

it('refreshes a dynamically built repeater when switching to cards but keeps fixed non-table row patches local', function (): void {
    $form = Form::make('edit')->schema([
        TextInput::make('mode')->live()->partiallyRenderComponentsAfterStateUpdated(['/members.a', '/afterHeader.teams.b']),
        Section::make()
            ->afterHeader([Repeater::make('teams')->schema([TextInput::make('name')])])
            ->schema(static fn (Get $get): array => [
                Repeater::make('members')->table($get('mode') === 'table' ? [TableColumn::make('Name')] : null)
                    ->schema([TextInput::make('name')]),
            ]),
    ]);
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();
    $update = fn (string $mode) => $this->postJson('/admin/teams', [
        'component' => 'edit', 'method' => 'afterStateUpdated', 'updated' => ['mode'],
        'state' => ['mode' => $mode, 'members' => ['a'], 'members.a.name' => 'Ada', 'afterHeader.teams' => ['b'], 'afterHeader.teams.b.name' => 'Design'],
    ])->assertOk()->assertJsonMissingPath('schema')->json('nodes');

    expect($update('table')['edit.members']['props']['table'])->toHaveCount(1);
    $nodes = $update('cards');
    expect(array_keys($nodes))->toBe(['edit.members', 'edit.afterHeader.teams.b'])
        ->and($nodes['edit.members']['props'])->not->toHaveKey('table');
});

it('keeps nested repeater keys when a hook replaces the parent and updates a child', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('teams')->schema([
                Repeater::make('members')->schema([TextInput::make('name')]),
            ]),
            TextInput::make('trigger')->afterStateUpdated(static function (Set $set): void {
                $set('teams', ['t' => ['members' => ['a', 'b']], 'u' => ['members' => ['c', 'd']]]);
                $set('teams.t.members.a.name', 'Ada');
                $set('teams.u.members.d', (object) ['name' => 'Dorothy']);
            }),
        ]),
    ])])->register();

    $state = $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['trigger'],
        'state' => ['trigger' => 'go', 'teams' => []],
    ])->assertOk()->json('state');

    expect($state['teams.t.members'])->toBe(['a', 'b']);
    expect($state['teams.t.members.a.name'])->toBe('Ada');
    expect($state['teams.u.members'])->toBe(['c', 'd']);
    expect($state['teams.u.members.d.name'])->toBe('Dorothy');
});

it('restores protected collection subtrees before descendants without exposing hidden state to expressions', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => ['kept' => ['name' => 'Ada']]])
            ->submitUsing(function (array $data) use (&$submitted): void {
                $submitted = $data;
            })->schema([
                Repeater::make('members')->disabled()->submittedWhenDisabled()->schema([
                    TextInput::make('name')->submittedWhenDisabled(),
                    TextInput::make('secret')->hidden()->default('private'),
                ]),
                Text::make(Expression::when(Expression::state('members')->is(['kept']), then: 'keys', otherwise: 'wrong'))->key('report'),
            ]),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'members' => ['forged'], 'members.forged.name' => 'Evil', 'members.kept.name' => 'Forged', 'members.kept.secret' => 'Evil',
    ]])->assertOk()->assertJsonMissingPath('errors')->assertDontSee('private')->assertDontSee('Evil')
        ->assertJsonPath('submitted.schema.1.props.content', 'keys');
    expect($submitted)->toBe(['members' => [['name' => 'Ada']]]);
});

it('applies `addActionLabel()` before the `addAction()` customizer and defaults to the repeater label', function (): void {
    $confirm = static fn (Action $action): Action => $action->requiresConfirmation();
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('keys')->label('API keys')->validationAttribute('credentials')->required()->addAction($confirm),
            Repeater::make('tokens')->addActionLabel(static fn (): string => 'Add token')->addAction($confirm),
            Repeater::make('secrets')->addAction(static fn (Action $action): Action => $action->label('New secret'))->addActionLabel('Add secret'),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.label', 'API keys')
        ->assertJsonPath('props.page.schema.0.schema.0.props.addActionLabel', 'Add to API keys')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.label', 'Add to API keys')
        ->assertJsonPath('props.page.schema.0.schema.1.props.addActionLabel', 'Add token')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.schema.0.props.label', 'Add token')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.requiresConfirmation', true)
        ->assertJsonPath('props.page.schema.0.schema.2.schema.0.schema.0.props.label', 'New secret');

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['keys' => [], 'tokens' => [], 'secrets' => []]])
        ->assertOk()->assertJsonPath('errors.keys', 'The credentials field is required.');
});

it('makes items collapsible through `collapsed()` only until `collapsible()` is called', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('implied')->collapsed(),
            Repeater::make('before')->collapsible(false)->collapsed(),
            Repeater::make('after')->collapsed()->collapsible(false),
            Repeater::make('open')->collapsible()->collapsed(false),
        ]),
    ])])->register();

    $schema = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');

    expect(array_map(static fn (array $node): array => [$node['props']['collapsible'], $node['props']['collapsed']], $schema))
        ->toBe([[true, true], [false, true], [false, true], [true, false]]);
});

it('validates inactive `addActionAlignment()` branches before sending them to the browser', function (): void {
    Repeater::make('members')
        ->addActionAlignment(Expression::when(Expression::all(), then: Alignment::End, otherwise: 'middle'))
        ->getProps(new Context(Request::create('/')));
})->throws(LogicException::class, 'An alignment');

it('validates descendants of unsubmitted collections but skips descendants of omitted parents', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        })->schema([
            Repeater::make('members')->submitted(false)->schema([TextInput::make('name')->required()]),
            Repeater::make('hidden')->hidden()->schema([TextInput::make('name')->required()->submittedWhenHidden()]),
            Repeater::make('disabled')->disabled()->schema([TextInput::make('name')->required()->submittedWhenDisabled()]),
        ]),
    ])])->register();
    $response = $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['members' => ['a'], 'members.a.name' => '']])->assertOk();
    expect($response->json('errors'))->toBe(['members.a.name' => 'The name field is required.']);
    expect($submitted)->toBeNull();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['members' => ['a'], 'members.a.name' => 'Ada']])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe([]);
});

it('maps handler indexes through nested `simple()` repeaters while keeping field rule errors on their original keys', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Section::make('Mail')->statePath('mail')->schema([
                Repeater::make('groups')->simple(Repeater::make('members')->simple(TextInput::make('email')->required()))
                    ->submitUsing(static fn (array $state): array => $state),
            ]),
        ])->submitUsing(static function (array $data): never {
            expect($data['mail']['groups'])->toBe([['First', 'Second'], ['Third']]);

            throw ValidationException::withMessages([
                'mail.groups.0.1' => 'Already taken.',
                'mail.groups.1.0' => 'Unavailable.',
                'mail.groups.1.5' => 'Unknown member.',
                'other.2' => 'Another error.',
            ]);
        }),
    ])])->register();
    $state = [
        'mail.groups' => ['1', '0'], 'mail.groups.1.members' => ['0', 'new'], 'mail.groups.0.members' => ['5'],
        'mail.groups.1.members.0.email' => 'First', 'mail.groups.1.members.new.email' => 'Second', 'mail.groups.0.members.5.email' => 'Third',
    ];
    $submit = ['component' => 'form', 'method' => 'submit'];
    $this->postJson('/admin/settings', [...$submit, 'state' => [...$state, 'mail.groups.1.members.0.email' => '']])
        ->assertOk()->assertJsonPath('errors', ['mail.groups.1.members.0.email' => 'The email field is required.']);
    $this->postJson('/admin/settings', [...$submit, 'state' => $state])->assertOk()->assertExactJson([
        'result' => null,
        'errors' => ['mail.groups.1.members.new.email' => 'Already taken.', 'mail.groups.0.members.5.email' => 'Unavailable.', 'other.2' => 'Another error.'],
        'formErrors' => ['Unknown member.'],
    ]);
});

it('maps a shared repeater path once and keeps ambiguous errors off individual rows', function (bool $simple, bool $reverse): void {
    $rows = static fn (string $key): Repeater => $simple
        ? Repeater::make('members')->key($key)->simple(TextInput::make('name'))
        : Repeater::make('members')->key($key)->schema([TextInput::make('name')]);
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            $rows('one'),
            $rows('two')->submitUsing(static fn (array $state): array => $reverse ? array_reverse($state) : $state),
        ])->submitUsing(static function (array $data) use ($simple, $reverse): never {
            $expected = $simple ? ['Bob', 'Ann'] : [['name' => 'Bob'], ['name' => 'Ann']];
            expect($data['members'])->toBe($reverse ? array_reverse($expected) : $expected);

            throw ValidationException::withMessages([($simple ? 'members.0' : 'members.0.name') => 'First']);
        }),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'members' => ['1', '0'], 'members.1.name' => 'Bob', 'members.0.name' => 'Ann',
    ]])->assertOk()->assertExactJson($reverse
        ? ['result' => null, 'formErrors' => ['First']]
        : ['result' => null, 'errors' => ['members.1.name' => 'First']]);
})->with([false, true])->with([false, true]);

it('returns only form errors when a collection transform changes item order or a submitted index is invalid', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('members')->schema([TextInput::make('email')])->submitUsing(static fn (array $state): array => array_reverse($state)),
            Repeater::make('others')->schema([TextInput::make('name')]),
        ])->submitUsing(static fn (): never => throw ValidationException::withMessages([
            'members.0.email' => 'Reordered.', 'others.01.name' => 'Invalid index.', 'others.9.name' => 'Out of range.',
        ])),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'members' => ['0', '1'], 'members.0.email' => 'First', 'members.1.email' => 'Second',
        'others' => ['01', '9'], 'others.01.name' => 'Ada', 'others.9.name' => 'Grace',
    ]])->assertOk()->assertExactJson(['result' => null, 'formErrors' => ['Reordered.', 'Invalid index.', 'Out of range.']]);
});

it('resolves rule field names relative to nested items and sections, including exclusions', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        })->schema([
            TextInput::make('email'),
            TextInput::make('role'),
            Repeater::make('teams')->schema([
                Repeater::make('members')->schema([
                    TextInput::make('email'),
                    TextInput::make('confirm_email')->rules(['same:email']),
                    TextInput::make('role'),
                    TextInput::make('badge')->required()->rules(['exclude_unless:role,staff']),
                    Section::make('Contact')->key('contact')->statePath('contact')->schema([
                        TextInput::make('email'),
                        TextInput::make('confirm_email')->rules(['same:email']),
                    ]),
                ]),
            ]),
        ]),
    ])])->register();

    $state = [
        'email' => 'root@example.com', 'role' => 'staff', 'teams' => ['t'], 'teams.t.members' => ['m'], 'teams.t.members.m.role' => 'guest',
        'teams.t.members.m.email' => 'ada@example.com', 'teams.t.members.m.confirm_email' => 'root@example.com',
        'teams.t.members.m.contact.email' => 'home@example.com', 'teams.t.members.m.contact.confirm_email' => 'ada@example.com',
    ];
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()
        ->assertJsonPath('errors', [
            'teams.t.members.m.confirm_email' => 'The confirm email field must match email.',
            'teams.t.members.m.contact.confirm_email' => 'The confirm email field must match email.',
        ]);

    $state['teams.t.members.m.confirm_email'] = 'ada@example.com';
    $state['teams.t.members.m.contact.confirm_email'] = 'home@example.com';
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()
        ->assertJsonMissingPath('errors');
    expect($submitted['teams'][0]['members'][0])->toBe([
        'email' => 'ada@example.com', 'confirm_email' => 'ada@example.com', 'role' => 'guest',
        'contact' => ['email' => 'home@example.com', 'confirm_email' => 'home@example.com'],
    ]);
});

it('skips validation of unsubmitted fields and their items through a `validated()` closure', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('mode'),
            Repeater::make('drafts')->submitted(false)
                ->validated(static fn (Get $get): bool => $get('mode') !== 'draft')
                ->schema([TextInput::make('title')->required()]),
            TextInput::make('name')->required()->validated(false),
        ]),
    ])])->register();

    $request = ['component' => 'form', 'method' => 'submit'];
    $this->postJson('/admin/settings', [...$request, 'state' => ['mode' => 'publish', 'drafts' => ['a'], 'drafts.a.title' => '']])->assertOk()
        ->assertJsonPath('errors', ['drafts.a.title' => 'The title field is required.', 'name' => 'The name field is required.']);
    $this->postJson('/admin/settings', [...$request, 'state' => ['mode' => 'draft', 'drafts' => ['a'], 'drafts.a.title' => '']])->assertOk()
        ->assertJsonPath('errors', ['name' => 'The name field is required.']);
});

it('skips validation of fields inside unsubmitted collections through their own `validated()`', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        })->schema([
            TextInput::make('title'),
            Repeater::make('members')->submitted(false)->schema([TextInput::make('name')->required()->validated(false)]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Team', 'members' => ['a'], 'members.a.name' => '']])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['title' => 'Team']);
});

it('filters browser keys and foreign paths and retains explicit nulls without applying fill callbacks to edits', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        })->schema([
            Repeater::make('members')->schema([
                TextInput::make('name')->fillUsing(static fn (): string => 'not an edit'),
                TextInput::make('role')->default('default'),
            ]),
        ]),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'members' => ['b', 'a', 'b', 'bad.key', '', 42, str_repeat('x', 65)],
        'members.b.name' => 'Bob', 'members.b.role' => null, 'members.a.name' => 'Ada',
        'members.bad.key.name' => 'Forged', 'members.a.unknown' => 'Forged',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['members' => [['name' => 'Bob', 'role' => null], ['name' => 'Ada', 'role' => 'default']]]);
});

it('caps nested browser items before resolving their schemas and resolves limits without form state', function (): void {
    $resolutions = 0;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->maxItemsForProcessing(3)->schema([
            TextInput::make('limit'),
            Repeater::make('teams')->maxItemsForProcessing(static fn (Get $get): int => $get('limit') === null ? 2 : 100)->schema([
                Repeater::make('members')->schema([Section::make('Member')->schema(function () use (&$resolutions): array {
                    $resolutions++;

                    return [TextInput::make('name')];
                })]),
            ]),
        ]),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => ['limit' => '100', 'teams' => ['a', 'b', 'c']]])
        ->assertUnprocessable()->assertJsonPath('errors.teams.0', 'The teams field may not have more than 2 items.');
    expect($resolutions)->toBe(0);
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => [
        'teams' => ['a', 'b'], 'teams.a.members' => ['x', 'y'],
    ]])->assertUnprocessable()->assertJsonPath('errors.state.0', 'The form may not have more than 3 items.');
    expect($resolutions)->toBe(0);
});

it('reserves the form budget for fixed rows that determine the schema', function (bool $sendNote): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->maxItemsForProcessing(2)->schema([
            TextInput::make('kind')->live(),
            Section::make('Format')->schema(static fn (Get $get): array => $get('kind') === 'post' && filled($get('notes.0.text')) ? [TextInput::make('format')] : []),
            Section::make('Post')->schema(static fn (Get $get): array => [
                $get('kind') === 'post' && $get('format') !== 'rows'
                    ? Select::make('tags')->multiple()->options(['one' => 'One', 'two' => 'Two'])->default(['one', 'two'])
                    : Repeater::make('tags')->defaultItems(0)->simple(TextInput::make('tag')->hidden(static fn (): never => throw new LogicException('Over-budget row expanded.'))),
            ]),
            Repeater::make('notes')->defaultItems(1)->schema([TextInput::make('text')->default('Draft')]),
        ])->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $state = ['kind' => 'post', 'tags' => ['two', 'one']] + ($sendNote ? ['notes' => ['0'], 'notes.0.text' => 'Edited'] : []);
    $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['kind'], 'state' => $state + ['format' => 'select'],
    ])->assertOk()->assertJsonPath('schema.2.schema.0.props.multiple', true);

    $request = ['component' => 'form', 'method' => 'submit'];
    $this->postJson('/admin/settings', $request + ['state' => $state + ['format' => 'rows']])->assertUnprocessable()->assertInvalid('state');
    expect($submitted)->toBeNull();
    $this->postJson('/admin/settings', $request + ['state' => $state + ['format' => 'select']])->assertOk();
    expect($submitted['tags'])->toBe(['two', 'one'])
        ->and($submitted['notes'])->toBe([['text' => $sendNote ? 'Edited' : 'Draft']]);

    unset($state['tags']);
    $this->postJson('/admin/settings', $request + ['state' => $state + ['format' => 'rows']])->assertOk();
    expect($submitted['tags'])->toBe([]);
})->with([true, false]);

it('fills children and enforces the row limit when a helper shares the repeater path', function (bool $helperFirst): void {
    $submitted = null;
    $helper = Section::make('Helper')->schema(static fn (): array => [Hidden::make('members')->key('helper')->submitted(false)]);
    $rows = Repeater::make('members')->key('rows')->maxItemsForProcessing(1)->schema([TextInput::make('name')->required()]);
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema($helperFirst ? [$helper, $rows] : [$rows, $helper])->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $request = ['component' => 'form', 'method' => 'submit'];
    $this->postJson('/admin/settings', $request + ['state' => ['members' => ['a'], 'members.a.name' => 'Ada']])->assertOk();
    expect($submitted)->toBe(['members' => [['name' => 'Ada']]]);
    $this->postJson('/admin/settings', $request + ['state' => ['members' => ['a', 'b']]])->assertUnprocessable()->assertInvalid('members');
})->with([true, false]);

it('counts shared rows once for the form limit on browser input and add', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->maxItemsForProcessing(1)->schema([
            Repeater::make('members')->key('names')->schema([TextInput::make('name')]),
            Repeater::make('members')->key('roles')->schema([TextInput::make('role')]),
        ]),
    ])])->register();

    $update = ['component' => 'form', 'method' => 'afterStateUpdated'];
    $this->postJson('/admin/settings', [...$update, 'state' => ['members' => ['a']]])->assertOk();
    $this->postJson('/admin/settings', [...$update, 'state' => ['members' => ['a', 'b']]])->assertUnprocessable()->assertJsonValidationErrors('state');

    $add = ['component' => 'form.names', 'method' => 'add'];
    $state = $this->postJson('/admin/settings', [...$add, 'state' => ['members' => []]])->assertOk()->assertJsonCount(1, 'state.members')->json('state');
    $this->postJson('/admin/settings', [...$add, 'state' => $state])->assertOk()->assertJsonMissingPath('state');
});

it('respects the stricter item limit when adding or duplicating through a shared repeater', function (bool $strictFirst): void {
    $limit = static fn (array $subject): int => $subject['limit'];
    $names = Repeater::make('members')->key('names')->subject(['limit' => 4])->maxItemsForProcessing($limit)->cloneable()->schema([TextInput::make('name')]);
    $roles = Repeater::make('members')->key('roles')->subject(['limit' => 2])->maxItemsForProcessing($limit)->cloneable()->schema([TextInput::make('role')]);
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema(Schema::make()->subject(['limit' => 10])->components($strictFirst ? [$roles, $names] : [$names, $roles])),
    ])])->register();

    $state = ['members' => ['a'], 'members.a.name' => 'Ada', 'members.a.role' => 'Admin'];

    foreach (['add', 'clone'] as $method) {
        $call = ['component' => 'form.names', 'method' => $method, 'arguments' => ['item' => 'a']];
        $changes = $this->postJson('/admin/settings', [...$call, 'state' => $state])->assertOk()->assertJsonCount(2, 'state.members')->json('state');
        $this->postJson('/admin/settings', [...$call, 'state' => [...$state, ...$changes]])->assertOk()->assertJsonMissingPath('state');
    }

    $this->postJson('/admin/settings', ['component' => 'form.names', 'method' => 'add', 'state' => ['members' => ['a', 'b', 'c']]])
        ->assertUnprocessable()->assertJsonValidationErrors('members');
})->with(['stricter first' => true, 'stricter last' => false]);

it('does not add or duplicate beyond the item limit and preserves defaults on new items', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([Repeater::make('members')->maxItemsForProcessing(1)->cloneable()->schema([TextInput::make('name')->default('New')])]),
    ])])->register();

    foreach (['add', 'clone'] as $method) {
        $this->postJson('/admin/settings', ['component' => 'form.members', 'method' => $method, 'arguments' => ['item' => 'a'], 'state' => ['members' => ['a'], 'members.a.name' => 'Ada']])
            ->assertOk()->assertJsonMissingPath('state');
    }
    $response = $this->postJson('/admin/settings', ['component' => 'form.members', 'method' => 'add', 'state' => ['members' => []]])->assertOk();
    $item = $response->json('state.members.0');
    expect($item)->toMatch('/^[a-z0-9]{8}$/');
    expect($response->json('state')['members.' . $item . '.name'])->toBe('New');
});

it('isolates operation settings from writes made by other setting callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['mode' => 'open', 'members' => [['role' => 'member']]])->schema([
            TextInput::make('mode'),
            Repeater::make('members')
                ->addable(static function (Set $set): bool {
                    $set('mode', 'closed');

                    return true;
                })
                ->reorderable(static fn (Get $get): bool => $get('mode') === 'open')
                ->deletable(static function (Set $set): bool {
                    $set('role', 'owner');

                    return true;
                })
                ->cloneable(static fn (Get $get, array $state): bool => $get('role') === 'member' && $state[0]['role'] === 'member')
                ->schema([TextInput::make('role')]),
        ]),
    ])])->register();
    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    $response->assertJsonPath('props.page.schema.0.schema.1.props.reorderable', true)
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.cloneable', true);
    $state = $response->json('props.page.schema.0.props.state');
    expect($state)->toBe(['mode' => 'open', 'members' => ['0'], 'members.0.role' => 'member']);
    $this->postJson('/admin/settings', ['component' => 'form.members', 'method' => 'clone', 'arguments' => ['item' => '0'], 'state' => $state])
        ->assertOk()->assertJsonCount(2, 'state.members');
});

it('scopes `Get` to the item and `$state` to the nested repeater in dynamic schemas', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => [
            'teams' => [['members' => [['name' => 'Ada'], ['name' => 'Grace']]]],
        ])->schema([
            Repeater::make('teams')->schema([
                Repeater::make('members')->schema(static fn (Get $get, array $state): array => [
                    TextInput::make('name'),
                    Text::make($get('name') . ' of ' . count($state)),
                ]),
            ]),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['content' => 'Ada of 2'])
        ->assertJsonFragment(['content' => 'Grace of 2']);
});

it('injects the whole repeater `$state` while scoping per-item callbacks to the item', function (): void {
    $allowed = static fn (Context $context, array $state): bool => count($state) === 2 && $context->getString('role') !== 'owner';
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => [['role' => 'owner'], ['role' => 'member']]])->schema([
            Repeater::make('members')->deletable($allowed)->cloneable($allowed)->schema([TextInput::make('role')]),
        ]),
    ])])->register();

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    $response->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.deletable', false)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.deletable', true)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.cloneable', false)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.cloneable', true);
    $state = $response->json('props.page.schema.0.props.state');

    foreach (['delete', 'clone'] as $method) {
        $this->postJson('/admin/settings', ['component' => 'form.members', 'method' => $method, 'arguments' => ['item' => '0'], 'state' => $state])
            ->assertOk()->assertJsonMissingPath('state');
    }
    $this->postJson('/admin/settings', ['component' => 'form.members', 'method' => 'delete', 'arguments' => ['item' => '1'], 'state' => $state])
        ->assertOk()->assertJsonPath('state.members', ['0']);
    $response = $this->postJson('/admin/settings', ['component' => 'form.members', 'method' => 'clone', 'arguments' => ['item' => '1'], 'state' => $state])->assertOk();
    expect($response->json('state.members'))->toHaveCount(3);
    $item = $response->json('state.members.2');
    expect($response->json('state')['members.' . $item . '.role'])->toBe('member');
});

it('rolls back writing methods that exceed the form total including duplicated nested items', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->maxItemsForProcessing(3)->schema([
            Repeater::make('teams')->schema([Repeater::make('members')->schema([TextInput::make('name')])]),
            Repeater::make('notes')->schema([TextInput::make('text')]),
        ]),
    ])])->register();
    $state = ['teams' => ['a'], 'teams.a.members' => ['b'], 'teams.a.members.b.name' => 'Ada', 'notes' => ['c'], 'notes.c.text' => 'Note'];

    foreach (['add', 'clone'] as $method) {
        $this->postJson('/admin/settings', ['component' => 'form.teams', 'method' => $method, 'arguments' => ['item' => 'a'], 'state' => $state])
            ->assertOk()->assertJsonMissingPath('state');
    }
    $state['notes'] = [];
    unset($state['notes.c.text']);
    $this->postJson('/admin/settings', ['component' => 'form.teams', 'method' => 'clone', 'arguments' => ['item' => 'a'], 'state' => $state])
        ->assertOk()->assertJsonMissingPath('state');
});

it('inherits collection submission opt-ins through nested items', function (bool $hidden): void {
    $submitted = null;
    $repeater = Repeater::make('teams')->schema([
        TextInput::make('name'),
        Repeater::make('members')->schema([TextInput::make('name')]),
    ]);
    $hidden ? $repeater->hidden()->submittedWhenHidden() : $repeater->disabled()->submittedWhenDisabled();
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['teams' => [['name' => 'Engineering', 'members' => [['name' => 'Ada']]]]])
            ->schema([$repeater])->submitUsing(function (array $data) use (&$submitted): void {
                $submitted = $data;
            }),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => (object) []])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['teams' => [['name' => 'Engineering', 'members' => [['name' => 'Ada']]]]]);
})->with([false, true]);

it('fills descendants only from transformed item sources including collections introduced by defaults', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['teams' => [['members' => [['name' => 'Removed']]]]])->schema([
            TextInput::make('show')->live(),
            Repeater::make('teams')->schema([
                Repeater::make('members')->fillUsing(static fn (): array => [['name' => 'New']])->schema([
                    TextInput::make('name')->fillUsing(static fn (string $state): string => strtoupper($state)),
                ]),
            ]),
            Section::make('Extra')->schema(static fn (Get $get): array => $get('show') === 'yes' ? [
                Repeater::make('extra')->fillUsing(static fn (): array => [['name' => 'Default']])->schema([
                    TextInput::make('name')->fillUsing(static fn (string $state): string => strtoupper($state)),
                ]),
            ] : []),
        ]),
    ])])->register();
    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    expect($response->json('props.page.schema.0.props.state')['teams.0.members.0.name'])->toBe('NEW');
    $response = $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['show'], 'state' => ['teams' => [], 'show' => 'yes']])->assertOk();
    expect($response->json('state')['extra.0.name'])->toBe('DEFAULT');
});

it('rejects singular `relationship()` conditions on collections without evaluating callbacks', function (string $configuration): void {
    $condition = match ($configuration) {
        'callback' => static fn (): never => throw new LogicException('A collection evaluated its condition.'),
        'expression' => Expression::state('keep')->isFilled(),
        default => false,
    };

    expect(fn () => Repeater::make('comments')->relationship(condition: $condition))
        ->toThrow(LogicException::class, 'Only singular relationship layouts support a relationship condition.');
})->with(['fixed', 'callback', 'expression']);

it('checks empty fixed item schemas at startup without running dynamic schemas', function (): void {
    $repeater = Repeater::make('members')->schema([TextInput::make('name'), TextInput::make('name')]);
    expect(fn () => Schema::validate([$repeater]))->toThrow(LogicException::class, 'members.*.name');
    Schema::validate([Repeater::make('members')->schema(static fn (): never => throw new RuntimeException('Startup ran an item callback'))]);
    expect(fn () => Schema::validate([Repeater::make('members')->defaultItems(-1)]))->toThrow(LogicException::class, "needs a defaultItems() count that isn't negative");
    expect(fn () => Schema::validate([Repeater::make('emails')->simple(TextInput::make('email'))->recordIdentity()]))->toThrow(LogicException::class, 'has simple() with relationship() or recordIdentity()');
    Schema::validate([Repeater::make('emails')->simple(TextInput::make('email'))->recordIdentity()->schema([TextInput::make('email')])]);
    Schema::validate([Repeater::make('emails')->simple(TextInput::make('email'))->recordIdentity()->schema(static fn (): never => throw new RuntimeException('Startup ran an item callback'))]);
    Schema::validate([Repeater::make('members')->schema([Section::make('Details')->schema(static fn (): never => throw new RuntimeException('Startup ran a callback'))])]);
});

it('bounds protected default filling across browser input and restoration without multiplying whole-form work', function (): void {
    $fills = 0;
    $resolutions = 0;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('members')->defaultItems(0)->schema([
                Section::make('Details')->schema(function () use (&$resolutions, &$fills): array {
                    $resolutions++;

                    $fill = function (string $state) use (&$fills): string {
                        $fills++;

                        return 'filled:' . $state;
                    };

                    return [
                        TextInput::make('code')->disabled()->default('default')->fillUsing($fill),
                        Repeater::make('parts')->disabled()->submittedWhenDisabled()->fillUsing(static fn (): array => [['name' => 'Server']])->schema([
                            TextInput::make('name')->fillUsing($fill),
                        ]),
                    ];
                }),
            ]),
        ]),
    ])])->register();
    $keys = array_map(static fn (int $index): string => 'item' . $index, range(1, 100));
    $response = $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => ['members' => $keys]])->assertOk();
    expect($fills)->toBeLessThanOrEqual(600);
    expect($resolutions)->toBeLessThanOrEqual(3200);
    expect($response->json('state')['members.item100.code'])->toBe('filled:default');
    expect($response->json('state')['members.item100.parts.0.name'])->toBe('filled:Server');
});

it('fills a simple repeater from an object of values', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')
            ->fillUsing(static fn (): array => ['tags' => (object) ['first' => 'news', 'second' => 'php']])
            ->schema([Repeater::make('tags')->simple(TextInput::make('tag'))]),
    ])])->register();

    expect($this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state'))
        ->toBe(['tags' => ['first', 'second'], 'tags.first.tag' => 'news', 'tags.second.tag' => 'php']);
});

it('prepares item-scoped delete confirmations without submitting or replacing removal behavior', function (): void {
    $submissions = 0;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => [
            'ada' => ['name' => 'Ada'], 'grace' => ['name' => 'Grace'],
        ]])->submitUsing(function () use (&$submissions): void {
            $submissions++;
        })->schema([
            TextInput::make('required')->required(),
            Repeater::make('members')
                ->deleteAction(static fn (Action $action, array $subject): Action => $action
                    ->label('Remove ' . $subject['role'])
                    ->modal(Modal::make()
                        ->alignment(Expression::when(Expression::state('name')->is('Ada'), then: Alignment::Center, otherwise: Alignment::Start))
                        ->heading(static fn (Get $get, Context $context): string => 'Remove ' . $get('name') . ' (' . $context->getItemKey() . ')?')
                        ->description(Expression::when(Expression::state('name')->is('Ada'), then: 'Remove Ada.', otherwise: 'Remove another member.'))
                        ->submitActionLabel('Remove member')
                        ->cancelActionLabel('Keep member')))
                ->schema(Schema::make()->subject(static fn (Context $context): array => [
                    'role' => $context->getItemKey() === 'ada' ? 'lead' : 'member',
                ])->components([TextInput::make('name')])),
        ]),
    ])])->register();

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    $action = 'props.page.schema.0.schema.1.schema.0.schema.0.schema.0';
    $response->assertJsonPath($action . '.props.label', 'Remove lead')
        ->assertJsonPath($action . '.surfaces.modal.props.alignment', 'center')
        ->assertJsonPath($action . '.surfaces.modal.expressions.alignment.if.0.eq.0.state', 'members.ada.name')
        ->assertJsonPath($action . '.surfaces.modal.props.heading', 'Remove Ada (ada)?')
        ->assertJsonPath($action . '.surfaces.modal.props.description', 'Remove Ada.')
        ->assertJsonPath($action . '.surfaces.modal.expressions.description.if.0.eq.0.state', 'members.ada.name')
        ->assertJsonPath($action . '.surfaces.modal.content.schema.0.props.slot', 'footer')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.1.schema.0.schema.0.props.label', 'Remove member')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.1.schema.0.schema.0.surfaces.modal.props.heading', 'Remove Grace (grace)?');

    $this->postJson('/admin/settings', [
        'component' => 'form.members.grace.@deleteButton.button', 'method' => 'action',
        'state' => $response->json('props.page.schema.0.props.state'),
    ])->assertOk()->assertJsonPath('state.members', ['ada'])->assertJsonMissingPath('errors');
    expect($submissions)->toBe(0);
});

it('scopes nested add actions to the collection and delete actions to the inner item', function (): void {
    $label = static fn (Context $context): string => $context->getItemKey() ?? 'Collection';
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => ['ada' => ['tasks' => [
            'first' => ['name' => 'Draft'], 'second' => ['name' => 'Review'],
        ]]]])
            ->schema([Repeater::make('members')->schema([
                Repeater::make('tasks')->schema([TextInput::make('name')])
                    ->addAction(static fn (Action $action, array $state): Action => $action
                        ->label($label)->trigger(static fn (Button $button): Button => $button->badge((string) count($state))))
                    ->deleteAction(static fn (Action $action, array $state, Get $get): Action => $action
                        ->label($label)->trigger(static fn (Trigger $trigger): Trigger => $trigger->tooltip('Remove ' . $get('name') . ' from ' . count($state) . ' tasks'))),
            ])]),
    ])])->register();

    $tasks = 'props.page.schema.0.schema.0.schema.0.schema.0';
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath($tasks . '.schema.0.schema.0.props.label', 'Collection')
        ->assertJsonPath($tasks . '.schema.0.schema.0.props.badge', '2')
        ->assertJsonPath($tasks . '.schema.1.schema.0.schema.0.props.label', 'first')
        ->assertJsonPath($tasks . '.schema.2.schema.0.schema.0.props.tooltip', 'Remove Review from 2 tasks');
});

it('replaces delete button configuration and can remove its confirmation', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => [['name' => 'Ada']]])->schema([
            Repeater::make('members')
                ->deleteAction(static fn (): never => throw new RuntimeException('Replaced callback ran'))
                ->deleteAction(static fn (Action $action): Action => $action
                    ->requiresConfirmation()->requiresConfirmation(false)->label('Remove'))
                ->schema([TextInput::make('name')]),
            Repeater::make('other')->fillUsing(static fn (): array => [['name' => 'Grace']])
                ->deleteAction(static fn (): never => throw new RuntimeException('Cleared callback ran'))
                ->deleteAction(null)->schema([TextInput::make('name')]),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.schema.0.props.label', 'Remove')
        ->assertJsonMissingPath('props.page.schema.0.schema.0.schema.0.schema.0.schema.0.surfaces.modal')
        ->assertJsonMissingPath('props.page.schema.0.schema.1.schema.0.props.deleteButton');
});

it('starts customized item buttons from the built-in icon button look and lets the customization replace it', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => [['name' => 'Ada']]])->schema([
            Repeater::make('members')->cloneable()->reorderableWithButtons()
                ->reorderAction(static fn (Action $action): Action => $action->label('Drag'))
                ->moveUpAction(static fn (Action $action): Action => $action->label('Raise'))
                ->cloneAction(static fn (Action $action): Action => $action->link()->color('primary'))
                ->deleteAction(static fn (Action $action): Action => $action->label('Remove'))
                ->schema([TextInput::make('name')]),
        ]),
    ])])->register();

    $buttons = [];
    $collect = static function (array $node) use (&$collect, &$buttons): void {
        if (preg_match('/@(\w+)Button\.button$/', $node['key'] ?? '', $matches)) {
            $buttons[$matches[1]] = array_intersect_key($node['props'], array_flip(['label', 'color', 'trigger', 'outlined', 'hiddenLabel']));
        }
        array_map($collect, $node['schema'] ?? []);
    };
    $collect($this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0'));

    expect($buttons)->toBe([
        'reorder' => ['label' => 'Drag', 'color' => 'gray', 'trigger' => 'button', 'outlined' => false, 'hiddenLabel' => true],
        'moveUp' => ['label' => 'Raise', 'color' => 'gray', 'trigger' => 'button', 'outlined' => true, 'hiddenLabel' => true],
        'clone' => ['label' => 'Clone', 'color' => 'primary', 'trigger' => 'link'],
        'delete' => ['label' => 'Remove', 'color' => 'danger', 'trigger' => 'button', 'outlined' => true, 'hiddenLabel' => true],
    ]);
});

it('keeps protected repeater slot fields outside the items while the add button reads the collection', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['team' => ['code' => 'Server', 'members' => ['first' => ['name' => 'Ada', '_record' => 17]]]])
            ->schema([Section::make('Team')->statePath('team')->schema([
                Repeater::make('members')->recordIdentity()->schema([TextInput::make('name')])
                    ->belowContent(TextInput::make('code')->disabled())
                    ->hintAction(Action::make('inspect')->action(static fn (Get $get): mixed => $get('code')))
                    ->addAction(static fn (Action $action, Get $get): Action => $action
                        ->label('Add after ' . $get('first.name'))
                        ->trigger(static fn (Button $button): Button => $button->badge(static fn (Get $get): string => $get('first.name')))),
            ])]),
    ])])->register();

    $state = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['label' => 'Add after Ada', 'badge' => 'Ada'])
        ->json('props.page.schema.0.props.state');
    expect($state['team.code'])->toBe('Server');
    $state['team.code'] = 'Edited';
    $this->postJson('/admin/settings', [
        'component' => 'form.members.@hintActions.inspect', 'method' => 'action', 'state' => $state,
    ])->assertOk()->assertJsonPath('result', 'Server');
});

it('rejects slot writes when a pending hook replaces the row identity', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('members')->recordIdentity()->schema([
                TextInput::make('name')->belowContent([
                    TextInput::make('alias')->afterStateUpdated(static fn (Set $set) => $set('_record', 42))
                        ->methods(['copy' => Method::write(static fn (Get $get, Set $set) => $set('name', $get('alias')))]),
                    Action::make('copy')->action(static fn (Get $get, Set $set) => $set('name', $get('alias'))),
                ]),
            ]),
        ]),
    ])])->register();

    foreach (['alias' => 'copy', 'copy' => 'action'] as $component => $method) {
        $this->postJson('/admin/settings', [
            'component' => "form.members.same.name.@belowContent.{$component}", 'method' => $method,
            'state' => ['members' => ['same'], 'members.same._record' => 17, 'members.same.name' => 'Ada', 'members.same.alias' => 'A'],
            'updated' => ['members.same.alias'], 'old' => ['members.same.alias' => ''],
        ])->assertUnprocessable()->assertJsonValidationErrors('arguments');
    }
});

it('rejects removal when a pending hook replaces the confirmed record selector', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('mode')->afterStateUpdated(static fn (Set $set) => $set('members.same._record', 42)),
            Repeater::make('members')->recordIdentity()->schema([TextInput::make('name')]),
        ]),
    ])])->register();

    $state = ['mode' => 'replace', 'members' => ['same'], 'members.same._record' => 17, 'members.same.name' => 'Original'];
    $this->postJson('/admin/settings', [
        'component' => 'form.members', 'method' => 'delete', 'arguments' => ['item' => 'same', 'identity' => 17],
        'state' => $state, 'updated' => ['mode'], 'old' => ['mode' => null],
    ])->assertUnprocessable();

    $this->postJson('/admin/settings', [
        'component' => 'form.members', 'method' => 'delete', 'arguments' => ['item' => 'same', 'identity' => 17], 'state' => $state,
    ])->assertOk()->assertJsonPath('state.members', []);
});

it('rejects missing item arguments on a customized repeater action', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('members')->schema([TextInput::make('name')])->reorderAction(static fn (Action $action): Action => $action->label('Move')),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'form.members.ada.@reorderButton.button', 'method' => 'action',
        'state' => ['members' => ['ada', 'grace'], 'members.ada.name' => 'Ada', 'members.grace.name' => 'Grace'],
    ])->assertUnprocessable()->assertJsonValidationErrors('arguments');
});

it('customizes every repeater button as an addressable schema component', function (string $operation, string $item, array $names): void {
    $repeater = Repeater::make('members')->addBetween()->cloneable()->schema([TextInput::make('name')]);
    $setter = $operation . 'Action';
    $repeater->{$setter}(static function (Action $control) use ($operation): void {
        $control->label('Custom ' . $operation)->modal(Modal::make()->heading('Confirm ' . $operation));
    });
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => ['ada' => ['name' => 'Ada'], 'grace' => ['name' => 'Grace']]])->schema([$repeater]),
    ])])->register();

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['action' => ['method' => 'action', 'writing' => true, 'repeaterOperation' => $operation]])
        ->assertJsonFragment(['heading' => 'Confirm ' . $operation, 'description' => 'Are you sure you would like to do this?', 'submitActionLabel' => 'Confirm', 'cancelActionLabel' => 'Cancel']);
    $state = $response->json('props.page.schema.0.props.state');
    $key = 'form.members.' . ($item !== '' ? $item . '.' : '') . '@' . $operation . 'Button.button';
    $response = $this->postJson('/admin/settings', ['component' => $key, 'method' => 'action', 'state' => $state])->assertOk();
    $state = array_replace($state, $response->json('state'));
    expect(array_map(static fn (string $key): mixed => $state['members.' . $key . '.name'] ?? null, $state['members']))->toBe($names);
})->with([
    'add' => ['add', '', ['Ada', 'Grace', '']],
    'add between' => ['addBetween', 'ada', ['Ada', '', 'Grace']],
    'clone' => ['clone', 'ada', ['Ada', 'Ada', 'Grace']],
    'delete' => ['delete', 'ada', ['Grace']],
    'move up' => ['moveUp', 'grace', ['Grace', 'Ada']],
    'move down' => ['moveDown', 'ada', ['Grace', 'Ada']],
]);

it('omits repeater operations on replacement handlers and buttons with action forms', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('members')->addAction(static fn (Action $action): Action => $action->action(static fn (): bool => false)),
            Repeater::make('guests')->addAction(static fn (Action $action): Action => $action->schema([TextInput::make('reason')])),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.action', ['method' => 'action', 'writing' => true])
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.schema.0.props.action', null)
        ->assertJsonMissingPath('props.page.schema.0.schema.1.schema.0.schema.0.props.repeaterOperation');
});

it('preserves inherited repeater label expressions when customizing its buttons', function (): void {
    $label = Expression::when(Expression::state('mode')->is('short'), then: 'Add', otherwise: 'Add a member');
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['mode' => 'short', 'members' => ['ada' => ['name' => 'Ada'], 'grace' => ['name' => 'Grace']]])->schema([
            TextInput::make('mode'),
            Repeater::make('members')->validationAttribute('participants')->addBetween()->addActionLabel($label)->addBetweenActionLabel($label)
                ->addAction(static fn (Action $action): Action => $action->requiresConfirmation())
                ->addBetweenAction(static fn (Action $action): Action => $action->requiresConfirmation())
                ->schema([TextInput::make('name')]),
        ]),
    ])])->register();

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    $repeater = $response->json('props.page.schema.0.schema.1');
    $add = $repeater['schema'][0]['schema'][0];
    $between = $repeater['schema'][1]['schema'][0]['schema'][0];
    expect($add['props']['label'])->toBe('Add')
        ->and($between['props']['label'])->toBe('Add')
        ->and($add['expressions']['label'])->toBe($repeater['expressions']['addActionLabel'])
        ->and($between['expressions']['label'])->toBe($repeater['expressions']['addBetweenActionLabel']);
});

it('gives components inside items access to their nearest parent repeater and item', function (): void {
    $describe = static fn (Context $context): string => implode('|', [
        $context->getParentRepeater()?->getName() ?? '-',
        $context->getParentRepeaterStatePath() ?? '-',
        $context->getParentRepeaterItemKey() ?? '-',
        $context->getParentRepeaterItemIndex() ?? '-',
    ]);
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['teams' => [['members' => [['name' => 'Ada']]], ['members' => [['name' => 'Grace'], ['name' => 'Alan']]]]])
            ->schema([
                TextInput::make('title')->helperText($describe),
                Repeater::make('teams')->schema([
                    TextInput::make('title')->helperText($describe),
                    Repeater::make('members')->helperText($describe)->schema([
                        Section::make('Member')->schema([
                            TextInput::make('name')->helperText($describe),
                        ]),
                    ]),
                ]),
            ]),
    ])])->register();

    $helperTexts = collect(data_get($this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json(), 'props.page.schema'))
        ->flatten()
        ->filter(static fn (mixed $value): bool => is_string($value) && substr_count($value, '|') === 3)
        ->values()
        ->all();

    expect($helperTexts)->toBe([
        '-|-|-|-',
        'teams|teams|0|0',
        'teams|teams|0|0',
        'members|teams.0.members|0|0',
        'teams|teams|1|1',
        'teams|teams|1|1',
        'members|teams.1.members|0|0',
        'members|teams.1.members|1|1',
    ]);
});

it('renders `extraItemActions()` on each item and runs them with that item\'s state', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => ['ada' => ['name' => 'Ada'], 'grace' => ['name' => 'Grace']]])->schema([
            Repeater::make('members')
                ->extraItemActions([
                    Action::make('shout')
                        ->label(static fn (Get $get): string => 'Shout ' . $get('name'))
                        ->action(static fn (Get $get, Set $set) => $set('name', strtoupper($get('name')))),
                ])
                ->schema([TextInput::make('name')]),
        ]),
    ])])->register();

    $response = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['label' => 'Shout Ada'])
        ->assertJsonFragment(['label' => 'Shout Grace']);
    $state = $response->json('props.page.schema.0.props.state');

    $this->postJson('/admin/settings', [
        'component' => 'form.members.grace.@extraItemActions.shout', 'method' => 'action', 'state' => $state,
    ])->assertOk()->assertJsonPath('state', fn (array $patch): bool => ($patch['members.grace.name'] ?? null) === 'GRACE' && ! array_key_exists('members.ada.name', $patch));
});

it('validates only the action\'s item for `getParentRepeaterItemState()` and skips validation for its snapshot', function (): void {
    $captured = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => ['ada' => ['name' => 'Ada', 'email' => ''], 'grace' => ['name' => 'Grace', 'email' => 'grace@example.com']]])->schema([
            TextInput::make('team')->required(),
            Repeater::make('members')
                ->extraItemActions([
                    Action::make('validated')->action(function (Context $context) use (&$captured): void {
                        $captured[] = $context->getParentRepeaterItemState();
                    }),
                    Action::make('snapshot')->action(function (Context $context) use (&$captured): void {
                        $captured[] = $context->getParentRepeaterItemStateSnapshot();
                    }),
                ])
                ->schema([
                    TextInput::make('name')->stripCharacters('-')->trim()->distinct()->submitUsing(static fn (string $state): string => strtoupper($state)),
                    TextInput::make('email')->required(),
                ]),
        ]),
    ])])->register();

    $state = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    $this->postJson('/admin/settings', [
        'component' => 'form.members.grace.@extraItemActions.validated', 'method' => 'action',
        'state' => [...$state, 'members.ada.name' => ' G-race '],
    ])->assertOk()->assertJsonPath('errors', ['members.grace.name' => 'The name field has a duplicate value.']);

    $call = fn (string $item, string $action) => $this->postJson('/admin/settings', [
        'component' => "form.members.{$item}.@extraItemActions.{$action}", 'method' => 'action', 'state' => $state,
    ]);

    $call('grace', 'validated')->assertOk();
    $call('ada', 'validated')->assertOk()->assertJsonPath('errors', ['members.ada.email' => 'The email field is required.']);
    $call('ada', 'snapshot')->assertOk();

    expect($captured)->toHaveCount(2)
        ->and($captured[0])->toBe(['name' => 'GRACE', 'email' => 'grace@example.com'])
        ->and($captured[1]['name'])->toBe('ADA');
});

it('rejects fixed item counts no repeater satisfies at startup', function (): void {
    $repeater = Repeater::make('members')->minItems(3)->maxItems(2)->schema([TextInput::make('name')]);

    expect(static fn () => Schema::validate([$repeater]))->toThrow(LogicException::class, 'minItems() must not be greater than maxItems()');
});
