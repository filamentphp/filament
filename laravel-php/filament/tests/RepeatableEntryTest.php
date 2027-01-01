<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Method;
use Filament\Schemas\TableColumn;
use Illuminate\Http\Request;

it('resolves each keyed subject once, keeping slots outside the item layout and private keys off the wire', function (): void {
    $calls = [];
    $entry = RepeatableEntry::make('directory.members')->label(static fn (array $state): string => count($state) . ' people')
        ->grid(['md' => 2, 'xl' => 3])->dense()
        ->belowLabel(static fn (array $subject): string => $subject['name'])
        ->schema(static function (Context $context, stdClass $subject, array $parentSubject) use (&$calls): Schema {
            $calls[] = [$context->getItemKey(), $context->getItemIndex(), $subject->name, $parentSubject['name']];

            return Schema::make()->columns(2)->components([
                TextEntry::make('name')->key('name')->tooltip(static fn (Context $context): string => 'Person ' . ($context->getItemIndex() + 1)),
            ]);
        });
    $members = collect(['private.key' => (object) ['name' => 'Ada', 'secret' => 'Hidden'], '01' => (object) ['name' => 'Grace']]);
    $schema = Schema::make()->inlineLabel()->subject(['name' => 'Office', 'account' => ['directory' => ['members' => $members]]])
        ->components([Section::make()->statePath('account')->schema([$entry])]);
    Schema::validate($schema);
    expect($calls)->toBe([]);

    $node = Schema::render($schema, new Context(Request::create('/')))[0]['schema'][0];
    expect($calls)->toBe([['private.key', 0, 'Ada', 'Office'], ['01', 1, 'Grace', 'Office']])
        ->and($node['props']->label)->toBe('2 people')
        ->and($node['schemaLayout']['columns'])->toBe(['md' => 2, 'xl' => 3])
        ->and($node['schema'])->toHaveCount(3)
        ->and($node['schema'][0]['schema'][0]['props']->content)->toBe('Office')
        ->and($node['schema'][1]['schemaLayout'])->toBe(['columns' => ['lg' => 2], 'gap' => 'compact'])
        ->and($node['schema'][1]['schema'][0]['props']->inlineLabel)->toBeTrue()
        ->and($node['schema'][2]['schema'][0]['props']->tooltip)->toBe('Person 2')
        ->and(json_encode($node))->not->toContain('private.key', 'secret', 'Hidden');

    $entry->state($members->reverse());
    $reordered = Schema::render($schema, new Context(Request::create('/')))[0]['schema'][0];
    expect($reordered['schema'][2]['key'])->toBe($node['schema'][1]['key']);
});

it('uses the default for empty iterables and shares the result across isolated presentation callbacks', function (): void {
    $calls = 0;
    $unused = static fn (): never => throw new RuntimeException('Unexpected setting');
    $entry = RepeatableEntry::make('members')->state($unused)->state(new ArrayIterator([]))
        ->default(static function () use (&$calls): Generator {
            $calls++;
            yield ['name' => 'Ada'];
        })
        ->hiddenLabel($unused)->hiddenLabel(false)->contained($unused)->contained(false)
        ->inlineLabel(Expression::all())->placeholder('Nobody')
        ->table(static fn (): array => [TableColumn::make(static fn (array $state): string => 'Name (' . count($state) . ')')
            ->hiddenHeaderLabel()->wrapHeader()->alignment(Alignment::Center)->width('12rem')])
        ->schema([TextEntry::make('name')->hidden()]);
    $node = Schema::render([$entry], new Context(Request::create('/')))[0];
    expect($calls)->toBe(1)->and($node['props']->contained)->toBeFalse()
        ->and($node['props']->table)->toBe([[
            'label' => 'Name (1)', 'hiddenHeaderLabel' => true, 'wrapHeader' => true, 'alignment' => 'center', 'verticalAlignment' => 'start', 'width' => '12rem',
        ]])->and($node['expressions']->inlineLabel)->toBe(Expression::all()->toArray(''))
        ->and($node['schema'][0]['schema'][0]['hidden'])->toBeTrue();

    $entry->state((static function (): Generator {
        yield 'one' => ['name' => 'Grace'];
    })())->default($unused)->table(null);
    $nodes = Schema::render([$entry, $entry], new Context(Request::create('/')));
    expect($nodes[0]['schema'][0]['key'])->not->toBe($nodes[1]['schema'][0]['key'])
        ->and($nodes[0]['props']->table)->toBeNull();
});

it('previews only declared keyed rows and shown leaves, including after nested deletions', function (): void {
    $form = Form::make('edit')->schema(Schema::make()->fromState()->components([
        RepeatableEntry::make('teams')->schema([
            TextEntry::make('name'), TextEntry::make('secret'), TextEntry::make('other'),
            RepeatableEntry::make('members')->schema([TextEntry::make('name')]),
        ]),
        RepeatableEntry::make('teams')->state([['name' => 'Fixed']])->schema([TextEntry::make('name')]),
        RepeatableEntry::make('hidden')->schema([TextEntry::make('name')]),
        RepeatableEntry::make('unknown')->schema([TextEntry::make('name')]),
        Repeater::make('hidden')->hidden()->schema([TextInput::make('name')]),
        Repeater::make('teams')->schema([
            TextInput::make('name'), TextInput::make('secret')->default('Private')->hidden(static fn (Context $context): bool => $context->getItemKey() === null),
            Repeater::make('members')->schema([TextInput::make('name')]),
        ]),
    ]));
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();

    $this->postJson('/admin/teams', [
        'component' => 'edit.teams.design.members', 'method' => 'delete', 'arguments' => ['item' => 'b'], 'state' => [
            'teams' => ['design'], 'teams.design.name' => 'Design', 'teams.design.secret' => 'Private', 'teams.design.other' => 'Private',
            'teams.design.members' => ['b', 'a'], 'teams.design.members.b.name' => 'Grace', 'teams.design.members.a.name' => 'Ada',
            'unknown' => ['a'], 'unknown.a.name' => 'Private', 'hidden' => ['b'], 'hidden.b.name' => 'Private',
        ],
    ])->assertOk()->assertJsonPath('schema.0.schema.0.schema.0.props.state', 'Design')
        ->assertJsonPath('schema.0.schema.0.schema.1.props.state', null)
        ->assertJsonPath('schema.0.schema.0.schema.2.props.state', null)
        ->assertJsonCount(1, 'schema.0.schema.0.schema.3.schema')
        ->assertJsonPath('schema.0.schema.0.schema.3.schema.0.schema.0.props.state', 'Ada')
        ->assertJsonPath('schema.0.schema.0.schema.3.schema.0.schema.0.expressions.state.entryState.0.state', 'teams.design.members.a.name')
        ->assertJsonPath('schema.1.schema.0.schema.0.props.state', 'Fixed')->assertJsonMissingPath('schema.1.schema.0.schema.0.expressions')
        ->assertJsonMissingPath('schema.2.schema')->assertJsonMissingPath('schema.3.schema')->assertDontSee('Private');
});

it('clears a nested collection preview when its owning item is deleted', function (): void {
    $form = Form::make('edit')->schema([
        Repeater::make('teams')->schema([Repeater::make('members')->schema([TextInput::make('name')])]),
        RepeatableEntry::make('recipients')->state([['name' => 'Alex']])->schema(Schema::make()->fromState()->components([
            RepeatableEntry::make('teams.design.members')->placeholder('Empty')->schema([TextEntry::make('name')]),
        ])),
    ]);
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();

    $this->postJson('/admin/teams', [
        'component' => 'edit.teams', 'method' => 'delete', 'arguments' => ['item' => 'design'], 'state' => [
            'teams' => ['design'], 'teams.design.members' => ['a'], 'teams.design.members.a.name' => 'Ada',
        ],
    ])->assertOk()->assertJsonPath('schema.1.schema.0.schema.0.props.placeholder', 'Empty')->assertJsonMissingPath('schema.1.schema.0.schema.0.schema');
});

it('keeps the subject path when leaving a preview and registers fields in the outer slot only once', function (): void {
    $form = Form::make('edit')->fillUsing(static fn (): array => ['profile' => ['members' => [['name' => 'Ada'], ['name' => 'Grace']]]])
        ->schema(Schema::make()->subject(['city' => 'Outside', 'profile' => ['city' => 'York']])->fromState()->components([
            Section::make()->statePath('profile')->schema([
                Repeater::make('members')->schema([TextInput::make('name')]),
                RepeatableEntry::make('members')->key('preview')->slot('belowLabel', [TextInput::make('note')->default('Draft')])->schema([
                    TextEntry::make('name'),
                    Section::make()->schema(Schema::make()->fromState(false)->components([TextEntry::make('city')])),
                ]),
            ]),
        ]));
    Schema::validate([$form]);
    $node = Schema::render([$form], new Context(Request::create('/')))[0];
    $children = $node['schema'][0]['schema'][1]['schema'];
    expect($children)->toHaveCount(3)
        ->and($node['props']['state']->{'profile.belowLabel.note'})->toBe('Draft')
        ->and($children[0]['schema'][0]['props']->name)->toBe('profile.belowLabel.note')
        ->and($children[1]['schema'][0]['props']->state)->toBe('Ada')
        ->and($children[2]['schema'][1]['schema'][0]['props']->state)->toBe('York');
});

it('does not expand hidden collections or consume a form or parent item budget', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Hidden content evaluated');
    $entry = RepeatableEntry::make('teams')->maxItemsForProcessing(1)->state([['members' => [[], []]]])->schema([
        RepeatableEntry::make('members')->maxItemsForProcessing(2)->schema([Text::make('Member')]),
        RepeatableEntry::make('hidden')->hidden()->state($unused)->maxItemsForProcessing($unused)->schema($unused),
    ]);
    $form = Form::make('edit')->maxItemsForProcessing(0)->schema([$entry]);
    $items = Schema::render([$form], new Context(Request::create('/')))[0]['schema'][0]['schema'][0]['schema'];
    expect($items[0]['schema'])->toHaveCount(2)->and($items[1]['hidden'])->toBeTrue();
});

it('stops oversized iterables before resolving any schemas and without exhausting the source', function (): void {
    $entry = RepeatableEntry::make('members')->state(static function (): Generator {
        yield from array_fill(0, 101, []);

        throw new RuntimeException('Unbounded iteration');
    })->schema(static fn (): never => throw new RuntimeException('Item rendered'));
    Schema::render([$entry], new Context(Request::create('/')));
})->throws(LogicException::class, 'more than 100 items');

it('rejects mismatched table columns in fixed and dynamic item schemas', function (): void {
    $entry = RepeatableEntry::make('members')->state([[]])->table([TableColumn::make('Name')]);
    expect(static fn () => Schema::validate([$entry->schema([])]))->toThrow(LogicException::class, 'one column')
        ->and(static fn (): array => Schema::render([$entry->schema(static fn (): array => [])], new Context(Request::create('/'))))->toThrow(LogicException::class, 'one column');
});

it('checks empty display tables built by a dynamic section after sibling defaults settle', function (): void {
    $mode = TextInput::make('mode')->default('full');
    $form = Form::make('edit')->schema([
        $mode,
        Section::make()->schema(static fn (Get $get): array => [
            RepeatableEntry::make('members')->state([])->table([TableColumn::make('Name'), TableColumn::make('Role')])->schema([
                TextEntry::make('name'),
                ...($get('mode') === 'full' ? [TextEntry::make('role')] : []),
            ]),
        ]),
    ]);
    Schema::validate([$form]);
    $render = static fn (): array => Schema::render([$form], new Context(Request::create('/')));
    expect($render()[0]['schema'][1]['schema'][0]['props']->table)->toHaveCount(2);

    $mode->default('compact');
    expect($render)->toThrow(LogicException::class, 'one column');
});

it('rejects interactive components and persistence mappings even in nested slots and dynamic item schemas', function (string $kind): void {
    $component = match ($kind) {
        'field' => TextInput::make('name'),
        'form' => Form::make('edit'),
        'action' => Action::make('visit')->url('/directory'),
        'group' => ActionGroup::make('tools')->actions([Action::make('visit')->url('/directory')]),
        'surface' => Section::make()->key('details')->surface('help', Modal::make()),
        'relationship' => Section::make()->relationship('profile'),
        'method' => TextEntry::make('name')->key('name')->methods(['read' => Method::make(static fn (): string => 'Ada')]),
    };
    $entry = RepeatableEntry::make('members')->state([[]]);
    expect(static fn () => Schema::validate([$entry->schema([Section::make()->afterHeader([$component])])]))->toThrow(LogicException::class, 'cannot contain')
        ->and(static fn (): array => Schema::render([$entry->schema(static fn (): array => [$component])], new Context(Request::create('/'))))->toThrow(LogicException::class, 'cannot contain');
})->with(['field', 'form', 'action', 'group', 'surface', 'relationship', 'method']);
