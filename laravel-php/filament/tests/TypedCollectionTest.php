<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;

class TypedCollectionField extends Repeater
{
    public function getItemIdentity(): string
    {
        return 'type';
    }

    public function getItemDataPath(): string
    {
        return 'data';
    }
}

it('scopes lazy fields to item data without moving the item, its schema selector or its actions', function (): void {
    $captured = null;
    $submitted = null;
    $body = TypedCollectionField::make('body')
        ->itemLabel(static fn (Get $get): string => $get('type') . ': ' . $get('data.title'))
        ->extraItemActions([
            Action::make('inspect')->action(function (Context $context) use (&$captured): void {
                $captured = [$context->get('type'), $context->getParentRepeaterItemState()];
            }),
        ])
        ->schema(static fn (Get $get): Schema => $get('type') === 'heading'
            ? Schema::make()->lazyLoaded(static fn (Get $get): bool => $get('title') === 'First')->components([
                TextInput::make('title')->required()->distinct(),
                TextInput::make('subtitle')->default(static fn (Get $get): string => $get('../../../prefix') . $get('title')),
            ])
            : Schema::make());
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->fillUsing(static fn (): array => ['body' => [
            'first' => ['type' => 'heading', 'data' => (object) ['title' => 'First', 'extra' => 'ignored']],
            'second' => ['type' => 'heading', 'data' => ['title' => 'Second']],
            'line' => ['type' => 'divider', 'data' => ['extra' => 'ignored']],
        ]])->schema([TextInput::make('prefix')->default('Title: '), $body])
            ->submitUsing(function (array $data) use (&$submitted): void {
                $submitted = $data['body'];
            }),
    ])])->register();

    $form = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    $state = $form['props']['state'];
    $item = $form['schema'][1]['schema'][0];
    expect($item['key'])->toBe('form.body.first')
        ->and($item['props']['label'])->toBe('heading: First')
        ->and($item['lazyLoaded']['fields'])->toBe(['body.first.data.title', 'body.first.data.subtitle'])
        ->and($item['schema'])->toHaveCount(1)
        ->and($item['schema'][0]['type'])->toBe('slot')
        ->and($state)->not->toHaveKey('body.first.data.extra')
        ->and($state['body.first.data.subtitle'])->toBe('Title: First');

    $this->postJson('/admin/edit', ['component' => 'form.body.first', 'form' => 'form', 'method' => 'filament:load', 'state' => $state])
        ->assertOk()->assertJsonPath('result.schema.1.key', 'form.body.first.title')
        ->assertJsonPath('result.schema.1.props.name', 'body.first.data.title');
    $this->postJson('/admin/edit', ['component' => 'form.body.first.@extraItemActions.inspect', 'method' => 'action', 'state' => $state])->assertOk();
    expect($captured)->toBe(['heading', ['title' => 'First', 'subtitle' => 'Title: First']]);

    $submit = fn (array $patch) => $this->postJson('/admin/edit', ['component' => 'form', 'method' => 'submit', 'state' => [...$state, ...$patch]])->assertOk();
    expect($submit(['body.first.data.title' => 'Second'])->json('errors'))->toHaveKeys(['body.first.data.title', 'body.second.data.title']);
    $submit(['body' => ['second', 'line', 'first'], 'body.line.data.forged' => 'ignored', 'body.first.data.extra' => 'ignored'])->assertJsonMissingPath('errors');
    expect($submitted)->toBe([
        ['type' => 'heading', 'data' => ['title' => 'Second', 'subtitle' => 'Title: Second']],
        ['type' => 'divider', 'data' => []],
        ['type' => 'heading', 'data' => ['title' => 'First', 'subtitle' => 'Title: First']],
    ]);
});

it('restores protected fields by item key and matching type, not the first item of the same type', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->fillUsing(static fn (): array => ['body' => [
            'first' => ['type' => 'heading', 'data' => ['code' => 'one']],
            'second' => ['type' => 'heading', 'data' => ['code' => 'two']],
            'changed' => ['type' => 'paragraph', 'data' => ['code' => 'three']],
        ]])->schema([
            TypedCollectionField::make('body')->schema([TextInput::make('code')->disabled()->submittedWhenDisabled()->default('new')]),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data['body'];
        }),
    ])])->register();

    $this->postJson('/admin/edit', ['component' => 'form', 'method' => 'submit', 'state' => [
        'body' => ['second', 'first', 'copy', 'changed'], 'body.first.type' => 'heading', 'body.second.type' => 'heading',
        'body.copy.type' => 'heading', 'body.changed.type' => 'heading', 'body.second.data.code' => 'forged',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect(array_column(array_column($submitted, 'data'), 'code'))->toBe(['two', 'one', 'new', 'new']);
});

it('does not restore undeclared browser fields when a hook replaces an item with another type at the same key', function (): void {
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->subject(User::class)->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            TextInput::make('trigger')->afterStateUpdated(static fn (Set $set) => $set('body.a', ['type' => 'heading', 'data' => []])),
            TypedCollectionField::make('body')->schema(static fn (Get $get): array => $get('type') === 'heading' ? [TextInput::make('title')->default('New')] : []),
        ]),
    ])])->register();

    $state = $this->postJson('/admin/edit', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['trigger'],
        'state' => ['trigger' => 'change', 'body' => ['a'], 'body.a.type' => 'divider', 'body.a.data.title' => 'forged'],
    ])->assertOk()->json('state');
    expect($state['body.a.type'])->toBe('heading')->and($state['body.a.data.title'])->toBe('New');
});

it('clones typed collections with new nested keys and without record selectors', function (bool $typedParent): void {
    $parent = $typedParent ? TypedCollectionField::make('body') : Repeater::make('body');
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([$parent->cloneable()->schema([
            TypedCollectionField::make('children')->schema([
                Repeater::make('links')->recordIdentity()->schema([TextInput::make('url')]),
                Repeater::make('notes')->schema([TextInput::make('text')]),
            ]),
        ])]),
    ])])->register();

    $children = $typedParent ? 'data.children' : 'children';
    $state = $this->postJson('/admin/edit', [
        'component' => 'form.body', 'method' => 'clone', 'arguments' => ['item' => 'source'], 'state' => [
            'body' => ['source'], ...($typedParent ? ['body.source.type' => 'group'] : []),
            "body.source.{$children}" => ['child'], "body.source.{$children}.child.type" => 'content',
            "body.source.{$children}.child.data.links" => ['link'], "body.source.{$children}.child.data.links.link._record" => 17,
            "body.source.{$children}.child.data.links.link.url" => 'example.com', "body.source.{$children}.child.data.notes" => ['note'],
            "body.source.{$children}.child.data.notes.note.text" => 'Hello',
        ],
    ])->assertOk()->json('state');
    $copy = $state['body'][1];
    $child = $state["body.{$copy}.{$children}"][0];
    $path = "body.{$copy}.{$children}.{$child}";
    $link = $state["{$path}.data.links"][0];
    $note = $state["{$path}.data.notes"][0];
    expect($child)->not->toBe('child')->and($link)->not->toBe('link')->and($note)->not->toBe('note')
        ->and($state["body.{$copy}.type"] ?? null)->toBe($typedParent ? 'group' : null)
        ->and($state["{$path}.type"])->toBe('content')
        ->and($state["{$path}.data.links.{$link}._record"])->toBeNull()
        ->and($state["{$path}.data.links.{$link}.url"])->toBe('example.com')
        ->and($state["{$path}.data.notes.{$note}.text"])->toBe('Hello');
})->with([true, false]);

it('rejects non-object item data during fill', function (mixed $data): void {
    $form = Form::make('form')->schema([TypedCollectionField::make('body')->default([['type' => 'heading', 'data' => $data]])]);

    expect(static fn (): array => Schema::render([$form], new Context(Request::create('/'))))->toThrow(LogicException::class, 'must be an object');
})->with([null, 'text', [['list']]]);

it('rejects malformed typed collections before calling a method', function (): void {
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([TypedCollectionField::make('body')->schema([TextInput::make('title')])]),
    ])])->register();

    foreach ([
        ['body' => (object) []], ['body' => [['type' => 'heading']]], ['body' => ['bad.key']], ['body' => ['a', 'a']],
        ['body.a.type' => ['heading']], ['body.a.data' => ['title' => 'raw']], ['body.a' => ['type' => 'heading']],
    ] as $patch) {
        $this->postJson('/admin/edit', ['component' => 'form', 'method' => 'submit', 'state' => $patch + ['body' => ['a'], 'body.a.type' => 'heading']])->assertUnprocessable();
    }
});
