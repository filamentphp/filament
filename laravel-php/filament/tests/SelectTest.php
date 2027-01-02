<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Contracts\HasLabel;
use Filament\Expression;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Get;
use Filament\Forms\SelectOption;
use Filament\Forms\SelectOptionPage;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class SelectTestAuthor extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['topics' => AsCollection::class, 'statuses' => AsEnumCollection::of(SelectTestStatus::class)];
    }
}

enum SelectTestPriority
{
    case Low;
    case High;
}

enum SelectTestStatus: string implements HasLabel
{
    case Draft = 'draft';
    case Published = 'published';

    public function getLabel(): ?string
    {
        return $this === self::Draft ? 'Draft post' : null;
    }
}

it('fills selects in browser representation and labels the first enabled option for each value', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['status' => 2, 'tags' => [1, '1', true, false], 'single' => ['2', '1']])->schema([
            Select::make('status')->options(static fn (): never => throw new RuntimeException('Replaced options ran'))->options([
                SelectOption::make('2', 'Disabled')->disabled(),
                SelectOption::make('2', 'Review'),
                SelectOption::make('2', 'Later'),
            ]),
            Select::make('tags')->multiple()->options(['1' => 'One', 'true' => 'Yes', 'false' => 'No']),
            Select::make('single')->options([2 => 'Review', 3 => 'Pending'])
                ->disableOptionWhen(static fn (string $value, string $state): bool => $value === '3' && $state === '2'),
            Select::make('empty')->multiple(),
            Select::make('transformed')->multiple()->fillUsing(static fn (array $state): array => [...$state, '1'])->options([1 => 'One']),
            Select::make('explicit_null')->multiple()->default(null)->fillUsing(static fn (null $state): array => ['1'])->options([1 => 'One']),
            Select::make('fallback')->default(42)->fillUsing(static fn (mixed $state): string => 'id-' . $state)->options(['id-42' => 'Answer']),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['status' => '2', 'tags' => ['1', 'true', 'false'], 'single' => '2', 'empty' => [], 'transformed' => ['1'], 'explicit_null' => ['1'], 'fallback' => 'id-42'])
        ->assertJsonPath('props.page.schema.0.schema.0.props.optionLabels.2', 'Review')
        ->assertJsonPath('props.page.schema.0.schema.1.props.options.0', ['value' => '1', 'label' => 'One'])
        ->assertJsonPath('props.page.schema.0.schema.2.props.options.1.disabled', true);
});

it('fills and saves multiple choices with `AsCollection` and `AsEnumCollection` casts', function (Closure $makeField): void {
    DB::statement('create table select_test_authors (id integer primary key, topics text, statuses text)');
    DB::table('select_test_authors')->insert(['topics' => '["art",null,"music"]', 'statuses' => '["draft"]']);
    $submitted = null;

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->subject(static fn (): SelectTestAuthor => SelectTestAuthor::sole())
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
                ->afterUpdate(static function (array $data) use (&$submitted): void {
                    $submitted = $data['statuses'];
                }))
            ->schema([
                $makeField('topics')->options(['art' => 'Art', 'music' => 'Music', 'travel' => 'Travel'])
                    ->fillUsing(static fn (Collection $state): Collection => $state->filter()),
                $makeField('statuses')->options(SelectTestStatus::class),
            ]),
    ])])->register();

    $state = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    expect($state)->toBe(['topics' => ['art', 'music'], 'statuses' => ['draft']]);

    $state['topics'][] = 'travel';
    $state['statuses'][] = 'published';
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => $state])
        ->assertOk()->assertJsonMissingPath('errors');

    $author = SelectTestAuthor::sole();
    expect($author->topics->all())->toBe(['art', 'music', 'travel'])
        ->and($submitted)->toBe([SelectTestStatus::Draft, SelectTestStatus::Published])
        ->and($author->statuses->all())->toBe($submitted);
})->with([
    'select' => [static fn (string $name): Select => Select::make($name)->multiple()],
    'checkbox list' => [static fn (string $name): CheckboxList => CheckboxList::make($name)],
    'toggle buttons' => [static fn (string $name): ToggleButtons => ToggleButtons::make($name)->multiple()],
]);

it('validates fixed option forms at registration without calling dynamic schemas or action customizers', function (): void {
    Schema::validate([Select::make('owner')->manageOptionForm(static fn (): never => throw new RuntimeException)->manageOptionActions(static fn (): never => throw new RuntimeException)]);

    expect(static fn () => Schema::validate([Select::make('owner')->editOptionForm([TextInput::make('name'), TextInput::make('name')])]))
        ->toThrow(LogicException::class, 'More than one component has the key');
});

it('resolves option actions against the whole form without sharing writes between customizers', function (): void {
    $owner = Select::make('owner')->default('0')
        ->options(Expression::when(Expression::state('group')->is('writers'), then: [SelectOption::make('0', 'Ada')], otherwise: []))
        ->manageOptionForm([TextInput::make('name')])
        ->manageOptionActions(static function (Context $context): void {
            $context->set('owner', '1');
        })
        ->editOptionAction(static fn (Action $action, string $state): Action => $action->label("Edit {$state}"));

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([$owner, TextInput::make('group')->default('writers')]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.owner', '0')
        ->assertJsonFragment(['label' => 'Edit 0']);
});

it('injects the owner, action schema and validated data in a nested option form and bubbles the change once', function (): void {
    $updated = [];
    $created = [];
    $owner = Select::make('owner')->options(['0' => 'Ada', '1' => 'Grace'])
        ->suffixAction(Action::make('inspect')->icon('heroicon-m-eye')->action(static fn (): string => 'Inspected'))
        ->manageOptionForm(static fn (Schema $form, Schema $schema): Schema => $form === $schema ? $schema->components([TextInput::make('name')->required()]) : throw new RuntimeException)
        ->editOptionForm(null)
        ->manageOptionActions(static fn (Action $action): Action => $action->label('Manage'))
        ->createOptionAction(static fn (Action $action): Action => $action->label('Add person'))
        ->createOptionUsing(static function (Select $component, Schema $schema, Schema $form, array $data, Get $get, string $state) use (&$created): int {
            $created[] = [$component->getName(), $schema === $form, $schema->getComponents()[0]->getName(), $data, $get('title'), $state];

            return 0;
        })
        ->afterStateUpdated(static function (string $state) use (&$updated): void {
            $updated[] = $state;
        });

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Section::make('Details')->key('details')->statePath('details')->schema([TextInput::make('title'), $owner]),
        ]),
    ])])->register();

    $state = ['details.owner' => '1', 'details.title' => 'Unsaved'];
    $slot = 'form.details.owner.@suffixActions';
    $this->postJson('/admin/settings', ['component' => "{$slot}.inspect", 'method' => 'action', 'state' => $state])->assertOk()->assertJsonPath('result', 'Inspected');
    $this->postJson('/admin/settings', ['component' => "{$slot}.editOption", 'method' => 'prepareSurface', 'state' => $state, 'arguments' => ['surface' => 'modal', 'key' => 'editOption:1']])->assertNotFound();
    $this->postJson('/admin/settings', [
        'component' => "{$slot}.createOption", 'method' => 'applySurface', 'state' => $state,
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => ['name' => 'Ada', 'extra' => 'Ignored'],
        ]],
    ])->assertOk()->assertJsonPath('state', ['details.owner' => '0'])->assertJsonFragment(['label' => 'Add person']);

    expect($created)->toBe([['owner', true, 'name', ['name' => 'Ada'], 'Unsaved', '1']])
        ->and($updated)->toBe(['0']);
});

it('derives plain labels from `Htmlable` options in groups and expressions', function (): void {
    $option = SelectOption::make('1', new HtmlString('<strong>Ada</strong><br>R&amp;D'));
    expect($option->getLabel())->toBe('Ada R&D');
    $field = Select::make('owner')->default('1')->native(false)->native()->loadingPlaceholder('Loading')->loadingPlaceholder(null)
        ->options(Expression::when(Expression::state('mode')->is('all'), then: [SelectOption::group('Members', [$option])], otherwise: []));

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([TextInput::make('mode')->default('all'), $field]),
    ])])->register();
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.options.0.options.0.label.plain', 'Ada R&D')
        ->assertJsonPath('props.page.schema.0.schema.1.props.optionLabels.1.html', '<strong>Ada</strong><br>R&amp;D')
        ->assertJsonPath('props.page.schema.0.schema.1.expressions.options.if.1.value.0.options.0.label', ['html' => '<strong>Ada</strong><br>R&amp;D', 'plain' => 'Ada R&D'])
        ->assertJsonPath('props.page.schema.0.schema.1.props.native', true)
        ->assertJsonPath('props.page.schema.0.schema.1.props.loadingPlaceholder', null);
});

it('rejects forged option labels in expressions built by a schema callback', function (string $mode): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('name')->live(),
            TextInput::make('mode'),
            Section::make('Preview')->schema(static fn (Context $context): array => [
                Select::make('owner')->options(Expression::switch(Expression::state('mode'), cases: [
                    ['show', [['value' => 'preview', 'label' => $context->get('name')]]],
                ], otherwise: [SelectOption::make('default', new HtmlString('<b>Default</b>'))])),
            ]),
        ]),
    ])])->register();

    $request = ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['name']];
    $html = '<b>Ada</b> &amp; Eve';
    $this->postJson('/admin/settings', $request + ['state' => ['mode' => $mode, 'name' => $html]])
        ->assertOk()
        ->assertJsonPath('schema.2.schema.0.expressions.options.cases.0.1.value.0.label', $html)
        ->assertJsonPath('schema.2.schema.0.expressions.options.otherwise.value.0.label', ['html' => '<b>Default</b>', 'plain' => 'Default']);

    $this->postJson('/admin/settings', $request + ['state' => ['mode' => $mode, 'name' => ['html' => $html, 'plain' => 'Different']]])
        ->assertUnprocessable();
})->with(['show', 'hide']);

it('rejects serialized labels inside untyped option groups in an expression', function (): void {
    $option = ['value' => '1', 'label' => ['html' => '<b>Ada</b>', 'plain' => 'Ada']];

    foreach ([[$option], ['label' => 'Members', 'options' => [$option]]] as $group) {
        $options = Expression::when(Expression::all(), then: [SelectOption::make('2', new HtmlString('<b>Grace</b>')), $group], otherwise: []);
        expect(static fn () => Select::make('owner')->options($options)->getOptions(new Context(Request::create('/'))))
            ->toThrow(ValidationException::class);
    }
});

it('rejects browser objects masquerading as `Htmlable` option labels', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('name')->live(),
            Select::make('owner')->options(static fn (Context $context): array => [
                ['value' => 'preview', 'label' => $context->get('name')],
                SelectOption::make(1, new HtmlString('<strong>Ada</strong> &amp; Eve')),
            ])->disableOptionWhen(static fn (string $label): bool => $label === 'Ada & Eve'),
        ]),
    ])])->register();

    $request = ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['name']];
    $html = '<span class="fi-sr-only">Hidden</span>Visible';
    $this->postJson('/admin/settings', $request + ['state' => ['name' => $html, 'owner' => 'preview']])
        ->assertOk()
        ->assertJsonPath('schema.1.props.options.0.label', $html)
        ->assertJsonPath('schema.1.props.optionLabels.preview', $html)
        ->assertJsonPath('schema.1.props.options.1.label', ['html' => '<strong>Ada</strong> &amp; Eve', 'plain' => 'Ada & Eve'])
        ->assertJsonPath('schema.1.props.options.1.disabled', true);

    $this->postJson('/admin/settings', $request + ['state' => ['name' => ['html' => $html, 'plain' => 'Different'], 'owner' => 'preview']])
        ->assertJsonMissingPath('schema.1.props.options.0.label.html')
        ->assertUnprocessable();
});

it('rejects children and schema callbacks on selects without evaluating them', function (): void {
    foreach ([[], Schema::make()] as $schema) {
        $select = Select::make('status');
        expect($select->schema($schema))->toBe($select);
        expect($select->getSchema()->getComponents())->toBe([]);
    }

    foreach ([[Text::make('Child')], Schema::make()->components([Text::make('Child')]), static fn (): never => throw new RuntimeException('Leaf schema evaluated')] as $schema) {
        expect(fn () => Select::make('status')->schema($schema))->toThrow(LogicException::class);
    }
});

it('uses current scoped options for submission and preserves native application validation', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        })->schema([
            Section::make('Address')->key('address')->statePath('address')->schema([
                TextInput::make('country'),
                Select::make('city')->required()->options(static fn (Get $get): array => $get('country') === 'fr' ? ['paris' => 'Paris'] : ['london' => 'London'])
                    ->rules(['not_in:london'])->validationMessages(['not_in' => 'Choose another city.'])
                    ->submitUsing(static fn (string $state): string => strtoupper($state)),
            ]),
            Select::make('ignored')->options([])->rules(['exclude']),
        ]),
    ])])->register();

    foreach ([['gb', 'paris', 'The selected city is invalid.'], ['gb', 'london', 'Choose another city.'], ['fr', null, 'The city field is required.']] as [$country, $city, $error]) {
        $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['address.country' => $country, 'address.city' => $city]])
            ->assertOk()->assertJsonFragment(['address.city' => $error]);
        expect($submitted)->toBeNull();
    }

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['address.country' => 'fr', 'address.city' => 'paris', 'ignored' => 'invented']])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['address' => ['country' => 'fr', 'city' => 'PARIS']]);
});

it('uses literal `in` and `max` messages for built-in select validation', function (): void {
    app('translator')->handleMissingKeysUsing(static fn (string $key): string => str_contains($key, ':attribute') ? 'Missing translation' : $key);

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Select::make('city')->options(['paris' => 'Paris'])->validationAttribute('destination')
                ->validationMessages(['in' => 'Pick an available :attribute.']),
            Select::make('owners')->multiple()->options(['1' => 'Ada', '2' => 'Grace', '3' => 'Linus'])->maxItems(2)
                ->validationMessages(static fn (): array => ['max' => 'Select at most :max :attribute.']),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'city' => 'london', 'owners' => ['1', '2', '3'],
    ]])->assertOk()->assertJsonPath('errors', [
        'city' => 'Pick an available destination.', 'owners' => 'Select at most 2 owners.',
    ]);
});

it('uses overridden `getMinItems()` and `getMaxItems()` for rendering and validation', function (): void {
    $select = new class('tags') extends Select
    {
        public function getMinItems(Context $context): ?int
        {
            return 1;
        }

        public function getMaxItems(Context $context): ?int
        {
            return 2;
        }
    };

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            $select->multiple()->maxItems(1)->options(['news' => 'News', 'guides' => 'Guides', 'releases' => 'Releases']),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.minItems', 1)
        ->assertJsonPath('props.page.schema.0.schema.0.props.maxItems', 2);

    foreach ([[], ['news', 'guides', 'releases']] as $tags) {
        $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['tags' => $tags]])
            ->assertOk()->assertJsonStructure(['errors' => ['tags']]);
    }

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['tags' => ['news', 'guides']]])
        ->assertOk()->assertJsonMissingPath('errors');
});

it('rejects malformed, disabled, forged and duplicate browser choices', function (bool $multiple, mixed $value): void {
    $submitted = false;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->submitUsing(function () use (&$submitted): void {
            $submitted = true;
        })->schema([
            Select::make('choice')->multiple($multiple)->options([
                SelectOption::make('allowed', 'Allowed'),
                SelectOption::make('disabled', 'Disabled')->disabled(),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['choice' => $value]])
        ->assertOk()->assertJsonPath('errors.choice', 'The selected choice is invalid.');
    expect($submitted)->toBeFalse();
})->with([
    'number' => [false, 1], 'boolean' => [false, true], 'single list' => [false, ['allowed']],
    'single object' => [false, (object) ['id' => 'allowed']], 'invented' => [false, 'invented'], 'disabled' => [false, 'disabled'],
    'multiple string' => [true, 'allowed'], 'multiple empty string' => [true, ''], 'multiple object' => [true, (object) ['id' => 'allowed']],
    'nested list' => [true, [['allowed']]], 'numeric list' => [true, [1]], 'duplicate' => [true, ['allowed', 'allowed']],
    'disabled list' => [true, ['allowed', 'disabled']], 'invented list' => [true, ['allowed', 'invented']],
]);

it('submits empty selects as null or an empty list', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([Select::make('single'), Select::make('multiple')->multiple()])
            ->submitUsing(function (array $data) use (&$submitted): void {
                $submitted = $data;
            }),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['single' => '', 'multiple' => null]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['single' => null, 'multiple' => []]);
});

it('normalizes outgoing select state without normalizing malformed input before validation', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('mode'),
            Select::make('choice')->multiple(Expression::state('mode')->is('many'))->options(['a' => 'A', 'b' => 'B']),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['mode'], 'state' => ['mode' => 'many', 'choice' => 'b']])
        ->assertOk()->assertJsonPath('state.choice', ['b']);
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['mode' => 'many', 'choice' => ['b', 'a', 'b']]])
        ->assertOk()->assertJsonPath('state.choice', ['b', 'a'])->assertJsonPath('errors.choice', 'The selected choice is invalid.');
});

it('searches with injected search text and scoped protected state without running hooks or rendering', function (): void {
    $labels = 0;
    $renders = 0;
    $searches = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Section::make('Address')->key('address')->statePath('address')->schema([
                TextInput::make('country')->default('fr')->disabled()->afterStateUpdated(static fn (): never => throw new RuntimeException('Read ran a hook')),
                Select::make('owner')->searchable()
                    ->options(static function (Get $get, Context $context, ?string $search) use (&$renders, &$searches): array {
                        if ($search === null) {
                            $renders++;

                            return ['2' => 'Recent in ' . $get('country')];
                        }

                        $searches[] = $search;
                        $country = $get('country');
                        $context->set('country', 'changed');

                        return ['1' => $search . ' in ' . $country];
                    })
                    ->getOptionLabelsUsing(function (Get $get, array $values) use (&$labels): array {
                        $labels++;

                        return in_array('1', $values, true) ? ['1' => 'Ada in ' . $get('country')] : [];
                    }),
            ]),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.searchable', true)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.options', [['value' => '2', 'label' => 'Recent in fr']]);
    expect($searches)->toBe([]);

    foreach (['Ada', ''] as $search) {
        $this->postJson('/admin/settings', [
            'component' => 'form.address.owner', 'method' => 'search', 'arguments' => ['search' => $search, 'context' => 'forged'],
            'state' => ['address.country' => 'forged', 'address.owner' => '1'], 'updated' => ['address.country'],
        ])->assertOk()->assertExactJson(['result' => [['value' => '1', 'label' => $search . ' in fr']]]);
    }
    expect($labels)->toBe(0)
        ->and($renders)->toBe(1)
        ->and($searches)->toBe(['Ada', '']);

    foreach ([[], ['search' => 1], ['search' => null], ['search' => []]] as $arguments) {
        $this->postJson('/admin/settings', ['component' => 'form.address.owner', 'method' => 'search', 'arguments' => (object) $arguments])->assertUnprocessable()->assertJsonValidationErrors('arguments.search');
    }
});

it('replaces and clears ordinary and paginated search callbacks', function (): void {
    $search = static fn (?string $search): never => throw new RuntimeException('Search ran during configuration');
    $paginate = static fn (int $perPage): never => throw new RuntimeException('Pagination ran during configuration');
    $select = Select::make('author')->options($search)->options($paginate);
    expect($select->getMethods())->toHaveKey('optionsPage')->not->toHaveKey('search');

    $select->options($search);
    expect($select->getMethods())->toHaveKey('search')->not->toHaveKey('optionsPage');

    $select->options(null);
    expect($select->searchesServer())->toBeFalse();

    $select->options($paginate)->boolean();
    expect($select->searchesServer())->toBeFalse();

    $select->options($paginate)->options(static fn (Get $get): array => []);
    expect($select->searchesServer())->toBeFalse();
});

it('browses pages without enabling search or loading options on render', function (): void {
    $pages = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Select::make('author')
                ->options(static function (int $page) use (&$pages): SelectOptionPage {
                    $pages[] = $page;

                    return SelectOptionPage::make([1 => 'Ada'], hasMore: false);
                })
                ->getOptionLabelsUsing(static fn (): array => []),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.searchable', false)
        ->assertJsonPath('props.page.schema.0.schema.0.props.searchesServer', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.searchesPages', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.options', []);

    foreach ([[], ['search' => ''], ['search' => 'Ada'], ['search' => 1]] as $arguments) {
        $this->postJson('/admin/settings', [
            'component' => 'form.author', 'method' => 'optionsPage', 'arguments' => ['page' => 1, ...$arguments],
        ])->assertUnprocessable()->assertJsonValidationErrors('arguments.search');
    }

    $this->postJson('/admin/settings', [
        'component' => 'form.author', 'method' => 'optionsPage', 'arguments' => ['search' => null, 'page' => 2],
    ])->assertOk()->assertExactJson(['result' => ['options' => [['value' => '1', 'label' => 'Ada']], 'hasMore' => false]]);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['author' => '1']])
        ->assertOk()->assertJsonPath('errors.author', 'The selected author is invalid.');
    expect($pages)->toBe([2]);
});

it('makes a multiple select with local options searchable until `searchable(false)`', function (): void {
    $options = ['a' => 'A', 'b' => 'B'];
    $page = static fn (int $page): SelectOptionPage => SelectOptionPage::make($options, hasMore: false);
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('mode'),
            Select::make('tags')->multiple()->options($options),
            Select::make('browsed')->multiple()->searchable(false)->options($options),
            Select::make('following')->multiple(Expression::state('mode')->is('many'))->options($options),
            Select::make('paged')->multiple()->options($page)->getOptionLabelsUsing(static fn (): array => []),
            Select::make('remote')->multiple()->options(static fn (?string $search): array => $options)->getOptionLabelsUsing(static fn (): array => []),
        ]),
    ])])->register();

    $fields = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    expect(array_map(static fn (array $field): bool => $field['props']['searchable'], array_slice($fields, 1)))->toBe([true, false, false, false, false])
        ->and($fields[3]['expressions']['searchable'])->toBe($fields[3]['expressions']['multiple']);
    $this->postJson('/admin/settings', ['component' => 'form.paged', 'method' => 'optionsPage', 'arguments' => ['search' => 'a', 'page' => 1]])
        ->assertUnprocessable()->assertJsonValidationErrors('arguments.search');
});

it('isolates paginated search writes from option disabling and injects the scoped page size', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Section::make('Team')->key('team')->statePath('team')->schema([
                TextInput::make('country')->default('fr')->disabled(),
                Select::make('owner')
                    ->optionsLimit(static fn (Get $get): int => $get('country') === 'fr' ? 2 : 1)
                    ->searchable()
                    ->options(static function (Context $context, int $perPage, ?string $search, int $page): SelectOptionPage {
                        $context->set('country', 'changed');

                        return SelectOptionPage::make(['Members' => [1 => "{$search}:{$page}:{$perPage}"]], hasMore: false);
                    })
                    ->disableOptionWhen(static fn (Get $get): bool => $get('country') === 'fr')
                    ->getOptionLabelsUsing(static fn (): never => throw new RuntimeException('Search resolved labels')),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'form.team.owner', 'method' => 'optionsPage',
        'arguments' => ['search' => 'Ada', 'page' => 3, 'perPage' => 999],
        'state' => ['team.country' => 'forged', 'team.owner' => '1'],
    ])->assertOk()->assertExactJson(['result' => [
        'options' => [['label' => 'Members', 'options' => [['value' => '1', 'label' => 'Ada:3:2', 'disabled' => true]]]],
        'hasMore' => false,
    ]]);
});

it('rejects invalid paginated search results when the callback runs', function (Closure $search, string $message): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Select::make('author')->optionsLimit(1)
                ->searchable()
                ->options($search)
                ->getOptionLabelsUsing(static fn (): array => []),
        ]),
    ])])->register();

    expect(fn () => $this->withoutExceptionHandling()->postJson('/admin/settings', [
        'component' => 'form.author', 'method' => 'optionsPage', 'arguments' => ['search' => 'Ada', 'page' => 1],
    ]))->toThrow(LogicException::class, $message);
})->with([
    'plain options' => [static fn (int $page): array => [1 => 'Ada'], 'must return a SelectOptionPage'],
    'oversized group' => [static fn (int $page): SelectOptionPage => SelectOptionPage::make(['Authors' => [1 => 'Ada', 2 => 'Adam']], hasMore: false), 'cannot exceed optionsLimit()'],
]);

it('loads at most one page and a lookahead row from 10,000 authors and batches selected labels separately', function (): void {
    DB::statement('create table select_test_authors (id integer primary key, name text)');
    DB::statement("with recursive numbers(n) as (values(1) union all select n + 1 from numbers where n < 10000)
        insert into select_test_authors select n, 'Ada' from numbers");
    $loaded = 0;
    SelectTestAuthor::retrieved(static function () use (&$loaded): void {
        $loaded++;
    });

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Select::make('authors')->multiple()->default(['1', '10000'])
                ->searchable()
                ->options(static fn (?string $search, int $page, int $perPage): Paginator => SelectTestAuthor::query()
                    ->where('name', 'like', "%{$search}%")
                    ->orderBy('name')->orderBy('id')->simplePaginate($perPage, page: $page)
                    ->through(static fn (SelectTestAuthor $author): SelectOption => SelectOption::make($author->id, $author->name)))
                ->getOptionLabelsUsing(static fn (array $values): array => SelectTestAuthor::query()->whereKey($values)->get()->pluck('name', 'id')->all()),
        ]),
    ])])->register();

    DB::enableQueryLog();
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.searchesServer', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.searchesPages', true)
        ->assertJsonPath('props.page.schema.0.schema.0.props.options', [])
        ->assertJsonPath('props.page.schema.0.schema.0.props.optionLabels', [1 => 'Ada', 10000 => 'Ada']);
    expect(DB::getQueryLog())->toHaveCount(1)->and($loaded)->toBe(2);

    foreach ([1, 2, 200] as $page) {
        DB::flushQueryLog();
        $loaded = 0;
        $this->postJson('/admin/settings', [
            'component' => 'form.authors', 'method' => 'optionsPage', 'arguments' => ['search' => 'Ada', 'page' => $page],
            'state' => ['authors' => ['1', '10000']],
        ])->assertOk()->assertJsonCount(50, 'result.options')
            ->assertJsonPath('result.options.0.value', (string) (($page - 1) * 50 + 1))
            ->assertJsonPath('result.options.49.value', (string) ($page * 50))
            ->assertJsonPath('result.hasMore', $page < 200);
        expect(DB::getQueryLog())->toHaveCount(1)->and($loaded)->toBe($page < 200 ? 51 : 50);
    }
});

it('uses the remote resolver for labels and eligibility even for initial options', function (): void {
    $initial = [SelectOption::make('1', 'Ada'), SelectOption::make('2', 'Grace')];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Select::make('owner')->default('1')
                ->searchable()
                ->options(static fn (?string $search): array => $search === null ? $initial : [])
                ->getOptionLabelsUsing(static fn (): array => ['1' => 'Ada Lovelace']),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.options.0.label', 'Ada')
        ->assertJsonPath('props.page.schema.0.schema.0.props.optionLabels.1', 'Ada Lovelace');

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['owner' => '2']])
        ->assertOk()->assertJsonPath('errors.owner', 'The selected owner is invalid.');
});

it('bounds label queries and rejects oversized or duplicate submissions before looking up labels', function (): void {
    $lookups = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('country')->default('fr'),
            Section::make('Address')->key('address')->statePath('address')->schema([
                TextInput::make('country')->default('gb'),
                Select::make('owners')->multiple()->searchable()->options(static fn (?string $search): array => [])
                    ->getOptionLabelsUsing(function (Context $context, Get $get, array $values) use (&$lookups): array {
                        $lookups[] = [$values, $get('country')];
                        $context->set('country', 'mutated');

                        return array_map(static fn (string $value): SelectOption => SelectOption::make($value, 'Person ' . $value), array_values(array_filter($values, static fn (string $value): bool => $value !== 'invalid')));
                    }),
            ]),
        ]),
    ])])->register();

    $values = array_map(strval(...), range(1, 101));
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['address.owners' => []]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($lookups)->toBe([]);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['country'], 'state' => ['country' => 'fr', 'address.country' => 'gb', 'address.owners' => [...$values, '1']]])
        ->assertOk()->assertJsonCount(100, 'schema.1.schema.1.props.optionLabels');
    expect($lookups)->toBe([[array_slice($values, 0, 100), 'gb']]);

    foreach ([[$values, 'The owners field must not have more than 100 items.'], [array_fill(0, 101, '1'), 'The selected owners is invalid.']] as [$value, $error]) {
        $lookups = [];
        $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['address.country' => 'gb', 'address.owners' => $value]])
            ->assertOk()->assertJsonFragment(['address.owners' => $error]);
        expect($lookups)->toBe([]);
    }
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['address.country' => 'gb', 'address.owners' => ['invalid', '1']]])
        ->assertOk()->assertJsonFragment(['address.owners' => 'The selected owners is invalid.']);
    expect($lookups)->toBe([[['invalid', '1'], 'gb']]);
});

it('registers `Select` expressions and checks the selected branch on submission', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('country')->default('fr'),
            Select::make('city')->options(Expression::when(Expression::state('country')->is('fr'), then: [SelectOption::make('paris', 'Paris')], otherwise: [SelectOption::make('london', 'London')]))
                ->multiple(Expression::state('country')->is('gb'))
                ->searchable(Expression::state('country')->isFilled())
                ->placeholder(Expression::when(Expression::state('country')->is('fr'), then: 'Choose a city', otherwise: 'Choose cities')),
        ]),
    ])])->register();
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.options', [['value' => 'paris', 'label' => 'Paris']])
        ->assertJsonPath('props.page.schema.0.schema.1.expressions.options.if.1.value', [['value' => 'paris', 'label' => 'Paris']]);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['country' => 'gb', 'city' => ['paris']]])
        ->assertOk()->assertJsonPath('errors.city', 'The selected city is invalid.');
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['country' => 'gb', 'city' => ['london']]])
        ->assertOk()->assertJsonMissingPath('errors');
});

it('checks invalid fixed `Select` configuration without evaluating callbacks', function (Closure $configure): void {
    Panel::make('admin')->pages([Page::make('settings')->content([Form::make('form')->schema([$configure(Select::make('choice'))])])])->register();
})->with([
    'missing resolver callback' => [static fn (Select $select): Select => $select->searchable()->options(static fn (?string $search): array => [])],
    'missing resolver for paginated search' => [static fn (Select $select): Select => $select->options(static fn (int $page): never => throw new RuntimeException)],
    'missing search callback' => [static fn (Select $select): Select => $select->getOptionLabelsUsing(static fn (): array => [])],
])->throws(LogicException::class);

it('leaves callback settings unevaluated at startup and checks dynamically introduced selects', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Select::make('choice')->options(static fn (): never => throw new RuntimeException('Startup options ran'))
                ->multiple(static fn (): never => throw new RuntimeException('Startup multiple ran'))
                ->default(static fn (): never => throw new RuntimeException('Startup default ran'))
                ->selectablePlaceholder(static fn (): never => throw new RuntimeException('Startup clearable ran'))
                ->noOptionsMessage(static fn (): never => throw new RuntimeException('Startup message ran')),
        ]),
        Section::make('Dynamic')->schema(static fn (): array => [Select::make('invalid')->searchable()->options(static fn (?string $search): array => [])]),
    ])])->register();

    $this->withoutExceptionHandling()->get('/admin/settings');
})->throws(LogicException::class, 'A select must configure remote options() and getOptionLabelsUsing() together');

it('rejects a fixed `optionsLimit()` below 1 at startup', function (): void {
    $select = Select::make('owner')->optionsLimit(0);

    Panel::make('admin')->pages([Page::make('settings')->content([Form::make('form')->schema([$select])])])->register();
})->throws(LogicException::class, 'optionsLimit() must be a positive integer');

it('rejects fixed item counts no selection satisfies at startup', function (Select $select, string $message): void {
    expect(static fn () => Panel::make('admin')->pages([Page::make('settings')->content([Form::make('form')->schema([$select])])])->register())
        ->toThrow(LogicException::class, $message);
})->with([
    'negative minimum' => [fn (): Select => Select::make('tags')->multiple()->minItems(-1), 'minItems() must be a non-negative integer'],
    'zero maximum' => [fn (): Select => Select::make('tags')->multiple()->maxItems(0), 'maxItems() must be a positive integer'],
    'minimum above maximum' => [fn (): Select => Select::make('tags')->multiple()->minItems(3)->maxItems(2), 'minItems() must not be greater than maxItems()'],
]);

it('protects search methods with field and ancestor visibility and disabling', function (bool $hidden, bool $disabled, bool $ancestor, int $status): void {
    $select = Select::make('owner')->searchable()->options(static fn (?string $search): array => $search === null ? [] : ['1' => 'Ada'])->getOptionLabelsUsing(static fn (): array => ['1' => 'Ada']);
    $component = $ancestor ? Section::make('Container')->key('container')->schema([$select]) : $select;
    $component->hidden($hidden)->disabled($disabled);
    Panel::make('admin')->pages([Page::make('settings')->content([Form::make('form')->schema([$component])])])->register();

    $this->postJson('/admin/settings', [
        'component' => $ancestor ? 'form.container.owner' : 'form.owner', 'method' => 'search', 'arguments' => ['search' => 'Ada'],
    ])->assertStatus($status);
})->with([
    'hidden field' => [true, false, false, 404],
    'disabled field read' => [false, true, false, 200],
    'hidden ancestor' => [true, false, true, 404],
    'disabled ancestor read' => [false, true, true, 200],
]);

it('rejects a fixed group inside a group at startup', function (): void {
    $select = Select::make('status')->options(['Outer' => [SelectOption::group('Inner', ['draft' => 'Draft'])]]);

    Panel::make('admin')->pages([Page::make('settings')->content([Form::make('form')->schema([$select])])])->register();
})->throws(LogicException::class, 'Groups cannot contain groups');

it('sends option groups and validates their options like any other', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        })->schema([
            Select::make('nested')->options(['top' => 'Top', 'In process' => ['draft' => 'Draft', 'review' => 'Review']])
                ->disableOptionWhen(static fn (string $value): bool => $value === 'review'),
            Select::make('grouped')->options([SelectOption::group('Reviewed', ['published' => 'Published', SelectOption::make('rejected', 'Rejected')->disabled()])]),
            Select::make('field')->options(['Fields' => ['label' => 'Label', 'name' => 'Name']])->submitted(false),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.options', [
            ['value' => 'top', 'label' => 'Top'],
            ['label' => 'In process', 'options' => [['value' => 'draft', 'label' => 'Draft'], ['value' => 'review', 'label' => 'Review', 'disabled' => true]]],
        ])
        ->assertJsonPath('props.page.schema.0.schema.1.props.options.0.label', 'Reviewed')
        ->assertJsonPath('props.page.schema.0.schema.2.props.options', [['label' => 'Fields', 'options' => [['value' => 'label', 'label' => 'Label'], ['value' => 'name', 'label' => 'Name']]]])
        ->assertJsonPath('props.page.schema.0.schema.1.props.options.0.options.1', ['value' => 'rejected', 'label' => 'Rejected', 'disabled' => true]);

    foreach (['review', 'In process'] as $invalid) {
        $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['nested' => $invalid, 'grouped' => 'published']])
            ->assertOk()->assertJsonPath('errors.nested', 'The selected nested is invalid.');
    }

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['nested' => 'draft', 'grouped' => 'rejected']])
        ->assertOk()->assertJsonPath('errors.grouped', 'The selected grouped is invalid.');

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['nested' => 'draft', 'grouped' => 'published']])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['nested' => 'draft', 'grouped' => 'published']);
});

it('keeps option record keys as values in named groups', function (): void {
    $select = Select::make('field')->options([
        'Fields' => ['value' => 'Value', 'label' => 'Label'],
        'Settings' => ['options' => 'Options', 'disabled' => 'Disabled'],
    ]);

    expect($select->getOptions(new Context(Request::create('/'))))->toBe([
        ['label' => 'Fields', 'options' => [['value' => 'value', 'label' => 'Value'], ['value' => 'label', 'label' => 'Label']]],
        ['label' => 'Settings', 'options' => [['value' => 'options', 'label' => 'Options'], ['value' => 'disabled', 'label' => 'Disabled']]],
    ]);
});

it('accepts option and group records in lists and expressions', function (): void {
    $context = new Context(Request::create('/'));
    $options = [
        ['value' => 'draft', 'label' => 'Draft'],
        ['label' => 'Reviewed', 'options' => [['value' => 'published', 'label' => 'Published', 'disabled' => true]]],
    ];
    $select = Select::make('status')->options($options);

    expect($select->getOptions($context))->toBe($options);

    $select->options(Expression::when(Expression::state('status')->is('draft'), then: [], otherwise: [
        SelectOption::make('draft', 'Draft'),
        SelectOption::group('Reviewed', [SelectOption::make('published', 'Published')->disabled()]),
    ]));

    expect($select->getOptions($context))->toBe($options);
});

it('reads sibling choices once across flat and grouped options', function (): void {
    $select = new class('role') extends Select
    {
        public int $reads = 0;

        public function getSiblingRepeaterItemStates(Context $context): array
        {
            $this->reads++;

            return ['members.first.role' => 'editor', 'members.second.role' => 'owner'];
        }
    };
    $select->disableOptionsWhenSelectedInSiblingRepeaterItems()->options(['owner' => 'Owner', 'Staff' => ['editor' => 'Editor'], 'guest' => 'Guest']);

    expect($select->getOptions(new Context(Request::create('/'))))->toBe([
        ['value' => 'owner', 'label' => 'Owner', 'disabled' => true],
        ['label' => 'Staff', 'options' => [['value' => 'editor', 'label' => 'Editor', 'disabled' => true]]],
        ['value' => 'guest', 'label' => 'Guest'],
    ])->and($select->reads)->toBe(1);
});

it('labels enum options and accepts only enum cases', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['status' => SelectTestStatus::Published, 'priority' => SelectTestPriority::High])->submitUsing(static fn (): null => null)->schema([
            Select::make('status')->options(SelectTestStatus::class),
            Select::make('subset')->enum(SelectTestStatus::class)->options(['draft' => 'Draft', 'archived' => 'Archived']),
            Select::make('priority')->options(SelectTestPriority::class)->submitted(false),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.options', [['value' => 'draft', 'label' => 'Draft post'], ['value' => 'published', 'label' => 'Published']])
        ->assertJsonPath('props.page.schema.0.props.state.status', 'published')
        ->assertJsonPath('props.page.schema.0.props.state.priority', 'High');

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['status' => 'Draft', 'subset' => 'archived']])
        ->assertOk()
        ->assertJsonPath('errors.status', 'The selected status is invalid.')
        ->assertJsonPath('errors.subset', 'The selected subset is invalid.');

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => ['status' => 'published', 'subset' => 'draft']])
        ->assertOk()->assertJsonMissingPath('errors');
});

it('submits typed option values after validation, keeps array keys as text and resolves server-searched choices once', function (): void {
    $submitted = null;
    $resolved = 0;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['priority' => SelectTestPriority::Low, 'replaced' => true])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        })->schema([
            Select::make('priority')->options(SelectTestPriority::class),
            Select::make('subset')->enum(SelectTestStatus::class)->options(['draft' => 'Draft']),
            Select::make('rate')->options([SelectOption::make(1.5, 'Reduced'), SelectOption::make(true, 'Yes')])->multiple(),
            Select::make('size')->options(['Small' => [1 => 'One'], 'Large' => [SelectOption::make(10, 'Ten')]])
                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        $fail('Rules read text.');
                    }
                })
                ->submitUsing(static fn (int $state): int => $state * 2),
            Select::make('replaced')->boolean()->options(['1' => 'One', 'yes' => 'Yes']),
            Select::make('restored')->options(['yes' => 'Yes'])->boolean(),
            Select::make('plain')->options([7 => 'Seven', 'Grouped' => [8 => 'Eight'], SelectOption::group('Made', [9 => 'Nine'])])->multiple(),
            Select::make('duplicate')->options([SelectOption::make(1, 'One')->disabled(), SelectOption::make('1', 'Text one')]),
            Select::make('conditional')->options([SelectOption::make(1, 'One'), SelectOption::make('1', 'Text one')])->disableOptionWhen(static fn (string $label): bool => $label === 'One'),
            Select::make('owner')
                ->searchable()->options(static fn (?string $search): array => [])
                ->getOptionLabelsUsing(function (array $values) use (&$resolved): array {
                    $resolved++;

                    return [SelectOption::make(7, 'Ada')];
                }),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.priority', 'Low')
        ->assertJsonPath('props.page.schema.0.props.state.replaced', 'true')
        ->assertJsonPath('props.page.schema.0.schema.2.props.options', [['value' => '1.5', 'label' => 'Reduced'], ['value' => 'true', 'label' => 'Yes']]);

    $resolved = 0;
    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'priority' => 'High', 'subset' => 'draft', 'rate' => ['true', '1.5'], 'size' => '10', 'replaced' => '1', 'restored' => '0', 'plain' => ['7', '8', '9'], 'duplicate' => '1', 'conditional' => '1', 'owner' => '7',
    ]])->assertOk()->assertJsonMissingPath('errors');

    expect($submitted)->toBe([
        'priority' => SelectTestPriority::High, 'subset' => SelectTestStatus::Draft, 'rate' => [true, 1.5], 'size' => 20,
        'replaced' => '1', 'restored' => false, 'plain' => ['7', '8', '9'], 'duplicate' => '1', 'conditional' => '1', 'owner' => 7,
    ])->and($resolved)->toBe(1);
});

it('renders a server-searched select when the form state holds a value that cannot be serialized', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['owner' => 7, 'callback' => static fn (): int => 1])->schema([
            Hidden::make('callback'),
            Select::make('owner')
                ->searchable()->options(static fn (?string $search): array => [])
                ->getOptionLabelsUsing(static fn (): array => [SelectOption::make(7, 'Ada')]),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.optionLabels', ['7' => 'Ada']);
});

it('looks up a bounded number of unique labels for a repeater item snapshot, which skips validation', function (): void {
    $lookups = [];
    $snapshot = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => ['ada' => ['owners' => []]]])->schema([
            Repeater::make('members')
                ->extraItemActions([
                    Action::make('snapshot')->action(function (Context $context) use (&$snapshot): void {
                        $snapshot = $context->getParentRepeaterItemStateSnapshot();
                    }),
                ])
                ->schema([
                    Select::make('owners')->multiple()
                        ->searchable()->options(static fn (?string $search): array => [])
                        ->getOptionLabelsUsing(function (array $values) use (&$lookups): array {
                            $lookups[] = $values;

                            return [SelectOption::make(7, 'Ada')];
                        }),
                ]),
        ]),
    ])])->register();

    $lookups = [];
    $this->postJson('/admin/settings', ['component' => 'form.members.ada.@extraItemActions.snapshot', 'method' => 'action', 'state' => [
        'members' => ['ada'], 'members.ada.owners' => ['7', '7', ...array_map(strval(...), range(8, 200))],
    ]])->assertOk();

    expect($lookups)->not->toBeEmpty()->each->toBe(['7', ...array_map(strval(...), range(8, 106))])
        ->and($snapshot['owners'][0])->toBe(7);
});

it('removes an option chosen in one repeater item from the same select in the others with `fixIndistinctState()`', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Repeater::make('members')->schema([
                Select::make('role')->options(['1' => 'Owner', '2' => 'Editor'])->fixIndistinctState(),
                Select::make('topics')->multiple()->options(['news' => 'News', 'guides' => 'Guides', 'tips' => 'Tips'])->fixIndistinctState(),
                Select::make('team')->options(['a' => 'A'])->fixIndistinctState(static fn (): bool => false),
            ]),
        ]),
    ])])->register();

    $update = fn (string $updated, array $state) => $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => [$updated],
        'state' => ['members' => ['a', 'b', 'c'], ...$state],
    ])->assertOk()->json('state');

    // The response holds only the values that changed. Item `c` holds the integer 1, which matches the chosen '1'.
    expect($update('members.a.role', ['members.a.role' => '1', 'members.b.role' => '1', 'members.c.role' => 1]))
        ->toMatchArray(['members.b.role' => null, 'members.c.role' => null])->not->toHaveKey('members.a.role');
    expect($update('members.a.role', ['members.a.role' => '2', 'members.b.role' => '1']))->not->toHaveKey('members.b.role');
    expect($update('members.a.topics', ['members.a.topics' => ['news', 'tips'], 'members.b.topics' => ['guides', 'news'], 'members.c.topics' => ['tips']]))
        ->toMatchArray(['members.b.topics' => ['guides'], 'members.c.topics' => []])->not->toHaveKey('members.a.topics');
    expect($update('members.a.team', ['members.a.team' => 'a', 'members.b.team' => 'a']))->not->toHaveKey('members.b.team');
});

it("disables options chosen in the repeater's other items alongside `disableOptionWhen()`", function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => [
            'a' => ['roles' => ['1', '2']],
            'b' => ['roles' => ['2']],
            'c' => ['roles' => []],
        ]])->schema([
            Repeater::make('members')->schema([
                Select::make('roles')->multiple()
                    ->options(['1' => 'Owner', '2' => 'Editor', '3' => 'Viewer', '4' => 'Guest'])
                    ->disableOptionWhen(static fn (string $value): bool => $value === '4')
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
            ]),
            Repeater::make('teams')->schema([Select::make('lead')->options(['1' => 'Owner'])->disableOptionsWhenSelectedInSiblingRepeaterItems()]),
        ]),
    ])])->register();

    $page = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk();
    // Only reordering leaves every item's sibling choices unchanged.
    expect($page->json('props.page.schema.0.props.localItems.fields.members.mode'))->toBe('reorder')
        ->and($page->json('props.page.schema.0.props.localItems.fields.teams.mode'))->toBe('reorder');

    $items = $page->json('props.page.schema.0.schema.0.schema');
    $disabled = array_map(static fn (array $item): array => array_values(array_map(
        static fn (array $option): string => $option['value'],
        array_filter($item['schema'][0]['props']['options'], static fn (array $option): bool => $option['disabled'] ?? false),
    )), $items);

    // An item's own choices stay enabled, even when a sibling shares them.
    expect($disabled)->toBe([['4'], ['1', '4'], ['1', '2', '4']]);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'members' => ['a', 'b'], 'members.a.roles' => ['1'], 'members.b.roles' => ['1'],
    ]])->assertOk()->assertJsonPath('errors', [
        'members.a.roles' => 'The roles field has a duplicate value.',
        'members.b.roles' => 'The roles field has a duplicate value.',
    ]);
});
