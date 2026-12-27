<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;
use Illuminate\Support\Fluent;

it('fills rows from PHP maps, objects and collections', function (mixed $state, array $rows): void {
    // Encoding compares the objects' contents without loosening types.
    expect(json_encode(KeyValue::make('meta')->fillValue(new Context(Request::create('/')), $state)))->toBe(json_encode($rows));
})->with([
    'integer keys' => [[7 => 'A', 9 => 'B'], [['key' => '7', 'value' => 'A'], ['key' => '9', 'value' => 'B']]],
    'decoded JSON object resembling rows' => [json_decode('{"0":{"key":"sku","value":"ABC"}}'), [['key' => '0', 'value' => json_decode('{"key":"sku","value":"ABC"}')]]],
    'collection of fluent rows' => [collect([new Fluent(['key' => 'a', 'value' => 1])]), [['key' => 'a', 'value' => 1]]],
    'list of lists' => [[['a', 'b']], [['key' => '0', 'value' => ['a', 'b']]]],
    'nothing' => [null, [[]]],
]);

it('sets rows from PHP values in a hook', function (mixed $state, array $rows): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('source')->afterStateUpdated(static fn (Context $context) => $context->set('meta', $state)),
            KeyValue::make('meta'),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['source'],
        'state' => ['source' => 'a', 'meta' => ['x'], 'meta.x.key' => 'x', 'meta.x.value' => 'X'],
    ])->assertOk()->assertJsonPath('state', $rows);
})->with([
    'collection' => [collect(['a' => 'A']), ['meta' => ['0'], 'meta.0.key' => 'a', 'meta.0.value' => 'A']],
    'collection of text' => [collect(['A']), ['meta' => ['0'], 'meta.0.key' => '0', 'meta.0.value' => 'A']],
    'array object of rows' => [new ArrayObject([['key' => 'a', 'value' => 'A']]), ['meta' => ['0'], 'meta.0.key' => 'a', 'meta.0.value' => 'A']],
    'unsupported list value' => [['tags' => ['a', 'b']], ['meta' => ['0'], 'meta.0.key' => 'tags', 'meta.0.value' => ['a', 'b']]],
]);

it('reads a map in callbacks and the submitted list in the submit handler', function (): void {
    $read = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')
            ->schema([
                TextInput::make('source'),
                KeyValue::make('meta')
                    ->submitAsList()
                    ->addAction(static function (array $state) use (&$read): void {
                        // The form also resolves its initial values, which are blank here.
                        $read['button'] = $state ?: $read['button'] ?? [];
                    }),
            ])
            ->afterStateUpdated(static function (Get $get) use (&$read): void {
                $read['hook'] = $get('meta');
            })
            ->submitUsing(static function (Get $get) use (&$read): void {
                $read['submit'] = $get('meta');
            }),
    ])])->register();
    $state = ['source' => 'a', 'meta' => ['x', 'y'], 'meta.x.key' => 'a', 'meta.x.value' => 'A', 'meta.y.key' => '', 'meta.y.value' => ''];

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['source'], 'state' => $state])->assertOk();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk();

    expect($read)->toEqual(['button' => ['a' => 'A'], 'hook' => ['a' => 'A'], 'submit' => [['key' => 'a', 'value' => 'A']]]);
});

it('only converts what callbacks read at its own path', function (array $components, array $state, mixed $expected): void {
    $read = 'unread';
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('source')->afterStateUpdated(static function (Get $get) use (&$read): void {
                $read = $get('meta');
            }),
            ...$components,
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['source'], 'state' => ['source' => 'a', ...$state],
    ])->assertOk();

    expect($read)->toBe($expected);
})->with([
    'a nested form with the same name' => [
        fn (): array => [TextInput::make('meta'), Section::make('More')->schema([Form::make('nested')->schema([KeyValue::make('meta')])])],
        ['meta' => null],
        null,
    ],
    'a repeater sharing the path' => [
        fn (): array => [KeyValue::make('meta')->hidden(), Repeater::make('meta')->key('named')->schema([TextInput::make('name')])],
        ['meta' => ['x'], 'meta.x.name' => 'N'],
        ['x' => ['key' => '', 'value' => null, 'name' => 'N']],
    ],
]);

it('rejects state that is not a map or a list of rows', function (): void {
    KeyValue::make('meta')->fillValue(new Context(Request::create('/')), '{"a":1}');
})->throws(LogicException::class, 'requires a map of keys to values or a list of rows');

it('rejects `relationship()`', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([KeyValue::make('meta')->relationship('meta')]),
    ])])->register();
})->throws(LogicException::class, "doesn't support relationship()");

it('customizes its buttons like other actions', function (string $operation, string $item, array $arguments, array $keys): void {
    $field = KeyValue::make('meta')->reorderable();
    $field->{$operation . 'Action'}(static function (Action $action) use ($operation): void {
        $action->modal(Modal::make()->heading('Confirm ' . $operation));
    });
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['meta' => ['a' => 'A', 'b' => 'B']])->schema([$field]),
    ])])->register();

    $state = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['heading' => 'Confirm ' . $operation])
        ->json('props.page.schema.0.props.state');
    $response = $this->postJson('/admin/settings', [
        'component' => 'form.meta.' . $item . '@' . $operation . 'Button.button', 'method' => 'action', 'state' => $state, 'arguments' => (object) $arguments,
    ])->assertOk();
    $state = array_replace($state, $response->json('state'));

    expect(array_map(static fn (string $row): string => $state['meta.' . $row . '.key'], $state['meta']))->toBe($keys);
})->with([
    'add' => ['add', '', [], ['a', 'b', '']],
    'delete' => ['delete', '0.', [], ['b']],
    'reorder' => ['reorder', '0.', ['items' => ['1', '0']], ['b', 'a']],
]);
