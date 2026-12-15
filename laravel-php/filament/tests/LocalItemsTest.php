<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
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
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\TableColumn;
use Illuminate\Http\Request;

it('renders one example of each empty nested item and its `fromState()` preview with scoped expressions', function (): void {
    $role = Expression::switch(Expression::state('role'), otherwise: null, cases: [['member', 'Member']]);
    $form = Form::make('edit')->maxItemsForProcessing(25)->schema([
        Repeater::make('teams')->maxItemsForProcessing(10)->schema([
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
        ->and($local['fields'])->toBe(['teams' => ['limit' => 10, 'mode' => 'create'], 'teams.__fi__.members' => ['limit' => 20, 'mode' => 'create']])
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

it('includes live ancestors and descendants in mixed limits and uses browser defaults instead of loaded values', function (): void {
    $fills = 0;
    $form = Form::make('edit')->fillUsing(static function () use (&$fills): array {
        $fills++;

        return ['owner' => 'Alice', 'groups' => [['numbers' => [123]]]];
    })->schema([
        TextInput::make('owner'),
        Repeater::make('groups')->live()->schema([
            Repeater::make('numbers')->simple(TextInput::make('value')->integer()->default('42')),
        ]),
        Section::make('Details')->statePath('details')->schema([
            Repeater::make('teams')->schema([
                Repeater::make('roles')->live()->simple(Select::make('role')->options([SelectOption::make('5', 'Lead')])->multiple()->default([5])),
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

it('defers `afterStateUpdated()` until the browser sends the changed collection', function (): void {
    $changes = [];
    $form = Form::make('edit')->schema([
        Repeater::make('members')->afterStateUpdated(static function (array $state) use (&$changes): void {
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
        Action::make('invite')->schema([Repeater::make('members')->simple(TextInput::make('email'))])->action(static fn (array $data): array => $data),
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
            Repeater::make('teams')->simple(TextInput::make('name')),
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
        $form = Form::make('edit')->schema([Repeater::make('members')->schema([$field])]);
        $local = $form->render(new Context(Request::create('/')), 'edit')['props']['localItems'];
        expect((array) $local['state'])->toBe([])
            ->and($local['schema'][0]['schema'][0]['schema'][0]['props']->name)->toBe('members.__fi__.' . $field->getName())
            ->and($local['fields']->members)->toBe(['limit' => 100, 'mode' => 'copy']);
    }
});

it('limits server defaults to the collection that creates the field and keeps its preview', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Filled a template');
    $form = Form::make('edit')->schema(Schema::make()->fromState()->components([
        Repeater::make('teams')->schema([
            Repeater::make('members')->schema([Section::make()->schema([TextInput::make('name')->default($unused)])]),
            TextInput::make('title')->default('New'),
        ]),
        RepeatableEntry::make('teams')->schema([RepeatableEntry::make('members')->schema([TextEntry::make('name')])]),
        Repeater::make('departments')->schema([TextInput::make('title')->fillUsing($unused), Repeater::make('roles')]),
        Repeater::make('groups')->live(),
    ]));
    $local = $form->render(new Context(Request::create('/')), 'edit')['props']['localItems'];
    expect(array_column((array) $local['fields'], 'mode'))->toBe(['create', 'copy', 'copy', 'create', 'create'])
        ->and((array) $local['state'])->toBe(['teams.__fi__.members' => ['__fi__'], 'teams.__fi__.title' => 'New', 'departments.__fi__.roles' => ['__fi__']])
        ->and($local['schema'][1]['schema'][0]['schema'][0]['itemsFrom'])->toBe('teams.__fi__.members');
});

it('keeps independent branches editable without probing unsupported rows or their permissions', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Probed an unsupported row');
    $form = Form::make('edit')->schema([
        Repeater::make('members')->recordIdentity(),
        Repeater::make('teams')->deletable($unused),
        Repeater::make('offices')->reorderable(static fn (): bool => true),
        Repeater::make('reviews')->schema([Select::make('user')->getSearchResultsUsing($unused)->getOptionLabelsUsing($unused)]),
        Repeater::make('roles')->schema([new class('name') extends TextInput {}]),
        Repeater::make('cities')->schema([TextInput::make('name')->label($unused), Select::make('country')->options($unused)]),
        Repeater::make('groups')->schema([Repeater::make('tags')->table([TableColumn::make($unused)])->schema([TextInput::make('name')])]),
        Repeater::make('departments')->schema([Repeater::make('roles')->fillUsing($unused)]),
        Repeater::make('products')->fillUsing(static fn (): array => []),
        Repeater::make('addresses')->simple(TextInput::make('line1')),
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
        Repeater::make('members')->schema([TextInput::make('name')->hidden()->default('Private')]),
        Repeater::make('teams')->schema([TextInput::make('name')->disabled($unused)]),
        Repeater::make('tasks')->modifyMoveDownActionUsing($unused),
        Repeater::make('reviews')->schema([Action::make('approve')->label($unused)]),
        Repeater::make('projects')->deletable($unused)->reorderable(static fn (): bool => false),
        Repeater::make('comments')->recordIdentity(),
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
        Repeater::make('teams')->schema([
            Repeater::make('members')->table([TableColumn::make('Name')])->schema([]),
        ]),
    ]);
    $render = static fn (): array => $form->render(new Context(Request::create('/')), 'edit');
    expect($render()['props'])->not->toHaveKey('localItems');

    $form->fillUsing(static fn (): array => ['teams' => [[]]]);
    expect($render)->toThrow(LogicException::class, 'one column');
});

it('uses the smaller form or collection budget for previews and never copies a bound subject', function (): void {
    $form = Form::make('edit')->maxItemsForProcessing(3)->schema(Schema::make()->fromState()->components([
        Repeater::make('members')->maxItemsForProcessing(5)->simple(TextInput::make('name')),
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
    $members = Repeater::make('members')->schema([TextInput::make('name')]);
    $preview = static fn (RepeatableEntry $entry): Section => Section::make()->schema(Schema::make()->fromState()->components([$entry]));
    $optimistic = new class('name') extends TextInput
    {
        public function supportsLocalItems(bool $fromState): bool
        {
            return true;
        }
    };

    foreach ([
        [Repeater::make('members')->schema([$optimistic->label($unused)])],
        [Repeater::make('members')->schema($unused)],
        [Repeater::make('members')->addable(static fn (): bool => true)],
        [Repeater::make('members')->addBetween(static fn (): bool => true)],
        [Repeater::make('members')->duplicable($unused)],
        [Repeater::make('members')->schema([Repeater::make('teams')->deletable($unused)])],
        [Repeater::make('members')->modifyMoveUpActionUsing($unused)],
        [Repeater::make('members')->schema([TextInput::make('__fi__')])],
        [Repeater::make('members')->schema([Section::make()->schema(Schema::make()->subject($unused))])],
        [$members, Repeater::make('other')->hidden()],
        [$members, Repeater::make('other')->schema([Section::make()->afterHeader($unused)])],
        [$members, TextInput::make('members.abc.email')],
        [$members, Repeater::make('members')->key('other')],
        [$members, RepeatableEntry::make('members')],
        [Repeater::make('members')->recordIdentity(), $preview(RepeatableEntry::make('members'))],
        [$members, Repeater::make('other')->recordIdentity()->schema([$preview(RepeatableEntry::make('/members'))])],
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
