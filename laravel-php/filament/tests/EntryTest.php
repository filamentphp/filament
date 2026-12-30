<?php

use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormState;
use Filament\Infolists\Components\ColorEntry;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Method;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;

it('only accepts custom slot positions on custom entries', function (): void {
    $fields = [TextInput::make('note')->required()];

    expect(static fn () => TextEntry::make('name')->slot('header', $fields))->toThrow(LogicException::class, 'Unsupported slot')
        ->and(static fn () => RepeatableEntry::make('teams')->slot('prefixActions', $fields))->toThrow(LogicException::class, 'Unsupported slot');

    $entry = new class('score') extends Entry
    {
        public function getType(): string
        {
            return 'score';
        }
    };

    expect($entry->slot('header', $fields)->getSlots()[0]->getSchema()->getComponents())->toBe($fields);
});

it('keeps each color paired with its related record when skipping blank and duplicate colors', function (): void {
    $brand = new class extends Model
    {
        protected $casts = ['theme' => 'array'];
    };
    $brand->setRelation('variants', collect([
        (clone $brand)->forceFill(['name' => 'Light', 'theme' => ['swatch' => '#fff']]),
        (clone $brand)->forceFill(['name' => 'Unset', 'theme' => null]),
        (clone $brand)->forceFill(['name' => 'Duplicate', 'theme' => ['swatch' => '#fff']]),
        (clone $brand)->forceFill(['name' => 'Dark', 'theme' => ['swatch' => '#111']]),
    ]));
    $brand->setRelation('primary', $brand->variants->last());
    $entry = ColorEntry::make('variants.theme.swatch')->subject($brand)->distinctList()
        ->tooltip(static fn (Model $relatedRecord): string => $relatedRecord->name)
        ->copyable(static fn (Model $relatedRecord): bool => $relatedRecord->name === 'Dark')
        ->copyableState(static fn (string $state, Model $relatedRecord): string => "{$relatedRecord->name}: {$state}")
        ->copyMessage(static fn (Model $relatedRecord): string => "Copied {$relatedRecord->name}");
    $primary = ColorEntry::make('primary.theme.swatch')->subject($brand)
        ->tooltip(static fn (Model $relatedRecord): string => $relatedRecord->name);

    $nodes = Schema::render([$entry, $primary], new Context(Request::create('/')));
    expect($nodes[0]['props']->items)->toBe([
        ['state' => '#fff', 'tooltip' => 'Light'],
        ['state' => '#111', 'tooltip' => 'Dark', 'copyable' => true, 'copyMessage' => 'Copied Dark', 'copyableState' => 'Dark: #111'],
    ])->and($nodes[1]['props']->state)->toBe('#111')
        ->and($nodes[1]['props']->tooltip)->toBe('Dark');
});

it('uses the default color wrapping when `wrap()` returns `null`', function (): void {
    $context = new Context(Request::create('/'));
    $entry = ColorEntry::make('palette')->state(['#fff', '#111']);

    expect($entry->wrap(static fn (): ?bool => null)->getProps($context)['wrap'])->toBeTrue()
        ->and($entry->wrap(static fn (): bool => false)->getProps($context)['wrap'])->toBeFalse();
});

it('uses each repeated model’s boolean cast and leaves untyped values alone', function (): void {
    $member = new class extends Model
    {
        protected $casts = ['active' => 'boolean'];
    };
    $member->active = 0;
    $member->name = 'Ada';
    $members = RepeatableEntry::make('members')->schema([
        IconEntry::make('active')->tooltip(static fn (bool $state, Model $subject, array $parentSubject): string => $parentSubject['name'] . ': ' . $subject->name . ($state ? ' active' : ' inactive')),
        IconEntry::make('active')->boolean(false),
    ]);
    $schema = Schema::make()->subject(['name' => 'Design', 'members' => [$member]])->components([
        $members,
        IconEntry::make('active')->state(false),
    ]);
    $nodes = Schema::render($schema, new Context(Request::create('/')));
    $entries = $nodes[0]['schema'][0]['schema'];

    expect($entries[0]['props']->state)->toBeFalse()
        ->and($entries[0]['props']->boolean)->toBeTrue()
        ->and($entries[0]['props']->tooltip)->toBe('Design: Ada inactive')
        ->and($entries[1]['props']->boolean)->toBeFalse()
        ->and($nodes[1]['props']->boolean)->toBeFalse();
});

it('replaces both boolean settings together and evaluates only the selected fallbacks', function (): void {
    $unused = static fn (): never => throw new RuntimeException('Unused fallback');
    $entry = IconEntry::make('active')->state('0')
        ->true($unused, $unused)
        ->false($unused, $unused)
        ->boolean(false)
        ->false(color: 'warning');
    $context = new Context(Request::create('/'));

    expect($entry->getProps($context))->toMatchArray(['boolean' => true, 'falseIcon' => null, 'falseColor' => 'warning']);

    $entry->state(true)->icon('heroicon-star')->color('primary');
    expect($entry->getProps($context))->toMatchArray(['icon' => 'heroicon-star', 'color' => 'primary']);
});

it('normalizes `false` in icon entry expressions without hiding the boolean fallback', function (): void {
    $context = new Context(Request::create('/'));
    $active = Expression::state('active')->is(true);
    IconEntry::make('paid')->state(false)
        ->icon(Expression::when($active, then: false, otherwise: 'heroicon-star'))
        ->color(Expression::when($active, then: false, otherwise: 'info'))
        ->falseIcon(Expression::when($active, then: false, otherwise: 'heroicon-clock'))
        ->getProps($context);

    $expressions = $context->getExpressions();
    expect($expressions['icon']['if'][1])->toBe(['value' => null])
        ->and($expressions['color']['if'][1])->toBe(['value' => null])
        ->and($expressions['falseIcon']['if'][1])->toBe(['value' => false]);
});

it('rejects invalid icon entry colors in inactive expression branches', function (string $setting): void {
    IconEntry::make('paid')->state($setting !== 'falseColor')
        ->{$setting}(Expression::when(Expression::all(), then: 'info', otherwise: 'not valid'))
        ->getProps(new Context(Request::create('/')));
})->with(['color', 'trueColor', 'falseColor'])->throws(LogicException::class, 'Unsupported icon entry color');

it('resolves the value and its default once and injects the result into isolated presentation callbacks', function (): void {
    $context = new Context(Request::create('/'), new FormState(['currency' => 'USD']));
    $values = $defaults = 0;
    $entry = TextEntry::make('price')
        ->state(static function (Context $context) use (&$values): null {
            $values++;
            $context->set('currency', 'EUR');

            return null;
        })
        ->default(static function (Context $context) use (&$defaults): float {
            $defaults++;
            expect($context->get('currency'))->toBe('USD');

            return 4.5;
        })
        ->label(static fn (float $state, Entry $component): string => $component->getName() . ': ' . $state)
        ->tooltip(static fn (Context $context, float $state): string => $state . ' ' . $context->getString('currency'))
        ->inlineLabel(static fn (float $state): bool => $state > 0)
        ->alignment(static fn (float $state): Alignment => $state > 0 ? Alignment::End : Alignment::Start);

    expect($entry->getProps($context))->toMatchArray([
        'label' => 'price: 4.5', 'state' => 4.5, 'tooltip' => '4.5 USD', 'inlineLabel' => true, 'alignment' => 'end',
    ])->and($values)->toBe(1)->and($defaults)->toBe(1);
});

it('replaces settings without running earlier callbacks and preserves surrounding whitespace', function (): void {
    $replaced = static fn (): never => throw new RuntimeException('Replaced setting evaluated');
    $entry = TextEntry::make('contact.displayName')->state($replaced)->state('  Ada  ')
        ->default($replaced)->label($replaced)->label("\u{00A0}")
        ->placeholder($replaced)->placeholder('')->tooltip($replaced)->tooltip(null)->url($replaced)->url('')
        ->hiddenLabel($replaced)->hiddenLabel(false)->inlineLabel()->inlineLabel(false)
        ->alignment($replaced)->alignment(Alignment::Center)->openUrlInNewTab()->openUrlInNewTab(false);

    expect($entry->getProps(new Context(Request::create('/'))))->toBe([
        'label' => 'Display name', 'state' => '  Ada  ', 'placeholder' => null, 'hiddenLabel' => false,
        'inlineLabel' => false, 'alignment' => 'center', 'tooltip' => null, 'url' => null, 'openUrlInNewTab' => false,
    ]);
});

it('treats blank input and blank defaults as absent without dropping zero or false', function (): void {
    $context = new Context(Request::create('/'));
    $entry = TextEntry::make('profile.name')->state(static fn (): string => "\t\u{0085}\u{3000}")->placeholder('Unknown');
    expect($entry->default(static fn (): string => "\u{00A0}")->getProps($context))
        ->toMatchArray(['label' => 'Name', 'state' => null, 'placeholder' => 'Unknown']);

    foreach ([0, '0', false] as $state) {
        expect($entry->default($state)->getState($context))->toBe($state);
    }
});

it('rejects blank entry names and path segments', function (string $path): void {
    expect(static fn () => TextEntry::make($path))->toThrow(LogicException::class, 'blank segments');
})->with(['', "\u{2003}", '.name', 'name.', 'profile..name', "profile.\t.name"]);

it('rejects entry names that generate blank labels at construction', function (string $name): void {
    TextEntry::make($name);
})->with(['___', 'profile.---'])->throws(LogicException::class, 'nonblank label');

it('uses canonical indices for lists but keeps numeric-looking map keys literal', function (): void {
    $context = new Context(Request::create('/'));
    $list = Schema::make()->subject(['first', 'second']);
    expect(Schema::render($list->components([TextEntry::make('1')]), $context)[0]['props']->state)->toBe('second');

    foreach (['01', '+1', '-0', '-1', '18446744073709551616', '{first}'] as $key) {
        $entry = TextEntry::make($key);
        expect(Schema::render($list->components([$entry]), $context)[0]['props']->state)->toBeNull()
            ->and(Schema::render(Schema::make()->subject([$key => 'literal'])->components([$entry]), $context)[0]['props']->state)->toBe('literal');
    }
});

it('reads public properties on an `ArrayAccess` subject only when the offset is absent', function (): void {
    $subject = new class(['name' => 'Offset']) extends ArrayObject
    {
        public string $name = 'Property';

        public array $profile = ['name' => 'Ada'];
    };
    $nodes = Schema::render([
        TextEntry::make('profile.name')->subject($subject),
        TextEntry::make('name')->subject($subject),
    ], new Context(Request::create('/')));

    expect($nodes[0]['props']->state)->toBe('Ada')
        ->and($nodes[1]['props']->state)->toBe('Offset');
});

it('scopes value, default and presentation expressions to the same state container', function (): void {
    $context = new Context(Request::create('/'), new FormState(['address' => ['city' => 'York']]), 'address');
    $inYork = Expression::state('city')->is('York');
    $entry = TextEntry::make('local_plan')
        ->state(Expression::when($inYork, then: null, otherwise: 9007199254740993))
        ->default(Expression::when($inYork, then: 'Standard', otherwise: 'Other'))
        ->label(Expression::when($inYork, then: '', otherwise: 'Plan'))
        ->placeholder(Expression::when($inYork, then: '', otherwise: 'None'))
        ->hiddenLabel($inYork)->inlineLabel($inYork->not())
        ->alignment(Expression::when($inYork, then: Alignment::End, otherwise: Alignment::Start))
        ->tooltip(Expression::when($inYork, then: 'Local', otherwise: null))
        ->url(Expression::when($inYork, then: '/plans', otherwise: null))->openUrlInNewTab($inYork);

    expect($entry->getProps($context))->toBe([
        'label' => 'Local plan', 'state' => 'Standard', 'placeholder' => null, 'hiddenLabel' => true,
        'inlineLabel' => false, 'alignment' => 'end', 'tooltip' => 'Local', 'url' => '/plans', 'openUrlInNewTab' => true,
    ])->and($context->getExpressions())->toHaveKeys(['label', 'placeholder', 'hiddenLabel', 'inlineLabel', 'alignment', 'tooltip', 'url', 'openUrlInNewTab'])
        ->toHaveCount(9)
        ->and($context->getExpressions()['state'])->toBe(['entryState' => [
            ['if' => [$inYork->toArray('address'), ['value' => null], ['value' => '9007199254740993']]],
            ['if' => [$inYork->toArray('address'), ['value' => 'Standard'], ['value' => 'Other']]],
        ]])
        ->and($context->getExpressions()['hiddenLabel'])->toBe(['eq' => [['state' => 'address.city'], ['value' => 'York']]]);
});

it('only sends an expression default for a blank server value and never evaluates the source twice', function (): void {
    $calls = 0;
    $context = new Context(Request::create('/'));
    $fallback = Expression::switch(Expression::state('city'), otherwise: false, cases: [['', 9007199254740993], ['York', '  ']]);
    $entry = TextEntry::make('plan')->state(static function () use (&$calls): ?string {
        return ++$calls === 1 ? null : 'Original';
    })->default($fallback);

    expect($entry->getProps($context)['state'])->toBeFalse()
        ->and($context->getExpressions()['state'])->toBe(['entryState' => [
            ['value' => null],
            ['switch' => ['state' => 'city'], 'cases' => [['', ['value' => '9007199254740993']], ['York', ['value' => null]]], 'otherwise' => ['value' => false]],
        ]])
        ->and($entry->getProps($context)['state'])->toBe('Original')
        ->and($context->getExpressions())->toBe([])
        ->and($calls)->toBe(2);
});

it('keeps a value expression on the server when its default needs a callback', function (): void {
    $context = new Context(Request::create('/'));
    $entry = TextEntry::make('plan')->state(Expression::when(Expression::all(), then: 0, otherwise: null))
        ->default(static fn (): never => throw new RuntimeException('Unused default'));

    expect($entry->getProps($context)['state'])->toBe(0)
        ->and($context->getExpressions())->toBe([]);
});

it('respects an overridden `getState()` in the renderer and presentation callbacks', function (): void {
    $context = new Context(Request::create('/'));
    $entry = new class('contact') extends TextEntry
    {
        public function getState(Context $context): string
        {
            return 'Redacted';
        }
    };
    $entry->state(Expression::when(Expression::all(), then: 'Private', otherwise: null))
        ->tooltip(static fn (string $state): string => $state);

    expect($entry->getProps($context))->toMatchArray(['state' => 'Redacted', 'tooltip' => 'Redacted'])
        ->and($context->getExpressions())->toBe([]);
});

it('rejects a non-scalar result before sending an unselected expression branch', function (): void {
    TextEntry::make('plan')->state(Expression::when(Expression::all(), then: 'Basic', otherwise: ['private']))
        ->getProps(new Context(Request::create('/')));
})->throws(LogicException::class, 'An entry value must be a string, finite number, boolean or null.');

it('inherits a layout subject and keeps named children and methods on the entry', function (): void {
    Panel::make('admin')->pages([Page::make('account')->content([
        Section::make('Account')->subject((object) ['profile' => ['name' => 'Ada'], 'secret' => 'Private'])->schema([
            TextEntry::make('profile.name')->key('contact')
                ->schema([Text::make('Verified')])
                ->slot('afterContent', static fn (Entry $component): array => [Text::make($component->getName())])
                ->methods(['preview' => Method::make(static fn (stdClass $subject): string => $subject->profile['name'])]),
            TextEntry::make('profile.name')->state(null)->placeholder('No name')
                ->tooltip(static fn (?string $state): ?string => $state),
        ]),
    ])])->register();

    $this->get('/admin/account', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.state', 'Ada')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.content', 'profile.name')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.content', 'Verified')
        ->assertJsonPath('props.page.schema.0.schema.1.props.state', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.tooltip', null)
        ->assertDontSee('Private');
    $this->postJson('/admin/account', ['component' => 'contact', 'method' => 'preview'])->assertOk()->assertJsonPath('result', 'Ada');
});

it('reads the current projection in visibility, slot, body and sibling callbacks without binding another subject', function (): void {
    $name = TextEntry::make('name')->default('Unassigned');
    $schema = Schema::make()->subject((object) ['profile' => ['name' => 'Ada']])->components([
        Section::make('User')->statePath('profile')->schema([
            $name->visible(static fn (Context $context, Entry $component): bool => $component->getState($context) === 'Ada')
                ->slot('beforeContent', static fn (Entry $component, Context $context): array => [Text::make('For ' . $component->getState($context))])
                ->schema(static fn (Context $context): array => [Text::make('By ' . $name->getState($context))]),
            Text::make(static fn (Context $context): string => 'Owner: ' . $name->getState($context))
                ->subject(['name' => 'Grace']),
            TextEntry::make('name')->hidden()->state(static fn (): never => throw new RuntimeException('Hidden value evaluated')),
        ]),
    ]);

    $children = Schema::render($schema, new Context(Request::create('/')))[0]['schema'];
    expect($children[0]['props']->state)->toBe('Ada')
        ->and($children[0]['schema'][0]['schema'][0]['props']->content)->toBe('For Ada')
        ->and($children[0]['schema'][1]['props']->content)->toBe('By Ada')
        ->and($children[1]['props']->content)->toBe('Owner: Grace')
        ->and($children[2]['hidden'])->toBeTrue();
});

it('isolates dynamic body and slot schemas and resets the prefix for a new subject', function (): void {
    $name = TextEntry::make('name')->inlineLabel(false)->inlineLabel(null);
    $schema = Schema::make()->subject(static fn (): never => throw new RuntimeException('Replaced subject'))->subject(['account' => [
        'footer' => ['name' => 'Owner'], 'afterHeader' => ['name' => 'Contact'],
    ]])->inlineLabel()->components([
        Section::make('Account')->statePath('account')->schema([
            Section::make('Details')
                ->afterHeader(static fn (): Schema => Schema::make()->components([$name]))
                ->footer([$name])
                ->schema(static fn (): Schema => Schema::make()->subject(['name' => 'New root'])->inlineLabel(false)->components([$name])),
        ]),
        Section::make('Missing')->subject((object) ['name' => 'Private'])
            ->schema(Schema::make()->subject([])->components([$name])),
        TextEntry::make('account.footer.name'),
    ]);

    $nodes = Schema::render($schema, new Context(Request::create('/')));
    $details = $nodes[0]['schema'][0]['schema'];
    expect($details[0]['schema'][0]['props']->state)->toBe('Contact')
        ->and($details[1]['schema'][0]['props']->state)->toBe('Owner')
        ->and($details[1]['schema'][0]['props']->inlineLabel)->toBeTrue()
        ->and($details[2]['props']->state)->toBe('New root')
        ->and($details[2]['props']->inlineLabel)->toBeFalse()
        ->and($nodes[1]['schema'][0]['props']->state)->toBeNull()
        ->and($nodes[2]['props']->state)->toBe('Owner');
});

it('clears inherited entry settings when rendering a standalone form from a scoped context', function (): void {
    $context = Schema::make()->subject(['name' => 'Outside'])->inlineLabel()->scopeContext(new Context(Request::create('/')), '', '');
    $name = TextEntry::make('name');
    $nodes = Schema::render([Form::make('edit')->schema([$name]), $name], $context);

    expect($nodes[0]['schema'][0]['props']->state)->toBeNull()
        ->and($nodes[0]['schema'][0]['props']->inlineLabel)->toBeFalse()
        ->and($nodes[1]['props']->state)->toBe('Outside')
        ->and($nodes[1]['props']->inlineLabel)->toBeTrue();
});

it('previews shown fields without changing the schema subject or field paths', function (bool $previewFirst): void {
    $name = TextEntry::make('name');
    $subject = ['name' => 'Root', 'profile' => ['name' => 'Original', 'secret' => 'Private subject']];
    $schema = $previewFirst ? Schema::make()->fromState()->subject($subject) : Schema::make()->subject($subject)->fromState();
    $form = Form::make('edit')
        ->fillUsing(static fn (): array => ['profile' => ['name' => 'Draft', 'secret' => 'Private state']])
        ->schema($schema->inlineLabel()->components([
            Section::make('Edit')->statePath('profile')->schema([
                TextInput::make('name'), TextInput::make('secret')->hidden(static fn (): bool => true),
            ]),
            Section::make('Preview')->statePath('profile')->schema([
                $name,
                TextEntry::make('secret')->default('Withheld'),
                TextEntry::make('name')->default(static fn (): never => throw new RuntimeException('Unused default')),
                TextEntry::make('name')->state(null)->default('Override'),
            ]),
            Section::make('Override')->statePath('profile')->schema(Schema::make()->subject(['name' => 'Fixed'])->components([$name])),
            Section::make('Subject')->statePath('profile')->schema(Schema::make()->fromState(false)->components([$name])),
        ]));

    $node = Schema::render([$form], new Context(Request::create('/')))[0];
    $preview = $node['schema'][1]['schema'];
    expect((array) $node['props']['state'])->toBe(['profile.name' => 'Draft'])
        ->and($preview[0]['props']->state)->toBe('Draft')
        ->and($preview[0]['expressions']->state)->toBe(['entryState' => [['state' => 'profile.name'], ['value' => null]]])
        ->and($preview[1]['props']->state)->toBe('Withheld')
        ->and($preview[2]['props']->state)->toBe('Draft')
        ->and($preview[2])->not->toHaveKey('expressions')
        ->and($preview[3]['props']->state)->toBe('Override')
        ->and($preview[3])->not->toHaveKey('expressions')
        ->and($node['schema'][2]['schema'][0]['props']->state)->toBe('Fixed')
        ->and($node['schema'][3]['schema'][0]['props']->state)->toBe('Original')
        ->and($node['schema'][3]['schema'][0]['props']->inlineLabel)->toBeTrue();
})->with([true, false]);

it('excludes withheld item selectors and undeclared item data from entry expressions', function (): void {
    $form = Form::make('edit')->fillUsing(static fn (): array => [
        'notes' => [['_record' => 7, 'owner' => 'Private']],
        'hidden' => [['_record' => 8]],
    ])->schema([
        Repeater::make('notes')->recordIdentity()->schema([TextInput::make('body')]),
        Repeater::make('hidden')->recordIdentity()->hidden()->schema([TextInput::make('body')]),
        TextEntry::make('owner')->state(Expression::state('notes.0.owner')->isFilled()),
        TextEntry::make('selector')->state(Expression::state('hidden.0._record')->isFilled()),
    ]);

    $nodes = Schema::render([$form], new Context(Request::create('/')))[0]['schema'];
    expect($nodes[2]['props']->state)->toBeFalse()
        ->and($nodes[3]['props']->state)->toBeFalse();
});

it('reads custom item identities as literal keys in browser state and entry expressions', function (): void {
    $tasks = new class('tasks') extends Repeater
    {
        public function getItemIdentity(): string
        {
            return '@odata.id';
        }
    };
    $form = Form::make('edit')->fillUsing(static fn (): array => ['tasks' => [['@odata.id' => 'Tasks(7)']]])
        ->schema([$tasks->schema([TextEntry::make('saved')->state(Expression::state('@odata.id')->is('Tasks(7)'))])]);

    $node = Schema::render([$form], new Context(Request::create('/')))[0];
    expect($node['props']['state']->{'tasks.0.@odata.id'})->toBe('Tasks(7)')
        ->and($node['schema'][0]['schema'][0]['schema'][0]['props']->state)->toBeTrue();
});

it('does not read raw or partially resolved fields while building schemas or deciding visibility', function (): void {
    $city = TextEntry::make('city');
    $secret = TextEntry::make('secret');
    $fallback = TextEntry::make('city')->default(Expression::when(Expression::state('secret')->isFilled(), 'Known', 'Missing'));
    $flag = TextEntry::make('flag')->state(Expression::state('secret')->isFilled());
    $details = static fn (Context $context): array => [Text::make($city->getState($context) ?? 'Pending')];
    $form = Form::make('edit')->fillUsing(static fn (): array => ['city' => 'Bath', 'secret' => 'Private'])
        ->schema(Schema::make()->fromState()->components([
            Section::make('Before')->schema($details),
            TextInput::make('city'),
            TextInput::make('secret')->hidden(),
            Section::make('After')->schema($details),
            TextInput::make('district')->visible(static fn (Context $context): bool => $secret->getState($context) !== null),
            $city,
            TextInput::make('region')->visible(static fn (Context $context): bool => $fallback->getState($context) === 'Known'),
            Section::make('Location')->schema(Schema::make()->fromState(false)->components([
                TextInput::make('country')->visible(static fn (Context $context): bool => $flag->getState($context)),
                $flag,
            ])),
        ]));

    $nodes = Schema::render([$form], new Context(Request::create('/')))[0]['schema'];
    expect($nodes[0]['schema'][0]['props']->content)->toBe('Pending')
        ->and($nodes[3]['schema'][0]['props']->content)->toBe('Pending')
        ->and($nodes[4]['hidden'] ?? false)->toBeTrue()
        ->and($nodes[5]['props']->state)->toBe('Bath')
        ->and($nodes[6]['props']->name)->toBe('region')
        ->and($nodes[7]['schema'][0]['props']->name)->toBe('country')
        ->and($nodes[7]['schema'][1]['props']->state)->toBeFalse();

    $submitted = null;
    $form->submitUsing(static function (array $data) use (&$submitted): void {
        $submitted = $data;
    });
    Panel::make('admin')->pages([Page::make('account')->content([$form])])->register();
    $this->postJson('/admin/account', ['component' => 'edit', 'method' => 'submit', 'state' => [
        'city' => 'York', 'region' => 'Yorkshire', 'district' => 'Unused', 'country' => 'England',
    ]])->assertOk();
    expect($submitted)->toBe(['city' => 'York', 'region' => 'Yorkshire', 'country' => 'England']);
});

it('starts independent form scopes and keeps item paths separate from state, method keys and partial renders', function (): void {
    $name = TextEntry::make('name')->key('summary')->methods([
        'read' => Method::make(static fn (Context $context, Entry $component): string => $component->getState($context)),
    ]);
    $items = Repeater::make('rows')->schema(static fn (Context $context, array $subject): Schema => Schema::make()
        ->subject($subject['contacts'][$context->getItemIndex()])->components([
            TextInput::make('name')->live()->partiallyRenderComponentsAfterStateUpdated(['summary', 'preview']), $name,
            Section::make('Draft')->schema(Schema::make()->fromState()->components([TextEntry::make('name')->key('preview')])),
        ]));
    Panel::make('admin')->pages([Page::make('account')->content(Schema::make()->subject(['name' => 'Private page'])->components([
        Section::make('Outer')->schema(Schema::make()->inlineLabel()->subject(['name' => 'Private section'])->components([
            Form::make('independent')->schema([$name]),
            Form::make('edit')->schema(Schema::make()->subject(['contacts' => [['name' => 'Ada'], ['name' => 'Grace']]])->components([$items])),
        ])),
    ]))])->register();

    $this->get('/admin/account', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.state', null)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.inlineLabel', false)
        ->assertDontSee('Private');

    $state = ['rows' => ['a', 'b'], 'rows.a.name' => 'Edited', 'rows.b.name' => 'Draft'];
    $this->postJson('/admin/account', ['component' => 'edit.rows.a.summary', 'method' => 'read', 'state' => $state])
        ->assertOk()->assertJsonPath('result', 'Ada');
    $response = $this->postJson('/admin/account', ['component' => 'edit', 'method' => 'afterStateUpdated', 'updated' => ['rows.b.name'], 'state' => $state])
        ->assertOk()->assertJsonMissingPath('schema');
    expect($response->json('nodes')['edit.rows.b.summary']['props']['state'])->toBe('Grace')
        ->and($response->json('nodes')['edit.rows.b.preview']['props']['state'])->toBe('Draft')
        ->and($response->json('nodes')['edit.rows.b.preview']['expressions']['state'])->toBe(['entryState' => [['state' => 'rows.b.name'], ['value' => null]]]);
});

it('exposes item selectors to the item subject resolver without changing descendant visibility', function (): void {
    $item = Schema::make()->subject(static fn (Context $context): array => [
        'name' => $context->getItemKey() . ':' . $context->getItemIndex(),
    ])->components([
        Section::make('Details')
            ->hidden(static fn (Context $context): bool => $context->getItemKey() !== null)
            ->afterHeader(static fn (Context $context): array => $context->getItemKey() === null ? [Text::make('Header')] : [])
            ->schema(static fn (Context $context): array => $context->getItemIndex() === null ? [TextEntry::make('name')] : []),
    ]);
    $form = Form::make('edit')->fillUsing(static fn (): array => ['rows' => ['a' => [], 'b' => []]])
        ->schema([Repeater::make('rows')->schema($item)]);

    $items = Schema::render([$form], new Context(Request::create('/')))[0]['schema'][0]['schema'];
    expect($items[0]['schema'][0]['schema'][0]['schema'][0]['props']->content)->toBe('Header')
        ->and($items[0]['schema'][0]['schema'][1]['props']->state)->toBe('a:0')
        ->and($items[1]['schema'][0]['schema'][1]['props']->state)->toBe('b:1');
});

it('uses each item schema for `deletable()` and `cloneable()` when rendering and checking methods', function (): void {
    $locked = TextEntry::make('locked');
    $rows = Repeater::make('rows')
        ->deletable(static fn (Context $context): bool => $locked->getState($context) === false)
        ->cloneable(static fn (Context $context): bool => $locked->getState($context) === true)
        ->schema(Schema::make()->subject(static fn (Context $context, array $subject): array => $subject['permissions'][$context->getItemIndex()] ?? [])
            ->components([TextInput::make('name'), $locked]));
    Panel::make('admin')->pages([Page::make('account')->content([
        Form::make('edit')->fillUsing(static fn (): array => ['rows' => [['name' => 'Ada'], ['name' => 'Grace']]])
            ->schema(Schema::make()->subject(['locked' => false, 'permissions' => [['locked' => true], ['locked' => false]]])->components([$rows])),
    ])])->register();

    $response = $this->get('/admin/account', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.deletable', false)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.cloneable', true)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.deletable', true)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.cloneable', false);
    $request = ['component' => 'edit.rows', 'state' => $response->json('props.page.schema.0.props.state')];
    $this->postJson('/admin/account', [...$request, 'method' => 'delete', 'arguments' => ['item' => '0']])->assertOk()->assertJsonMissingPath('state');
    $this->postJson('/admin/account', [...$request, 'method' => 'clone', 'arguments' => ['item' => '0']])->assertOk()->assertJsonCount(3, 'state.rows');
    $this->postJson('/admin/account', [...$request, 'method' => 'delete', 'arguments' => ['item' => '1']])->assertOk()->assertJsonPath('state.rows', ['0']);
    $this->postJson('/admin/account', [...$request, 'method' => 'clone', 'arguments' => ['item' => '1']])->assertOk()->assertJsonMissingPath('state');
});

it('rejects keyed arrays, records, nested lists and non-finite entry values', function (string $source): void {
    $entry = match ($source) {
        'array' => TextEntry::make('profile'),
        'model' => TextEntry::make('profile')->state(new class extends Model {}),
        'collection' => TextEntry::make('profile')->default(collect([['secret' => 'Private']])),
        'callback' => TextEntry::make('profile')->state(static fn (): object => (object) ['secret' => 'Private']),
        'default' => TextEntry::make('profile')->default(INF),
    };

    $schema = Schema::make()->subject(['profile' => ['secret' => 'Private']])->components([$entry]);
    Schema::render($schema, new Context(Request::create('/')));
})->with(['array', 'model', 'collection', 'callback', 'default'])->throws(LogicException::class, 'An entry value must be');

it('rejects unsupported alignment results even in inactive branches', function (Expression $alignment): void {
    TextEntry::make('name')->alignment($alignment)->getProps(new Context(Request::create('/')));
})->with([
    'active' => [Expression::when(Expression::all(), then: 'middle', otherwise: 'end')],
    'inactive' => [Expression::when(Expression::all(), then: 'end', otherwise: 'middle')],
    'case' => [Expression::switch(Expression::state('mode'), otherwise: 'end', cases: [['large', 'middle']])],
])->throws(LogicException::class, 'An alignment');

it('rejects unsupported text option results even in inactive branches', function (string $setting): void {
    TextEntry::make('name')->state('Ada')->{$setting}(Expression::when(Expression::all(), then: null, otherwise: 'bogus'))
        ->getProps(new Context(Request::create('/')));
})->with(['size', 'weight', 'fontFamily', 'iconPosition'])->throws(LogicException::class, 'bogus');

enum EntryTestStatus: string
{
    case Draft = 'draft';
}

it('formats enums, dates and collections on the server and passes each raw item to per-item callbacks', function (): void {
    $context = new Context(Request::create('/'));
    $received = [];
    $entry = TextEntry::make('reviewed_at')
        ->state(collect([new DateTimeImmutable('2026-03-04 05:06:07', new DateTimeZone('UTC')), EntryTestStatus::Draft, 'plain']))
        ->formatStateUsing(static function (mixed $state) use (&$received): string {
            $received[] = $state;

            return $state instanceof DateTimeInterface ? $state->format('j M') : ($state instanceof EntryTestStatus ? 'Draft' : $state);
        })
        ->color(static fn (mixed $state): ?string => $state === EntryTestStatus::Draft ? 'warning' : null)
        ->tooltip(static fn (mixed $state): ?string => is_string($state) ? "Raw {$state}" : null);

    $props = $entry->getProps($context);

    expect($props['state'])->toBeNull()
        ->and($props['tooltip'])->toBeNull()
        ->and(array_column($props['items'], 'text'))->toBe(['4 Mar', 'Draft', 'plain'])
        ->and(array_column($props['items'], 'color'))->toBe([null, 'warning', null])
        ->and(array_column($props['items'], 'tooltip'))->toBe([null, null, 'Raw plain'])
        ->and($received[1])->toBe(EntryTestStatus::Draft)
        ->and(TextEntry::make('status')->state(EntryTestStatus::Draft)->getProps($context)['items'][0]['text'])->toBe('Draft');
});

it('summarizes only loaded orders and leaves the Eloquent subject untouched', function (): void {
    $account = new class extends Model
    {
        public function invoices(): never
        {
            throw new RuntimeException('Unloaded relationship queried');
        }
    };
    $order = (new class extends Model
    {
        public function getTotalAttribute(): never
        {
            throw new RuntimeException('Accessor invoked');
        }
    })->forceFill(['total' => '1234.50', 'note' => 'Private']);
    $account->setRelation('orders', collect([$order]));
    $account->setAttribute('orders_count', 15);
    $calls = 0;
    $schema = Schema::make()->subject($account)->components([
        TextEntry::make('orders_count')->counts('orders'),
        TextEntry::make('invoices_count')->counts('invoices')->placeholder('Not loaded'),
        TextEntry::make('total')->sum(static function (Model $subject) use (&$calls) {
            $calls++;

            return $subject->getRelation('orders');
        }, static fn (): string => 'total')->money('EUR', locale: 'de-DE'),
        TextEntry::make('all_orders')->counts(static fn (): never => throw new RuntimeException('Replaced source'))
            ->state(static fn (Model $subject): int => $subject->orders_count),
    ]);
    $nodes = Schema::render($schema, new Context(Request::create('/')));

    expect($nodes[0]['props']->state)->toBe(1)
        ->and($nodes[1]['props']->state)->toBeNull()
        ->and(data_get($nodes, '2.props.items.0.text'))->toBe("1.234,50\u{00a0}€")
        ->and($nodes[3]['props']->state)->toBe(15)
        ->and($calls)->toBe(1)
        ->and($order->getAttributes()['total'])->toBe('1234.50')
        ->and(json_encode($nodes))->not->toContain('Private');
});

it('rejects incomplete relationship summaries instead of silently dropping rows', function (array $row): void {
    TextEntry::make('total')->sum(static fn (): array => [['total' => 5], $row], 'total')
        ->getState(new Context(Request::create('/')));
})->with([[[]], [['total' => 'invalid']], [['total' => false]]])->throws(LogicException::class, 'summary column');

it('rejects deferred relationship rows without iterating them', function (): void {
    TextEntry::make('count')->counts(static fn () => LazyCollection::make(static fn (): never => throw new RuntimeException('Query executed')))
        ->getState(new Context(Request::create('/')));
})->throws(LogicException::class, 'eager collection');

it('retains fractional amounts while summarizing loaded rows', function (): void {
    $rows = static fn (): array => [['total' => '9007199254740992.25'], ['total' => 0.01], ['total' => '-9007199254740992.25']];
    $context = new Context(Request::create('/'));

    expect(TextEntry::make('total')->sum($rows, 'total')->getState($context))->toBe(0.01)
        ->and(TextEntry::make('highest')->max($rows, 'total')->getState($context))->toBe('9007199254740992.25')
        ->and(TextEntry::make('average')->avg($rows, 'total')->getState($context))->toBe(0.01 / 3);
});

it('formats ISO dates, relative dates and numbers with Carbon and the locale', function (): void {
    $context = new Context(Request::create('/'));
    Carbon::setTestNow('2026-03-06 05:06:07');

    try {
        $text = static fn (TextEntry $entry): string => $entry->state('2026-03-04 05:06:07')->getProps($context)['items'][0]['text'];

        expect($text(TextEntry::make('at')->isoDate()))->toBe('03/04/2026')
            ->and($text(TextEntry::make('at')->since()))->toBe('2 days ago')
            ->and(TextEntry::make('at')->sinceTooltip()->state('2026-03-04 05:06:07')->getProps($context)['tooltip'])->toBe('2 days ago')
            ->and(TextEntry::make('total')->state(1234.5)->numeric(2, locale: 'de')->getProps($context)['items'][0]['text'])->toBe('1.234,50')
            ->and(TextEntry::make('total')->state('9007199254740993')->numeric(locale: 'de')->getProps($context)['items'][0]['text'])->toBe('9.007.199.254.740.993')
            ->and(TextEntry::make('total')->state(123450)->money('EUR', divideBy: 100, locale: static fn (int $state): string => $state === 123450 ? 'de-DE' : 'en', decimalPlaces: 3)->getProps($context)['items'][0]['text'])->toBe("1.234,500\u{00a0}€")
            ->and(TextEntry::make('total')->state('n/a')->numeric()->getProps($context)['items'][0]['text'])->toBe('n/a');
    } finally {
        Carbon::setTestNow();
    }
});

it('localizes Carbon times and macro tooltips without changing the original date', function (): void {
    $context = new Context(Request::create('/'));
    $date = Carbon::parse('2026-03-01T01:30:45Z');
    $entry = TextEntry::make('at')
        ->state($date)
        ->timezone(static fn (): string => 'America/New_York')
        ->time(static fn (Carbon $state): string => $state->isUtc() ? 'g:i A' : 'H:i')
        ->isoDateTooltip('LL');

    app()->setLocale('ja');
    $props = $entry->getProps($context);

    expect($props['items'][0]['text'])->toBe('8:30 午後')
        ->and($props['tooltip'])->toBe('2026年2月28日')
        ->and($date->isUtc())->toBeTrue();

    app()->setLocale('ar');
    $relative = TextEntry::make('earlier')->state(now()->subHours(49))->since()->sinceTooltip()->getProps($context);
    expect($relative['items'][0]['text'])->toBe('منذ يومين')
        ->and($relative['tooltip'])->toBe('منذ يومين');

    app()->setLocale('en');
    expect($entry->getProps($context)['tooltip'])->toBe('February 28, 2026');

    $entry->state($date->copy()->locale('de'));
    expect($entry->getProps($context)['tooltip'])->toBe('28. Februar 2026');
});

it('falls back to English when Carbon has no translations for the request locale', function (): void {
    app()->setLocale('zz_ZZ');
    $date = now()->subDays(2);
    $props = TextEntry::make('at')->state($date)->since()->isoDateTooltip()->getProps(new Context(Request::create('/')));

    expect($props['items'][0]['text'])->toBe('2 days ago')
        ->and($props['tooltip'])->toBe($date->format('m/d/Y'));
});

it('stops following a state expression once the server transforms the text', function (): void {
    $context = new Context(Request::create('/'), new FormState(['city' => null]));

    $local = Expression::when(Expression::state('city')->is('York'), then: 'Local', otherwise: null);

    TextEntry::make('delivery')->state($local)->getProps($context);
    expect($context->getExpressions())->toHaveKey('state');

    $props = TextEntry::make('delivery')->state($local)->default('Bath')->suffix(' (UK)')->getProps($context);
    expect($context->getExpressions())->not->toHaveKey('state')
        ->and($props['items'][0])->toMatchArray(['text' => 'Bath', 'suffix' => ' (UK)'])
        ->and(TextEntry::make('city')->state('Bath')->limit(2)->supportsLocalItems(true))->toBeFalse()
        ->and(TextEntry::make('city')->state('Bath')->color('primary')->supportsLocalItems(true))->toBeTrue();
});

it('evaluates `openUrlInNewTab()` once per text entry', function (string | array $state): void {
    $calls = 0;
    $entry = TextEntry::make('name')->state($state)->url('/people')->openUrlInNewTab(static function () use (&$calls): bool {
        $calls++;

        return true;
    });

    expect($entry->getProps(new Context(Request::create('/')))['openUrlInNewTab'])->toBeTrue()
        ->and($calls)->toBe(1);
})->with(['scalar' => ['Ada'], 'list' => [['Ada', 'Grace']]]);

it('uses Classic shortcuts for alignment, links and slots', function (): void {
    $context = new Context(Request::create('/'));
    $entry = TextEntry::make('name')->state('Ada')->alignEnd()->url('/people/1', shouldOpenInNewTab: true)
        ->belowLabel([Text::make('Primary')])->afterContent(Text::make('Edit'))->afterContent(null);

    expect($entry->getProps($context))->toMatchArray(['alignment' => 'end', 'url' => '/people/1', 'openUrlInNewTab' => true])
        ->and(array_map(static fn ($slot): string => $slot->getKey(), $entry->getSlots()))->toBe(['belowLabel'])
        ->and(TextEntry::make('name')->alignEnd()->alignEnd(false)->getProps($context)['alignment'])->toBe('start')
        ->and(TextEntry::make('name')->state(2)->alignCenter(static fn (int $state): bool => $state > 1)->getProps($context)['alignment'])->toBe('center')
        ->and(TextEntry::make('name')->alignBetween()->getProps($context)['alignment'])->toBe('between');
});
