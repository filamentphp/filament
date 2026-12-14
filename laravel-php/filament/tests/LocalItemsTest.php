<?php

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
use Filament\Schemas\TableColumn;
use Illuminate\Http\Request;

it('renders one example of each empty nested item and its `fromState()` preview with scoped expressions', function (): void {
    $role = Expression::switch(Expression::state('role'), otherwise: null, cases: [['member', 'Member']]);
    $form = Form::make('edit')->itemLimit(25)->schema([
        Repeater::make('teams')->itemLimit(10)->schema([
            TextInput::make('name')->rules(static fn (): never => throw new RuntimeException('Validated an example row')),
            Repeater::make('members')->itemLimit(20)->table([TableColumn::make('Role')])->schema([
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
    Panel::make('admin')->pages([Page::make('teams')->schema([$form])])->register();
    $node = $this->get('/admin/teams', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    $local = $node['props']['localItems'];
    $members = $local['schema'][0]['schema'][0]['schema'][1];
    $preview = $local['schema'][1]['schema'][0];
    $team = $preview['schema'][0]['schema'];
    $entry = $team[1]['schema'][0]['schema'][0];

    expect($node['props']['state'])->toBe(['teams' => []])
        ->and($node['schema'][1]['schema'][0])->not->toHaveKey('schema')
        ->and($node['schema'][1]['schema'][0]['props'])->not->toHaveKey('itemsFrom')
        ->and($local['limit'])->toBe(25)
        ->and($local['fields'])->toBe(['teams' => ['limit' => 10, 'add' => true], 'teams.__fi__.members' => ['limit' => 20, 'add' => true]])
        ->and($local['state'])->toBe(['teams.__fi__.name' => '', 'teams.__fi__.members' => ['__fi__'], 'teams.__fi__.members.__fi__.role' => 'member'])
        ->and($members['props']['table'][0]['label'])->toBe('Role')
        ->and($members['schema'][0]['schema'][0]['props']['name'])->toBe('teams.__fi__.members.__fi__.role')
        ->and($members['schema'][0]['schema'][0]['expressions'])->toHaveKey('options')
        ->and($preview['props']['itemsFrom'])->toBe('teams')
        ->and($team[0]['expressions']['state']['entryState'][0])->toBe(['state' => 'teams.__fi__.name'])
        ->and($team[1]['props']['itemsFrom'])->toBe('teams.__fi__.members')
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
    Panel::make('admin')->pages([Page::make('teams')->schema([$form])])->register();
    $this->get('/admin/teams', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.localItems.fields.members.add', true);
    expect($changes)->toBe([]);

    $this->postJson('/admin/teams', [
        'component' => 'edit', 'method' => 'submit', 'updated' => ['members'],
        'state' => ['members' => ['new'], 'members.new.name' => 'Ada'],
    ])->assertOk()->assertJsonMissingPath('errors');
    expect($changes)->toBe([['new' => ['name' => 'Ada']]]);
});

it('allows only removal and reordering without evaluating dynamic item defaults', function (): void {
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
        expect(array_keys($local))->toBe(['limit', 'fields'])
            ->and($local['fields']->members)->toBe(['limit' => 100, 'add' => false]);
    }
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

it('uses the smaller form or collection budget for previews and declines bound subjects', function (): void {
    $form = Form::make('edit')->itemLimit(3)->schema(Schema::make()->fromState()->components([
        Repeater::make('members')->itemLimit(5)->simple(TextInput::make('name')),
        $preview = RepeatableEntry::make('members')->itemLimit(2)->schema([TextEntry::make('name')]),
    ]));
    $render = static fn (): array => $form->render(new Context(Request::create('/')), 'edit')['props'];
    expect($render())->not->toHaveKey('localItems');
    $preview->itemLimit(3);
    expect($render())->toHaveKey('localItems');
    $form->subject(['name' => 'Owner']);
    expect($render())->not->toHaveKey('localItems');
});

it('leaves server-dependent or ambiguous forms on the request path without probing empty rows', function (): void {
    $unused = static fn (): never => throw new RuntimeException('An empty item was evaluated');
    $members = Repeater::make('members')->schema([TextInput::make('name')]);
    $preview = static fn (RepeatableEntry $entry): Section => Section::make()->schema(Schema::make()->fromState()->components([$entry]));

    foreach ([
        [Repeater::make('members')->live()],
        [Repeater::make('members')->recordIdentity()],
        [Repeater::make('members')->schema($unused)],
        [Repeater::make('members')->deletable($unused)],
        [Repeater::make('members')->fillUsing(static fn (): array => [])],
        [Repeater::make('members')->schema([Repeater::make('roles')->fillUsing($unused)])],
        [Repeater::make('members')->schema([TextInput::make('__fi__')])],
        [Repeater::make('members')->schema([TextInput::make('name')->label($unused)])],
        [Repeater::make('members')->schema([TextInput::make('name')->disabled($unused)])],
        [Repeater::make('members')->schema([TextInput::make('name')->hidden()->default('Private')])],
        [Repeater::make('members')->schema([Select::make('role')->options($unused)])],
        [Repeater::make('members')->schema([new class('name') extends TextInput {}])],
        [Repeater::make('members')->schema([Repeater::make('roles')->table([TableColumn::make($unused)])->schema([TextInput::make('name')])])],
        [Repeater::make('members')->schema([Section::make()->schema(Schema::make()->subject($unused))])],
        [$members, Repeater::make('members')->key('other')],
        [$members, RepeatableEntry::make('members')],
        [Repeater::make('members')->simple(TextInput::make('name')->default($unused)), $preview(RepeatableEntry::make('members'))],
        [$members, $preview(RepeatableEntry::make('members')->state([]))],
        [$members, $preview(RepeatableEntry::make('other'))],
        [$members, $preview(RepeatableEntry::make('members')->itemLimit(1))],
        [$members, $preview(RepeatableEntry::make('members')->schema([TextEntry::make('name')->state($unused)]))],
    ] as $components) {
        $node = Form::make('edit')->schema($components)->render(new Context(Request::create('/')), 'edit');
        expect($node['props'])->not->toHaveKey('localItems')
            ->and(json_encode($node))->not->toContain('Private');
    }
});
