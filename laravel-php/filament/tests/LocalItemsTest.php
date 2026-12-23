<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\SelectOption;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Slot;
use Filament\Schemas\TableColumn;
use Illuminate\Http\Request;

it('keeps fixed `Flex` alignment shortcuts locally editable and callback conditions server-rendered', function (string $method, string $prop, string $alignment): void {
    foreach ([true, false, static fn (): bool => true, static fn (): bool => false] as $condition) {
        $flex = Flex::make([TextInput::make('name')])->alignEnd()->verticallyAlignEnd()->{$method}($condition);
        $node = Form::make('edit')->schema([
            Repeater::make('members')->schema([$flex]),
        ])->render(new Context(Request::create('/')), 'edit');

        $enabled = $condition instanceof Closure ? $condition() : $condition;

        expect($node['schema'][0]['schema'][0]['schema'][0]['props']->{$prop})->toBe($enabled ? $alignment : 'start')
            ->and($node['props']['localItems']['fields']->members['mode'])->toBe($condition instanceof Closure ? 'existing' : 'create');
    }
})->with([
    ['alignStart', 'alignment', 'start'],
    ['alignCenter', 'alignment', 'center'],
    ['alignEnd', 'alignment', 'end'],
    ['alignBetween', 'alignment', 'between'],
    ['alignJustify', 'alignment', 'justify'],
    ['alignLeft', 'alignment', 'left'],
    ['alignRight', 'alignment', 'right'],
    ['verticallyAlignStart', 'verticalAlignment', 'start'],
    ['verticallyAlignCenter', 'verticalAlignment', 'center'],
    ['verticallyAlignEnd', 'verticalAlignment', 'end'],
]);

it('renders one example of each empty nested item and its `fromState()` preview with scoped expressions', function (): void {
    $role = Expression::switch(Expression::state('role'), otherwise: null, cases: [['member', 'Member']]);
    $form = Form::make('edit')->maxItemsForProcessing(25)->schema([
        Repeater::make('teams')->defaultItems(0)->maxItemsForProcessing(10)->schema([
            TextInput::make('name')->rules(static fn (): never => throw new RuntimeException('Validated an example row')),
            Repeater::make('members')->maxItemsForProcessing(20)->table([TableColumn::make('Role')])->schema([
                Select::make('role')->options(Expression::when(Expression::state('../../name')->isFilled(), then: [], otherwise: [SelectOption::make('member', 'Member')]))->default('member'),
            ]),
        ]),
        Section::make('Directory')->schema(Schema::make()->fromState()->components([
            RepeatableEntry::make('teams')->grid(2)->schema([
                TextEntry::make('name'),
                RepeatableEntry::make('members')->table([TableColumn::make('Role')])->schema([
                    TextEntry::make('role')->state($role),
                ]),
            ]),
        ])),
    ]);
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();
    $node = $this->get('/admin/teams', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    $local = $node['props']['localItems'];
    $members = $local['schema'][0]['schema'][0]['schema'][1];
    $preview = $local['schema'][1]['schema'][0];
    $team = $preview['schema'][0]['schema'];
    $entry = $team[1]['schema'][0]['schema'][0];

    expect($node['props']['state'])->toBe(['teams' => []])
        ->and($node['schema'][1]['schema'][0])->not->toHaveKey('schema')
        ->and($node['schema'][1]['schema'][0])->not->toHaveKey('itemsFrom')
        ->and($local['limit'])->toBe(25)
        ->and($local['fields'])->toBe(['teams' => ['limit' => 10, 'mode' => 'create'], 'teams.__fi__.members' => ['limit' => 20, 'mode' => 'create', 'defaultItems' => 1]])
        ->and($local['state'])->toBe(['teams.__fi__.name' => '', 'teams.__fi__.members' => ['__fi__'], 'teams.__fi__.members.__fi__.role' => 'member'])
        ->and($members['props']['table'][0]['label'])->toBe('Role')
        ->and($members['schema'][0]['schema'][0]['props']['name'])->toBe('teams.__fi__.members.__fi__.role')
        ->and($members['schema'][0]['schema'][0]['expressions'])->toHaveKey('options')
        ->and($preview['itemsFrom'])->toBe('teams')
        ->and($team[0]['expressions']['state']['entryState'][0])->toBe(['state' => 'teams.__fi__.name'])
        ->and($team[1]['itemsFrom'])->toBe('teams.__fi__.members')
        ->and($entry['props']['state'])->toBe('Member')
        ->and($entry['expressions']['state']['entryState'][0])->toBe($role->toArray('teams.__fi__.members.__fi__'));
});

it('allows fixed and expression images in local repeater creation but leaves image callbacks on the server', function (): void {
    Panel::make('admin')->pages([Page::make('images')->content([
        Form::make('edit')->schema([
            Repeater::make('fixed')->defaultItems(0)->schema([Image::make('/office.png', 'Office')]),
            Repeater::make('offices')->defaultItems(0)->schema([
                TextInput::make('title'),
                Image::make('/office.png', 'Office')->imageSize(Expression::when(Expression::state('title')->isFilled(), then: 120, otherwise: 48)),
            ]),
            Repeater::make('server')->defaultItems(0)->schema([
                Image::make(static fn (): never => throw new RuntimeException('Template URL callback ran'), 'Office'),
            ]),
        ]),
    ])])->register();

    $this->get('/admin/images', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.localItems.fields.fixed.mode', 'create')
        ->assertJsonPath('props.page.schema.0.props.localItems.fields.offices.mode', 'create')
        ->assertJsonPath('props.page.schema.0.props.localItems.fields.server.mode', 'existing')
        ->assertJsonPath('props.page.schema.0.props.localItems.schema.1.schema.0.schema.1.props.imageHeight', 48)
        ->assertJsonPath('props.page.schema.0.props.localItems.schema.1.schema.0.schema.1.expressions.imageWidth.if.0.filled.state', 'offices.__fi__.title');
});

it('fills checkbox values from database flags and uses unchecked defaults for new local items', function (): void {
    $form = Form::make('edit')
        ->fillUsing(static fn (): array => ['members' => [['active' => 1], ['active' => '1'], ['active' => '0']]])
        ->schema([Repeater::make('members')->schema([Checkbox::make('active')])]);

    $props = $form->render(new Context(Request::create('/')), 'edit')['props'];

    expect($props['state']->{'members.0.active'})->toBeTrue()
        ->and($props['state']->{'members.1.active'})->toBeTrue()
        ->and($props['state']->{'members.2.active'})->toBeFalse()
        ->and($props['localItems']['fields']->members['mode'])->toBe('create')
        ->and($props['localItems']['state']->{'members.__fi__.active'})->toBeFalse();
});

it('includes live ancestors and descendants in mixed limits and uses browser defaults instead of loaded values', function (): void {
    $fills = 0;
    $form = Form::make('edit')->fillUsing(static function () use (&$fills): array {
        $fills++;

        return ['owner' => 'Alice', 'groups' => [['numbers' => [123]]]];
    })->schema([
        TextInput::make('owner'),
        Repeater::make('groups')->defaultItems(0)->live()->schema([
            Repeater::make('numbers')->defaultItems(0)->simple(TextInput::make('value')->integer()->default('42')),
        ]),
        Section::make('Details')->statePath('details')->schema([
            Repeater::make('teams')->defaultItems(0)->schema([
                Repeater::make('roles')->defaultItems(0)->live()->simple(Select::make('role')->options([SelectOption::make('5', 'Lead')])->multiple()->default([5])),
            ]),
        ]),
    ]);
    $props = $form->render(new Context(Request::create('/')), 'edit')['props'];
    $local = $props['localItems'];

    expect($fills)->toBe(1)
        ->and($props['state']->{'groups.0.numbers.0.value'})->toBe(123)
        ->and($local['limit'])->toBe(500)
        ->and(array_keys((array) $local['fields']))->toBe(['groups', 'groups.__fi__.numbers', 'details.teams', 'details.teams.__fi__.roles'])
        ->and((array) $local['state'])->toBe([
            'groups.__fi__.numbers' => ['__fi__'], 'groups.__fi__.numbers.__fi__.value' => 42,
            'details.teams.__fi__.roles' => ['__fi__'], 'details.teams.__fi__.roles.__fi__.role' => ['5'],
        ])
        ->and(json_encode($local))->not->toContain('Alice', '123');
});

it('counts `belowContent()` collections beside their owner when adding rows with nested defaults', function (bool $collection): void {
    $owner = $collection ? Repeater::make('owner')->defaultItems(0) : TextInput::make('owner');
    $form = Form::make('edit')->maxItemsForProcessing(2)->schema([
        $owner->belowContent(Repeater::make('references')->schema([TextInput::make('code')])),
        Repeater::make('orders')->defaultItems(0)->schema([Repeater::make('lines')]),
    ]);
    $props = $form->render(new Context(Request::create('/')), 'edit')['props'];
    $local = $props['localItems'];

    expect($props['state']->references)->toBe(['0'])
        ->and($local['limit'])->toBe(2)
        ->and($local['fields']->references['limit'])->toBe(100)
        ->and($local['fields']->orders['mode'])->toBe('create')
        ->and($local['fields']->{'orders.__fi__.lines'}['defaultItems'])->toBe(1);
})->with([false, true]);

it('leaves edits to the server when a custom item slot adds a collection outside the declared schema', function (): void {
    $groups = new class('groups') extends Repeater
    {
        public function getItemSlots(string $item, int $index): array
        {
            return [app(Slot::class, ['name' => 'details', 'owner' => $this])->statePath('')->schema([Repeater::make('references')])];
        }
    };
    $form = Form::make('edit')->maxItemsForProcessing(2)->schema([
        $groups,
        Repeater::make('orders')->defaultItems(0),
    ]);
    $props = $form->render(new Context(Request::create('/')), 'edit')['props'];

    expect($props['state']->{'groups.0.references'})->toBe(['0'])
        ->and($props)->not->toHaveKey('localItems');
});

it('defers `afterStateUpdated()` until the browser sends the changed collection', function (): void {
    $changes = [];
    $form = Form::make('edit')->schema([
        Repeater::make('members')->defaultItems(0)->afterStateUpdated(static function (array $state) use (&$changes): void {
            $changes[] = $state;
        })->simple(TextInput::make('name')),
    ]);
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();
    $this->get('/admin/teams', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.localItems.fields.members.mode', 'create');
    expect($changes)->toBe([]);

    $this->postJson('/admin/teams', [
        'component' => 'edit', 'method' => 'submit', 'updated' => ['members'],
        'state' => ['members' => ['new'], 'members.new.name' => 'Ada'],
    ])->assertOk()->assertJsonMissingPath('errors');
    expect($changes)->toBe([['new' => ['name' => 'Ada']]]);
});

it('prepares local items when opening an action form on a `POST` request', function (): void {
    Panel::make('admin')->pages([Page::make('teams')->content([
        Action::make('invite')->schema([Repeater::make('members')->defaultItems(0)->simple(TextInput::make('email'))])->action(static fn (array $data): array => $data),
    ])])->register();

    $this->postJson('/admin/teams', [
        'component' => 'invite', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ])->assertOk()->assertJsonPath('result.schema.0.props.localItems.fields.members.mode', 'create');
});

it('keeps the positions of unrelated fields and content without rendering them twice', function (): void {
    $calls = 0;
    $label = static function () use (&$calls): string {
        $calls++;

        return 'Not in the example';
    };
    $form = Form::make('edit')->schema([
        TextInput::make('owner')->disabled()->label($label)->default('Ada'),
        new class('other') extends TextInput
        {
            private int $calls = 0;

            public function getType(): string
            {
                if (++$this->calls > 1) {
                    throw new RuntimeException('Rendered a custom component twice');
                }

                return 'custom-field';
            }
        },
        UnorderedList::make()->schema([Text::make($label)]),
        $layout = Section::make(static function () use (&$calls): string {
            $calls++;

            return 'Teams';
        })->afterHeader([Text::make($label)])->key('panel')->statePath('details')->schema(Schema::make()->fromState()->components([
            Text::make($label),
            Select::make('role')->options(static fn (): array => []),
            Repeater::make('teams')->defaultItems(0)->simple(TextInput::make('name')),
            RepeatableEntry::make('teams')->schema([TextEntry::make('/owner')]),
        ])),
    ]);
    $node = $form->render(new Context(Request::create('/')), 'edit');
    $local = $node['props']['localItems'];
    $section = $local['schema'][3]['schema'];

    expect($calls)->toBe(5)
        ->and($layout->getSchema()->getComponents())->toHaveCount(4)
        ->and($layout->getSlots())->toHaveCount(1)
        ->and($node['schema'][3]['schema'][1]['props']->content)->toBe('Not in the example')
        ->and($local['schema'][3]['props'])->toEqual($node['schema'][3]['props'])
        ->and(json_encode($local))->not->toContain('Not in the example', 'Ada')
        ->and($section[3]['key'])->toBe('edit.panel.teams')
        ->and($section[3]['props']->name)->toBe('details.teams')
        ->and($section[4]['itemsFrom'])->toBe('details.teams')
        ->and($section[4]['schema'][0]['schema'][0]['expressions']->state['entryState'][0])->toBe(['state' => 'owner']);

    foreach ([$local['schema'][0], $local['schema'][1], $local['schema'][2], $section[0], $section[1], $section[2]] as $index => $placeholder) {
        $type = ['text-input', 'custom-field', 'unordered-list', 'slot', 'text', 'select'][$index];
        expect($placeholder)->toEqual(['type' => $type, 'hidden' => true, 'props' => (object) []]);
    }
});

it('keeps a template for duplication without evaluating dynamic item defaults', function (): void {
    $unused = static fn (): never => throw new RuntimeException('An empty item was filled');

    foreach ([
        TextInput::make('name')->default($unused),
        TextInput::make('name')->fillUsing($unused),
        Select::make('role')->default($unused),
        Select::make('roles')->multiple()->default(['lead'])->fillUsing($unused),
        TextInput::make('name')->default(Expression::when(Expression::all(), 'A', 'B')),
    ] as $field) {
        $form = Form::make('edit')->schema([Repeater::make('members')->defaultItems(0)->schema([$field])]);
        $local = $form->render(new Context(Request::create('/')), 'edit')['props']['localItems'];
        expect((array) $local['state'])->toBe([])
            ->and($local['schema'][0]['schema'][0]['schema'][0]['props']->name)->toBe('members.__fi__.' . $field->getName())
            ->and($local['fields']->members)->toBe(['limit' => 100, 'mode' => 'copy']);
    }
});

it('starts nested collections of new items with their fixed `defaultItems()` and leaves a dynamic count to the server', function (): void {
    $fields = static function (int | Closure $count): object {
        $form = Form::make('edit')->schema([Repeater::make('teams')->defaultItems(0)->schema([
            Repeater::make('members')->defaultItems($count)->schema([TextInput::make('name')]),
        ])]);

        return $form->render(new Context(Request::create('/')), 'edit')['props']['localItems']['fields'];
    };

    expect($fields(2))->toEqual((object) ['teams' => ['limit' => 100, 'mode' => 'create'], 'teams.__fi__.members' => ['limit' => 100, 'mode' => 'create', 'defaultItems' => 2]])
        ->and($fields(0))->toEqual((object) ['teams' => ['limit' => 100, 'mode' => 'create'], 'teams.__fi__.members' => ['limit' => 100, 'mode' => 'create']])
        ->and($fields(static fn (): int => 2))->toEqual((object) ['teams' => ['limit' => 100, 'mode' => 'existing'], 'teams.__fi__.members' => ['limit' => 100, 'mode' => 'existing']]);
});

it('limits server defaults to the collection that creates the field and keeps its preview', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Filled a template');
    $form = Form::make('edit')->schema(Schema::make()->fromState()->components([
        Repeater::make('teams')->defaultItems(0)->schema([
            Repeater::make('members')->defaultItems(0)->schema([Section::make()->schema([TextInput::make('name')->default($unused)])]),
            TextInput::make('title')->default('New'),
        ]),
        RepeatableEntry::make('teams')->schema([RepeatableEntry::make('members')->schema([TextEntry::make('name')])]),
        Repeater::make('departments')->defaultItems(0)->schema([TextInput::make('title')->fillUsing($unused), Repeater::make('roles')->defaultItems(0)]),
        Repeater::make('groups')->defaultItems(0)->live(),
    ]));
    $local = $form->render(new Context(Request::create('/')), 'edit')['props']['localItems'];
    expect(array_column((array) $local['fields'], 'mode'))->toBe(['create', 'copy', 'copy', 'create', 'create'])
        ->and((array) $local['state'])->toBe(['teams.__fi__.members' => ['__fi__'], 'teams.__fi__.title' => 'New', 'departments.__fi__.roles' => ['__fi__']])
        ->and($local['schema'][1]['schema'][0]['schema'][0]['itemsFrom'])->toBe('teams.__fi__.members');
});

it('keeps independent branches editable without probing unsupported rows or their permissions', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Probed an unsupported row');
    $form = Form::make('edit')->schema([
        Repeater::make('members')->defaultItems(0)->recordIdentity(),
        Repeater::make('teams')->defaultItems(0)->deletable($unused),
        Repeater::make('offices')->defaultItems(0)->reorderable(static fn (): bool => true),
        Repeater::make('reviews')->defaultItems(0)->schema([Select::make('user')->searchable()->options(static fn (?string $search): never => $unused())->getOptionLabelsUsing($unused)]),
        Repeater::make('roles')->defaultItems(0)->schema([new class('name') extends TextInput {}]),
        Repeater::make('cities')->defaultItems(0)->schema([TextInput::make('name')->label($unused), Select::make('country')->options($unused)]),
        Repeater::make('groups')->defaultItems(0)->schema([Repeater::make('tags')->defaultItems(0)->table([TableColumn::make($unused)])->schema([TextInput::make('name')])]),
        Repeater::make('departments')->defaultItems(0)->schema([Repeater::make('roles')->defaultItems(0)->fillUsing($unused)]),
        Repeater::make('products')->defaultItems(0)->fillUsing(static fn (): array => []),
        Repeater::make('addresses')->defaultItems(0)->simple(TextInput::make('line1')),
    ]);
    $local = $form->render(new Context(Request::create('/')), 'edit')['props']['localItems'];
    $existing = ['limit' => 100, 'mode' => 'existing'];
    $server = ['limit' => 100, 'mode' => 'server'];
    expect((array) $local['fields'])->toBe([
        'members' => $existing, 'teams' => $server, 'offices' => $server,
        'reviews' => $existing, 'roles' => $existing, 'cities' => $existing, 'groups' => $existing, 'groups.__fi__.tags' => $existing,
        'departments' => $existing, 'departments.__fi__.roles' => $existing, 'products' => $existing,
        'addresses' => ['limit' => 100, 'mode' => 'create'],
    ])->and((array) $local['state'])->toBe(['addresses.__fi__.line1' => ''])
        ->and(array_column($local['schema'], 'hidden'))->toBe(array_fill(0, 9, true))
        ->and($local['schema'][9]['props']->name)->toBe('addresses');
});

it('counts protected rows and customized controls without rendering example items', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Probed a protected row');
    $form = Form::make('edit')->schema([
        Repeater::make('members')->defaultItems(0)->schema([TextInput::make('name')->hidden()->default('Private')]),
        Repeater::make('teams')->defaultItems(0)->schema([TextInput::make('name')->disabled($unused)]),
        Repeater::make('tasks')->defaultItems(0)->moveDownAction($unused),
        Repeater::make('reviews')->defaultItems(0)->schema([Action::make('approve')->label($unused)]),
        Repeater::make('projects')->defaultItems(0)->deletable($unused)->reorderable(static fn (): bool => false),
        Repeater::make('comments')->defaultItems(0)->recordIdentity(),
    ]);
    $node = $form->render(new Context(Request::create('/')), 'edit');
    $local = $node['props']['localItems'];
    expect(array_keys($local))->toBe(['limit', 'fields'])
        ->and(array_slice((array) $local['fields'], 0, 5))->toBe(array_fill_keys(['members', 'teams', 'tasks', 'reviews', 'projects'], ['limit' => 100, 'mode' => 'server']))
        ->and($local['fields']->comments)->toBe(['limit' => 100, 'mode' => 'existing'])
        ->and(json_encode($node))->not->toContain('Private');
});

it('skips an invalid synthetic row but reports errors when a real row renders', function (): void {
    $form = Form::make('edit')->schema([
        Repeater::make('teams')->defaultItems(0)->schema([
            Repeater::make('members')->defaultItems(0)->table([TableColumn::make('Name')])->schema([]),
        ]),
    ]);
    $render = static fn (): array => $form->render(new Context(Request::create('/')), 'edit');
    expect($render()['props'])->not->toHaveKey('localItems');

    $form->fillUsing(static fn (): array => ['teams' => [[]]]);
    expect($render)->toThrow(LogicException::class, 'one column');
});

it('uses the smaller form or collection budget for previews and never copies a bound subject', function (): void {
    $form = Form::make('edit')->maxItemsForProcessing(3)->schema(Schema::make()->fromState()->components([
        Repeater::make('members')->defaultItems(0)->maxItemsForProcessing(5)->simple(TextInput::make('name')),
        $preview = RepeatableEntry::make('members')->maxItemsForProcessing(2)->schema([TextEntry::make('name')]),
    ]));
    $render = static fn (): array => $form->render(new Context(Request::create('/')), 'edit')['props'];
    expect($render())->not->toHaveKey('localItems');
    $preview->maxItemsForProcessing(3);
    expect($render())->toHaveKey('localItems');
    $calls = 0;
    $form->subject(static function () use (&$calls): array {
        $calls++;

        return ['name' => 'Owner'];
    });
    $local = $render()['localItems'];
    expect($calls)->toBe(1)->and(json_encode($local))->not->toContain('Owner');
});

it('leaves server-dependent or ambiguous forms on the request path without probing empty rows', function (): void {
    $unused = static fn (): never => throw new RuntimeException('An empty item was evaluated');
    $members = Repeater::make('members')->defaultItems(0)->schema([TextInput::make('name')]);
    $preview = static fn (RepeatableEntry $entry): Section => Section::make()->schema(Schema::make()->fromState()->components([$entry]));
    $optimistic = new class('name') extends TextInput
    {
        public function supportsLocalItems(bool $fromState): bool
        {
            return true;
        }
    };

    foreach ([
        [Repeater::make('members')->defaultItems(0)->schema([$optimistic->label($unused)])],
        [Repeater::make('members')->defaultItems(0)->schema($unused)],
        [Repeater::make('members')->defaultItems(0)->addable(static fn (): bool => true)],
        [Repeater::make('members')->defaultItems(0)->addBetween(static fn (): bool => true)],
        [Repeater::make('members')->defaultItems(0)->cloneable($unused)],
        [Repeater::make('members')->defaultItems(0)->schema([Repeater::make('teams')->defaultItems(0)->deletable($unused)])],
        [Repeater::make('members')->defaultItems(0)->moveUpAction($unused)],
        [Repeater::make('members')->defaultItems(0)->schema([TextInput::make('__fi__')])],
        [Repeater::make('members')->defaultItems(0)->schema([Section::make()->schema(Schema::make()->subject($unused))])],
        [$members, Repeater::make('other')->defaultItems(0)->hidden()],
        [$members, Repeater::make('other')->defaultItems(0)->schema([Section::make()->afterHeader($unused)])],
        [$members, TextInput::make('members.abc.email')],
        [$members, Repeater::make('members')->defaultItems(0)->key('other')],
        [$members, RepeatableEntry::make('members')],
        [Repeater::make('members')->defaultItems(0)->recordIdentity(), $preview(RepeatableEntry::make('members'))],
        [$members, Repeater::make('other')->defaultItems(0)->recordIdentity()->schema([$preview(RepeatableEntry::make('/members'))])],
        [$members, $preview(RepeatableEntry::make('members')->state([]))],
        [$members, $preview(RepeatableEntry::make('other'))],
        [$members, $preview(RepeatableEntry::make('members')->maxItemsForProcessing(1))],
        [$members, $preview(RepeatableEntry::make('members')->schema([TextEntry::make('name')->state($unused)]))],
    ] as $components) {
        $node = Form::make('edit')->schema($components)->render(new Context(Request::create('/')), 'edit');
        expect($node['props'])->not->toHaveKey('localItems')
            ->and(json_encode($node))->not->toContain('Private');
    }
});
