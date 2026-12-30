<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Method;
use Illuminate\Http\Request;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

it('applies shared saving rules to the fields inside a custom component', function (): void {
    $layout = new class extends Component
    {
        public function getType(): string
        {
            return 'shipping-address';
        }
    };
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('order')->schema([
            $layout->key('delivery')->statePath('address')->schema([TextInput::make('city')->required()]),
            TextInput::make('note')->submitUsing(static fn (): never => throw new RuntimeException('Outside transform ran')),
            Action::make('save')->saveFormComponentOnly('delivery'),
        ])->submitUsing(static function (array $data) use (&$saved): void {
            if ($data['address']['city'] === 'Rome') {
                throw ValidationException::withMessages(['address.city' => 'Outside the delivery area.']);
            }

            $saved[] = $data;
        }),
    ])])->register();
    $request = ['component' => 'order.save', 'method' => 'action'];
    $this->postJson('/admin/settings', $request + ['state' => ['address.city' => 'Rome', 'note' => 'Draft']])
        ->assertOk()->assertJsonPath('validatedPaths', ['address.city'])->assertJsonMissingPath('savedPaths')
        ->assertJsonFragment(['address.city' => 'Outside the delivery area.']);
    $this->postJson('/admin/settings', $request + ['state' => ['address.city' => 'Paris', 'note' => 'Draft']])
        ->assertOk()->assertJsonPath('savedPaths', ['address.city']);
    expect($saved)->toBe([['address' => ['city' => 'Paris']]]);
});

it('cannot save a field through a slot of an excluded parent', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('order')->schema([
            TextInput::make('helper')->submitted(false)->belowContent(TextInput::make('title')),
            Action::make('save')->saveFormComponentOnly('helper.@belowContent.title'),
        ])->submitUsing(static fn (): never => throw new RuntimeException('Excluded field reached the handler.')),
    ])])->register();
    $this->postJson('/admin/settings', [
        'component' => 'order.save', 'method' => 'action', 'state' => ['title' => 'Excluded'],
    ])->assertUnprocessable();
});

it('customizes a fresh `submitAction()` with the form state and restores the default with `null`', function (): void {
    $form = Form::make('profile')
        ->schema([TextInput::make('name')->default('Asha')->live()])
        ->submitAction(static fn (Action $action): Action => $action->color('danger'))
        ->submitAction(static function (Action $action): void {
            $action->label(static fn (Action $component, Get $get): string => ucfirst($component->getKey()) . ' ' . $get('name'))->requiresConfirmation();
        })
        ->submitActionLabel('Save profile');

    Panel::make('admin')->pages([Page::make('settings')->content([
        $form,
        (clone $form)->key('other')->submitAction(false)->submitAction(null),
        (clone $form)->key('account')
            ->submitActionLabel(static fn (Form $component, Get $get): string => "Save {$component->getKey()} for {$get('name')}")
            ->submitAction(static fn (Action $action): Action => $action->color('success')),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.label', 'Submit Asha')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.submit', true)
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.surfaces.modal.props.heading', 'Submit Asha')
        ->assertJsonMissingPath('props.page.schema.0.schema.1.schema.0.props.color')
        ->assertJsonPath('props.page.schema.1.props.submitActionLabel', 'Save profile')
        ->assertJsonCount(1, 'props.page.schema.1.schema')
        ->assertJsonPath('props.page.schema.2.schema.1.schema.0.props.label', 'Save account for Asha');

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated',
        'state' => ['name' => 'Ben'], 'updated' => ['name'], 'old' => ['name' => 'Asha'],
    ])->assertOk()->assertJsonPath('schema.1.schema.0.props.label', 'Submit Ben');
});

it('targets each form from its `header()` and `footer()` callbacks after cloning', function (): void {
    $form = Form::make('profile')
        ->header(static fn (Form $component): Action => Action::make('publish')->submit($component->getKey()))
        ->footer(static fn (Form $component): Action => Action::make('save')->submit($component->getKey()))
        ->submitAction(false);

    Panel::make('admin')->pages([Page::make('settings')->content([
        $form,
        (clone $form)->key('account'),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.*.schema.0.schema.0.props.submit', ['profile', 'account'])
        ->assertJsonPath('props.page.schema.*.schema.1.schema.0.props.submit', ['profile', 'account']);
});

it('isolates the submit action label and feedback callbacks from each other and the form state', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')
            ->schema([TextInput::make('name')->default('Ada')])
            ->submitActionLabel(static function (Get $get, Set $set): string {
                $name = $get('name');
                $set('name', 'Grace');

                return "Save {$name}";
            })
            ->successNotification(static function (Get $get, Set $set): Notification {
                $name = $get('name');
                $set('name', 'Ben');

                return Notification::make()->title("Saved {$name}");
            })
            ->failureNotificationTitle(static fn (Get $get): string => "Could not save {$get('name')}"),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.submitActionLabel', 'Save Ada')
        ->assertJsonPath('props.page.schema.0.props.successNotification', ['title' => 'Saved Ada'])
        ->assertJsonPath('props.page.schema.0.props.failureNotification', ['title' => 'Could not save Ada'])
        ->assertJsonPath('props.page.schema.0.props.state.name', 'Ada');
});

it('defaults the success notification, lets the last setting win, and omits blank or removed notifications', function (): void {
    $forms = [
        Form::make('default'),
        Form::make('title')->successNotification(Notification::make()->title('Replaced'))->successNotificationTitle('Profile saved'),
        Form::make('notification')
            ->successNotificationTitle('Replaced')
            ->successNotification(Notification::make('profile')->title('Profile saved')->body('Ada is up to date.')->info()->persistent())
            ->failureNotificationTitle('Could not save your profile'),
        Form::make('direct')->submitDirectly(),
        Form::make('removed')->successNotification(null),
        Form::make('removed-title')->successNotificationTitle(null),
        Form::make('blank')->successNotificationTitle('')->failureNotificationTitle(''),
        Form::make('whitespace')->successNotificationTitle(" \t\n")->failureNotificationTitle(" \t\n"),
        Form::make('callback')->successNotificationTitle(static fn (): string => ' ')->failureNotification(static fn (): ?Notification => null),
        Form::make('expression')->successNotificationTitle(Expression::when(Expression::value(true)->is(true), then: '', otherwise: 'Saved')),
    ];
    $rendered = Schema::render($forms, new Context(Request::create('/')));

    expect($rendered[0]['props']['successNotification'])->toBe(['title' => 'Saved'])
        ->and($rendered[0]['props'])->not->toHaveKey('failureNotification')
        ->and($rendered[1]['props']['successNotification'])->toBe(['title' => 'Profile saved'])
        ->and($rendered[2]['props']['successNotification'])->toBe(['title' => 'Profile saved', 'body' => 'Ada is up to date.', 'status' => 'info', 'id' => 'profile', 'persistent' => true])
        ->and($rendered[2]['props']['failureNotification'])->toBe(['title' => 'Could not save your profile']);

    foreach (array_slice($rendered, 3) as $form) {
        expect($form['props'])->not->toHaveKey('successNotification')
            ->not->toHaveKey('failureNotification');
    }
});

it('fills nested state, converts text values, and submits only declared fields as an array', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')
            ->fillUsing(function (array $arguments) use (&$saved): array {
                expect($arguments)->toBe([]);

                return $saved;
            })
            ->submitActionLabel(static fn (Context $context): string => $context->get('name') ?: 'Create')
            ->submitUsing(function (Context $context, array $data, array $arguments) use (&$saved): void {
                expect($context->state->all())->toBe($data)
                    ->and($arguments)->toBe(['data' => 'untrusted', 'context' => 'untrusted']);
                $saved = $data;
            })
            ->schema([
                TextInput::make('name')->default(42)->required(),
                Section::make('Address')->statePath('address')->schema([
                    TextInput::make('city')->default(static fn (Context $context): string => $context->get('../name') . ' city'),
                ]),
                TextInput::make('optional')->default('fallback'),
                TextInput::make('flag')->default(false),
            ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['name' => '42', 'address.city' => '42 city', 'optional' => 'fallback', 'flag' => 'false'])
        ->assertJsonPath('props.page.schema.0.props.submitActionLabel', '42');

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'arguments' => ['data' => 'untrusted', 'context' => 'untrusted'],
        'state' => ['name' => 'Dan', 'address.city' => 'York', 'optional' => '', 'flag' => 'true', 'admin' => true],
    ])->assertOk()->assertJsonPath('submitted.state.name', 'Dan');

    expect($saved)->toBe(['name' => 'Dan', 'address' => ['city' => 'York'], 'optional' => null, 'flag' => 'true']);
});

it('rejects nonempty `statePath()` on fields and forms while allowing an empty path', function (): void {
    foreach ([TextInput::make('title'), Repeater::make('rows'), Form::make('profile')] as $component) {
        expect($component->statePath(''))->toBe($component);
        expect(fn () => $component->statePath('ignored'))->toThrow(LogicException::class);
        expect($component->getStatePath())->toBe('');
    }
});

it('rejects `relationship()` on a form, which starts a fresh state boundary', function (): void {
    expect(static fn () => Form::make('profile')->relationship('profile'))
        ->toThrow(LogicException::class, 'Put the relationship on a layout inside the form.');
});

it('rejects children and schema callbacks on text inputs without evaluating them', function (): void {
    foreach ([[], Schema::make()] as $schema) {
        $field = TextInput::make('title');
        expect($field->schema($schema))->toBe($field);
        expect($field->getSchema()->getComponents())->toBe([]);
    }

    foreach ([[Text::make('Child')], Schema::make()->components([Text::make('Child')]), static fn (): never => throw new RuntimeException('Leaf schema evaluated')] as $schema) {
        expect(fn () => TextInput::make('title')->schema($schema))->toThrow(LogicException::class);
    }
});

it('renders scoped expressions on built-in and custom props and validates their current values', function (): void {
    $condition = Expression::state('/mode')->is('on');
    $custom = new class extends Component
    {
        public function getType(): string
        {
            return 'expression-card';
        }

        public function getProps(Context $context): array
        {
            return ['message' => $context->prop('message', Expression::when(Expression::state('../mode')->is('on'), then: 'Ready', otherwise: 'Waiting'), $this)];
        }
    };
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitActionLabel(Expression::when(Expression::state('mode')->isFilled(), then: 'Update', otherwise: 'Create'))->schema([
            TextInput::make('mode'),
            Section::make(Expression::when($condition, then: 'Contact details', otherwise: 'Optional details'))
                ->description(Expression::when($condition, then: 'Add an email', otherwise: ''))->key('details')->statePath('address')
                ->schema([
                    TextInput::make('contact')->label(Expression::when($condition, then: 'Email', otherwise: 'Phone'))
                        ->helperText(Expression::when($condition, then: 'Work email', otherwise: ''))
                        ->type(Expression::switch(Expression::state('/mode'), cases: [['on', 'email']], otherwise: 'tel'))
                        ->placeholder(Expression::when($condition, then: 'you@example.com', otherwise: ''))
                        ->prefix(Expression::when($condition, then: '@', otherwise: ''))->suffix(Expression::when($condition, then: '.com', otherwise: ''))
                        ->maxLength(Expression::when($condition, then: 40, otherwise: 0))->required($condition)
                        ->revealable($condition)->partiallyRenderAfterStateUpdated($condition)->live(),
                    Text::make(Expression::when(Expression::state('contact')->isFilled(), then: 'Entered', otherwise: 'Empty'))->key('status'),
                    $custom->key('custom'),
                ]),
            TextInput::make('fallback')->default(Expression::when(Expression::state('mode')->isFilled(), then: 'present', otherwise: 'absent')),
            TextInput::make('replaced')->label(Expression::when($condition, then: 'Old', otherwise: 'Older'))->label('Fixed')
                ->required(static fn (): never => throw new RuntimeException('Replaced callback ran'))->required(Expression::value(false)->isTrue()),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.submitActionLabel', 'Create')
        ->assertJsonPath('props.page.schema.0.props.state.fallback', 'absent')
        ->assertJsonPath('props.page.schema.0.schema.1.props.description', null)
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.maxLength', null)
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.expressions.required', ['eq' => [['state' => 'mode'], ['value' => 'on']]])
        ->assertJsonPath('props.page.schema.0.schema.1.schema.1.expressions.content.if.0.filled.state', 'address.contact')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.2.props.message', 'Waiting')
        ->assertJsonMissingPath('props.page.schema.0.schema.3.expressions.label');

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['mode'],
        'state' => ['mode' => 'on', 'address.contact' => 'invalid'],
    ])->assertOk()->assertJsonPath('schema.1.schema.0.props', [
        'name' => 'address.contact', 'label' => 'Email', 'helperText' => 'Work email', 'required' => true, 'disabled' => false,
        'live' => ['onBlur' => false, 'debounce' => null], 'type' => 'email', 'placeholder' => 'you@example.com',
        'prefix' => '@', 'suffix' => '.com', 'prefixIcon' => null, 'suffixIcon' => null, 'prefixIconColor' => 'gray', 'suffixIconColor' => 'gray',
        'inlinePrefix' => false, 'inlineSuffix' => false, 'maxLength' => 40, 'minLength' => null, 'inputMode' => null, 'autocomplete' => null,
        'autocapitalize' => null, 'readOnly' => false, 'datalist' => [], 'revealable' => true,
        'copyable' => false, 'copyMessage' => 'Copied',
        'minValue' => null, 'maxValue' => null, 'step' => null,
    ])->assertJsonPath('schema.1.schema.2.props.message', 'Ready');

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'state' => ['mode' => 'on', 'address.contact' => 'invalid'],
    ])->assertOk()->assertJsonStructure(['errors' => ['address.contact']]);
});

it('rejects bare operands in typed setters while accepting comparisons and typed branches', function (): void {
    foreach ([Expression::state('flag'), Expression::value(true), Expression::value('Label')] as $operand) {
        foreach (['hidden', 'visible', 'disabled', 'required', 'submitted', 'submittedWhenHidden', 'submittedWhenDisabled', 'partiallyRenderAfterStateUpdated', 'partiallyRenderComponentsAfterStateUpdated', 'label', 'helperText', 'placeholder', 'prefix', 'suffix', 'prefixIcon', 'suffixIcon', 'prefixIconColor', 'suffixIconColor', 'inlinePrefix', 'inlineSuffix', 'type', 'email', 'numeric', 'length', 'maxLength', 'minLength', 'inputMode', 'autocomplete', 'autocapitalize', 'readOnly', 'revealable', 'minValue', 'maxValue', 'step'] as $setting) {
            expect(fn () => TextInput::make('contact')->{$setting}($operand))->toThrow(TypeError::class);
        }

        expect(fn () => Form::make('profile')->submitActionLabel($operand))->toThrow(TypeError::class)
            ->and(fn () => Section::make($operand))->toThrow(TypeError::class)
            ->and(fn () => Text::make($operand))->toThrow(TypeError::class);
    }

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('flag')->default('yes'),
            TextInput::make('contact')->required(Expression::state('flag')->is('yes'))
                ->hidden(Expression::state('flag')->isTrue())
                ->label(Expression::when(Expression::state('flag')->isFilled(), then: 'Contact', otherwise: 'Fallback')),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.label', 'Contact')
        ->assertJsonPath('props.page.schema.0.schema.1.props.required', true)
        ->assertJsonPath('props.page.schema.0.schema.1.hiddenWhen', ['eq' => [['state' => 'flag'], ['value' => true]]]);
    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'state' => ['flag' => 'yes', 'contact' => ''],
    ])->assertOk()->assertJsonStructure(['errors' => ['contact']])->assertJsonMissingPath('submitted');
});

it('treats Classic\'s `step(\'any\')` as no step and rejects other text', function (): void {
    $context = new Context(Request::create('/'));

    expect(TextInput::make('price')->numeric()->step(0.01)->step('any')->getStep($context))->toBeNull()
        ->and(fn () => TextInput::make('price')->numeric()->step('0.01'))->toThrow(LogicException::class);
});

it('rejects an invalid fixed `telRegex()` at startup', function (): void {
    expect(fn () => TextInput::make('phone')->tel()->telRegex('/^(/')->validate())->toThrow(LogicException::class, 'telRegex()')
        ->and(fn () => TextInput::make('phone')->tel()->telRegex('/^[0-9]+$/D')->validate())->not->toThrow(LogicException::class);
});

it('reports an invalid `telRegex()` callback when resolving the phone rules', function (): void {
    $field = TextInput::make('phone')->tel()->telRegex(static fn (): string => '/^(/');
    $field->validate();

    expect(fn () => $field->getRules(new Context(Request::create('/'))))->toThrow(LogicException::class, 'telRegex()');
});

it('renders and validates text fields using overridden length getters', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            new class('name') extends TextInput
            {
                public function getMinLength(Context $context): ?int
                {
                    return 2;
                }
            },
            new class('bio') extends Textarea
            {
                public function getMaxLength(Context $context): ?int
                {
                    return 3;
                }
            },
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.minLength', 2)
        ->assertJsonPath('props.page.schema.0.schema.1.props.maxLength', 3);

    $request = ['component' => 'profile', 'method' => 'submit'];
    $this->postJson('/admin/settings', [...$request, 'state' => ['name' => 'A', 'bio' => "A\nBC"]])
        ->assertOk()->assertJsonStructure(['errors' => ['name', 'bio']]);
    $this->postJson('/admin/settings', [...$request, 'state' => ['name' => 'Al', 'bio' => "A\nB"]])
        ->assertOk()->assertJsonStructure(['submitted']);
});

it('isolates `length()` callback writes from `submitted()`', function (): void {
    $saved = null;

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('post')->schema([
            TextInput::make('status'),
            Textarea::make('summary')
                ->length(static function (Set $set): int {
                    $set('status', 'published');

                    return 3;
                })
                ->submitted(static fn (Get $get): bool => $get('status') === 'published'),
        ])->submitUsing(static function (array $data) use (&$saved): void {
            $saved = $data;
        }),
    ])])->register();

    $request = ['component' => 'post', 'method' => 'submit'];
    $this->postJson('/admin/settings', [...$request, 'state' => ['status' => 'draft', 'summary' => 'AB']])
        ->assertOk()->assertJsonStructure(['errors' => ['summary']]);
    $this->postJson('/admin/settings', [...$request, 'state' => ['status' => 'draft', 'summary' => "A\nB"]])
        ->assertOk()->assertJsonStructure(['submitted']);

    expect($saved)->toBe(['status' => 'draft']);
});

it('cleans defaults and hook writes once before validation without replacing the raw field value', function (): void {
    $calls = 0;
    $saved = [];

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('mode')->live()->afterStateUpdated(static fn (Set $set) => $set('name', '# Ada #')),
            TextInput::make('name')->stripCharacters(static function (Get $get) use (&$calls): string {
                $calls++;

                return $get('mode') === 'on' ? '#' : '-';
            })->trim()->length(3)->submitUsing(static fn (string $state, string $rawState): string => $state . ':' . $rawState),
            TextInput::make('code')->default(' AB-CD ')->fillUsing(static fn (string $rawState): string => $rawState)->stripCharacters('-')->trim()->length(4),
            TextInput::make('literal')->default(' # ')->trim()->trim(false)->stripCharacters('#')->stripCharacters(null),
            TextInput::make('price')->numeric()->stripCharacters(['$', ','])->submitUsing(static fn (string $state, string $rawState): array => [$state, $rawState]),
        ])->submitUsing(static function (array $data) use (&$saved): void {
            $saved = $data;
        }),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'state' => ['mode' => 'on', 'price' => '$1,200.00'], 'updated' => ['mode'], 'old' => ['mode' => 'off'],
    ])->assertOk()->assertJsonPath('state.name', '# Ada #');

    expect($saved)->toMatchArray(['name' => 'Ada:# Ada #', 'code' => 'ABCD', 'literal' => ' # ', 'price' => ['1200', '$1,200.00']])
        ->and($calls)->toBe(1);

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'state' => ['price' => '$10,000,000,000,000,001'],
    ])->assertOk()->assertJsonPath('errors.price', 'The price field must not have more than 15 significant digits.');
});

it('checks all significant digits for `distinct()` and `length()` on formatted numbers', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('prices')->schema([
            TextInput::make('code')->numeric()->stripCharacters('$')->length(14)->validationMessages(['digits' => 'Use :digits digits.']),
            Repeater::make('rows')->schema([TextInput::make('price')->numeric()->stripCharacters('$')->distinct()]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'prices', 'method' => 'submit', 'state' => [
            'code' => '$12345678901234.1', 'rows' => ['a', 'b'],
            'rows.a.price' => '$1.00000000000001', 'rows.b.price' => '$1.00000000000002',
        ],
    ])->assertOk()->assertJsonPath('errors', ['code' => 'Use 14 digits.']);
});

it('requires one selected boolean with `distinct()` only when there are siblings', function (): void {
    $primary = new class('primary') extends Field
    {
        public function getType(): string
        {
            return 'toggle';
        }
    };

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('team')->schema([Repeater::make('members')->schema([$primary->required()->distinct()])]),
    ])])->register();

    $submit = fn (array $state) => $this->postJson('/admin/settings', ['component' => 'team', 'method' => 'submit', 'state' => $state])->assertOk();
    $submit(['members' => ['a'], 'members.a.primary' => false])->assertJsonMissingPath('errors');
    $submit(['members' => ['a', 'b'], 'members.a.primary' => true, 'members.b.primary' => false])->assertJsonMissingPath('errors');
    $submit(['members' => ['a', 'b'], 'members.a.primary' => false, 'members.b.primary' => false])->assertJsonPath('errors', [
        'members.a.primary' => 'At least one primary field must be selected.',
        'members.b.primary' => 'At least one primary field must be selected.',
    ]);
});

it('rejects non-boolean expression results instead of coercing protected-state flags', function (): void {
    $context = new Context(Request::create('/'));
    $expression = Expression::when(Expression::all(), then: 'yes', otherwise: 'no');

    foreach (['hidden' => 'isHidden', 'disabled' => 'isDisabled', 'required' => 'isRequired', 'submitted' => 'isSubmitted', 'submittedWhenHidden' => 'isSubmittedWhenHidden', 'submittedWhenDisabled' => 'isSubmittedWhenDisabled', 'partiallyRenderAfterStateUpdated' => 'getComponentsToPartiallyRenderAfterStateUpdated'] as $setter => $getter) {
        $field = TextInput::make('contact')->{$setter}($expression);

        expect(fn () => $field->{$getter}($context))->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
    }

    foreach (['required', 'revealable', 'copyable', 'readOnly', 'inlinePrefix', 'inlineSuffix'] as $setting) {
        $field = TextInput::make('contact')->{$setting}($expression);

        expect(fn () => $field->getProps($context))->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
    }

    foreach (['email', 'numeric', 'integer', 'password', 'tel', 'url'] as $shortcut) {
        expect(fn () => TextInput::make('contact')->{$shortcut}($expression))->toThrow(LogicException::class);
    }

    foreach (['addable' => 'add', 'addBetween' => 'add', 'reorderable' => 'reorder', 'deletable' => 'delete', 'cloneable' => 'clone'] as $setting => $method) {
        $field = Repeater::make('members')->{$setting}($expression);
        $context->set('members', ['kept' => ['name' => 'Ada']]);
        $arguments = ['item' => 'kept', 'items' => ['kept'], ...($setting === 'addBetween' ? ['after' => 'kept'] : [])];

        expect(fn () => $field->getMethods()[$method]->call($context, $arguments, $field))
            ->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
        expect(fn () => in_array($setting, ['deletable', 'cloneable'], true)
            ? $field->getItemProps($context->inside('members.kept'))
            : $field->getProps($context))
            ->toThrow(LogicException::class, 'A boolean setting expression must return a boolean.');
    }
});

it('keeps expression-disabled live fields reactive while enforcing inherited server protection', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('mode'),
            Section::make('Details')->key('details')->disabled(Expression::state('mode')->is('locked'))->schema([
                TextInput::make('name')->default('Server')->live()->disabled(Expression::state('mode')->is('own'))->submittedWhenDisabled(),
                TextInput::make('fixed')->default('Fixed')->disabled()->live(),
            ]),
        ])->submitUsing(static fn (array $data): never => throw ValidationException::withMessages($data)),
    ])])->register();

    $response = $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['mode'],
        'state' => ['mode' => 'locked', 'name' => 'forged'],
    ])->assertOk()->assertJsonPath('schema.1.schema.0.props.disabled', true)
        ->assertJsonPath('schema.1.schema.0.props.live.onBlur', false)
        ->assertJsonPath('schema.1.schema.1.props.live', null)
        ->assertJsonMissingPath('schema.1.schema.1.expressions.disabled');
    expect($response->json('schema.1.schema.0.expressions.disabled'))->toBe(['any' => [
        ['eq' => [['state' => 'mode'], ['value' => 'locked']]],
        ['eq' => [['state' => 'mode'], ['value' => 'own']]],
    ]]);

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'state' => ['mode' => 'locked', 'name' => 'forged'],
    ])->assertOk()->assertJsonPath('errors.name', 'Server');
});

it('uses expression visibility for hooks and methods and validates hidden values that opt into submission', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('mode'),
            TextInput::make('contact')->email()->required()->hidden(Expression::state('mode')->is('hidden'))
                ->submittedWhenHidden(Expression::state('mode')->isFilled())
                ->methods(['peek' => Method::make(static fn (): string => 'read')])
                ->afterStateUpdated(static fn (Set $set) => $set('log', 'ran')),
            TextInput::make('log'),
        ]),
    ])])->register();

    $input = ['mode' => 'hidden', 'contact' => 'invalid', 'log' => ''];
    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['contact'], 'state' => $input,
    ])->assertOk()->assertJsonMissingPath('state.log');
    $this->postJson('/admin/settings', [
        'component' => 'profile.contact', 'method' => 'peek', 'state' => $input,
    ])->assertNotFound();
    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'state' => $input,
    ])->assertOk()->assertJsonStructure(['errors' => ['contact']]);

    $input['mode'] = 'shown';
    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['contact'], 'state' => $input,
    ])->assertOk()->assertJsonPath('state.log', 'ran');
});

it('lets a disabled form, or one inside a disabled component, read only its initial values and never write', function (string $disabled): void {
    $hooks = 0;
    $writes = 0;
    $form = Form::make('profile')->fillUsing(static fn (): array => ['name' => 'Ada', 'role' => 'admin'])
        ->submitUsing(function () use (&$writes): void {
            $writes++;
        })
        ->schema([
            TextInput::make('name')->afterStateUpdated(function () use (&$hooks): void {
                $hooks++;
            }),
            TextInput::make('role')->hidden(),
            Section::make('Extra')->key('extra')->schema(static fn (Context $context): array => $context->get('role') === 'forged' ? [TextInput::make('extra')] : []),
            Text::make('Tools')->key('tools')->methods([
                'peek' => Method::make(static function (Context $context): array {
                    $read = [$context->get('name'), $context->get('role'), $context->get('extra')];
                    $context->set('name', 'changed by a read');

                    return $read;
                }),
                'rename' => Method::write(function (Context $context) use (&$writes): void {
                    $writes++;
                    $context->set('name', 'Grace');
                }),
            ]),
        ]);
    $page = match ($disabled) {
        'form' => [$form->disabled()],
        'ancestor' => [Section::make('Outer')->disabled()->schema([$form])],
    };
    Panel::make('admin')->pages([Page::make('settings')->content($page), Page::make('hidden')->content([Section::make('Outer')->hidden()->schema([clone $form])])])->register();

    $forged = ['name' => 'forged', 'role' => 'forged', 'extra' => 'forged'];
    $this->postJson('/admin/settings', ['component' => 'profile.tools', 'method' => 'peek', 'updated' => ['name'], 'state' => $forged])
        ->assertOk()->assertExactJson(['result' => ['Ada', 'admin', null]]);
    $this->postJson('/admin/settings', ['component' => 'profile.tools', 'method' => 'rename', 'updated' => ['name'], 'state' => $forged])->assertForbidden();
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['name'], 'state' => $forged])->assertForbidden();
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => $forged])->assertForbidden();
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'missing', 'state' => $forged])->assertNotFound();
    $this->postJson('/admin/hidden', ['component' => 'profile.tools', 'method' => 'peek', 'state' => $forged])->assertNotFound();

    expect($hooks)->toBe(0)->and($writes)->toBe(0);
})->with(['form', 'ancestor']);

it('injects scoped utilities into fills, settings, hooks, transforms and submit handlers', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')
            ->fillUsing(static fn (Request $http): array => ['address' => ['city' => $http->header('X-City', 'Paris')]])
            ->submitUsing(function (array $data, Form $form) use (&$saved): void {
                expect($form->getKey())->toBe('profile');
                $saved = $data;
            })
            ->schema([
                Section::make('Address')->statePath('address')->schema([
                    TextInput::make('city')
                        ->fillUsing(static fn (): never => throw new RuntimeException('Replaced fill ran'))
                        ->fillUsing(static function (mixed $state, Set $write): string {
                            $write('../summary', 'Must stay isolated');

                            return '[' . $state . ']';
                        })
                        ->placeholder(static function (Set $write): string {
                            $write('city', 'Must stay isolated');

                            return 'Choose a city';
                        })
                        ->afterStateUpdated(static function ($state, Set $write, $old): void {
                            $write('../summary', $old . ' to ' . $state);
                        })
                        ->submitUsing(static fn (): never => throw new RuntimeException('Replaced submit ran'))
                        ->submitUsing(static fn ($state, Get $read): string => strtoupper($state) . ':' . $read('../summary')),
                ]),
                TextInput::make('summary'),
            ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true', 'X-City' => 'Lyon'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['address.city' => '[Lyon]', 'summary' => '']);
    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['address.city' => 'York'], 'updated' => ['address.city'], 'old' => ['address.city' => 'Paris'],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect($saved)->toBe(['address' => ['city' => 'YORK:Paris to York'], 'summary' => 'Paris to York']);
});

it('preserves overflowing numeric fills instead of producing unencodable state', function (): void {
    $value = str_repeat('9', 400);
    Panel::make('admin')->pages([Page::make('numbers')->content([
        Form::make('numbers')->schema([
            TextInput::make('amount')->numeric()->default($value),
            TextInput::make('quantity')->integer()->default('-' . $value),
        ]),
    ])])->register();

    $this->get('/admin/numbers', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['amount' => $value, 'quantity' => '-' . $value]);
});

it('applies native size rules to numeric values instead of their character counts', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('numbers')->content([
        Form::make('numbers')->schema([
            TextInput::make('amount')->numeric()->rules(['min:5', 'max:20']),
            TextInput::make('quantity')->integer()->rules(['min:5', 'max:20']),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $this->postJson('/admin/numbers', [
        'component' => 'numbers', 'method' => 'submit', 'state' => ['amount' => 10, 'quantity' => 10],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect($submitted)->toBe(['amount' => '10', 'quantity' => 10]);

    foreach ([4, 21] as $value) {
        $submitted = null;
        $this->postJson('/admin/numbers', [
            'component' => 'numbers', 'method' => 'submit', 'state' => ['amount' => $value, 'quantity' => $value],
        ])->assertOk()->assertJsonStructure(['errors' => ['amount', 'quantity']]);

        expect($submitted)->toBeNull();
    }
});

it('preserves source objects for custom `toBrowser()` conversions', function (): void {
    $field = new class('email') extends TextInput
    {
        public function toBrowser(Context $context, mixed $value): mixed
        {
            return $value instanceof stdClass ? $value->address : parent::toBrowser($context, $value);
        }
    };
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')
            ->fillUsing(static fn (): array => ['email' => (object) ['address' => 'ada@example.com']])
            ->schema([$field]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.email', 'ada@example.com');
});

it('checks custom collection defaults before `fillUsing()` and defers them to the server', function (): void {
    $field = new class('tasks') extends Field
    {
        public function getType(): string
        {
            return 'tasks';
        }

        public function getItemSchema(?Context $context = null): Schema
        {
            return Schema::make();
        }

        public function supportsLocalItems(bool $fromState): bool
        {
            return true;
        }

        public function hasFixedItemControls(): bool
        {
            return true;
        }
    };
    $field->default([[], []])->fillUsing(static fn (): never => throw new LogicException('Unexpected fill.'));
    $form = Form::make('edit')->maxItemsForProcessing(2)->schema([Repeater::make('teams')->schema([$field])]);
    $render = static fn (): array => Schema::render([$form], new Context(Request::create('/')))[0];
    expect($render)->toThrow(LogicException::class, 'The form may not have more than 2 items.');

    $form->fillUsing(static fn (): array => ['teams' => []]);
    expect($render()['props']['localItems']['fields']->teams['mode'])->toBe('copy');
});

it('keeps custom collection item types and props separate from repeater actions while protecting item identity', function (): void {
    $field = new class('tasks') extends Field
    {
        public function getType(): string
        {
            return 'tasks';
        }

        public function getItemSchema(?Context $context = null): ?Schema
        {
            return $this->getSchema($context);
        }

        public function getItemIdentity(): ?string
        {
            return '_record';
        }

        public function getItemType(): string
        {
            return 'task';
        }

        public function getItemProps(Context $context): array
        {
            return [
                'item' => $context->prop('item', Expression::when(Expression::all(), 'ignored', 'other')),
                'done' => $context->prop('done', Expression::state('status')->is('done')),
            ];
        }
    };
    $form = Form::make('edit')->fillUsing(static fn (): array => ['tasks' => ['first' => ['_record' => 5, 'status' => 'done']]])
        ->schema([$field->schema([TextInput::make('status')])]);
    $node = Schema::render([$form], new Context(Request::create('/')))[0];
    $item = $node['schema'][0]['schema'][0];
    expect($node['props']['state']->{'tasks.first._record'})->toBe(5)
        ->and($item['type'])->toBe('task')
        ->and($item['key'])->toBe('edit.tasks.first')
        ->and((array) $item['expressions'])->toBe(['done' => Expression::state('status')->is('done')->toArray('tasks.first')])
        ->and((array) $item['props'])->toBe(['item' => 'first', 'done' => true]);
});

it('refreshes a nested collection when a custom field builds its item schema from context', function (): void {
    $teams = new class('teams') extends Field
    {
        public function getType(): string
        {
            return 'teams';
        }

        public function hasDynamicSchema(): bool
        {
            return true;
        }

        public function getItemSchema(?Context $context = null): Schema
        {
            return Schema::make()->components($context === null ? [] : [
                Repeater::make('members')->schema([TextInput::make('name')]),
            ]);
        }
    };
    $form = Form::make('edit')->schema([
        TextInput::make('mode')->live()->partiallyRenderComponentsAfterStateUpdated(['/teams.a.members.b']),
        $teams,
    ]);
    Panel::make('admin')->pages([Page::make('teams')->content([$form])])->register();

    $nodes = $this->postJson('/admin/teams', [
        'component' => 'edit', 'method' => 'afterStateUpdated', 'updated' => ['mode'],
        'state' => ['mode' => 'cards', 'teams' => ['a'], 'teams.a.members' => ['b'], 'teams.a.members.b.name' => 'Ada'],
    ])->assertOk()->assertJsonMissingPath('schema')->json('nodes');

    expect(array_keys($nodes))->toBe(['edit.teams.a.members']);
});

it('rejects custom simple collections with record identity during requests', function (string $method): void {
    $field = new class('tags') extends Field
    {
        public function getType(): string
        {
            return 'checklist';
        }

        public function getItemSchema(?Context $context = null): ?Schema
        {
            return $this->getSchema($context);
        }

        public function getSimpleItem(): ?string
        {
            return 'tag';
        }

        public function getItemIdentity(): ?string
        {
            return '_record';
        }
    };
    $field->schema([TextInput::make('tag')]);
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            Section::make('Dynamic')->schema(static fn (): array => [$field]),
        ]),
    ])])->register();
    $this->withoutExceptionHandling();

    expect(fn () => $method === 'GET'
        ? $this->get('/admin/settings', ['X-Inertia' => 'true'])
        : $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => ['tags' => ['0'], 'tags.0.tag' => 'news', 'tags.0._record' => 123]]))
        ->toThrow(LogicException::class, 'A simple collection cannot have item identity');
})->with(['GET', 'POST']);

it('keeps method arguments separate from contextual injections and reading methods isolated', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('name')->default('Studio')->methods([
                'preview' => Method::make(static function (array $arguments, TextInput $field, Set $write, Context $current, Get $read): array {
                    $write('name', 'Local preview');

                    return [$arguments['context'], $field->getName(), $read('name'), $current->request->path()];
                }),
                'rename' => Method::write(static function (Get $read, array $arguments, Set $write): string {
                    $write('name', $read('name') . $arguments['suffix']);

                    return $read('name');
                }),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile.name', 'method' => 'preview',
        'arguments' => ['context' => 'Forged', 'set' => 'Forged', 'component' => 'Forged'],
    ])->assertOk()->assertExactJson(['result' => ['Forged', 'name', 'Local preview', 'admin/settings']]);
    $this->postJson('/admin/settings', [
        'component' => 'profile.name', 'method' => 'rename', 'arguments' => ['suffix' => ' North'],
    ])->assertOk()->assertJsonPath('result', 'Studio North')->assertJsonPath('state.name', 'Studio North');
});

it('infers readable labels and preserves zero text in optional field props', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('owner_id')->helperText('0')->placeholder(static fn (): string => '0')->prefix('0')->suffix('0')->maxLength(-1)
                ->datalist(static fn (): array => ['first' => 'Ada', 'second' => 'Grace', 'third' => 7]),
            TextInput::make('siteName')->helperText('')->placeholder('')->prefix('')->suffix('')->maxLength(0),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.label', 'Owner id')
        ->assertJsonPath('props.page.schema.0.schema.0.props.helperText', '0')
        ->assertJsonPath('props.page.schema.0.schema.0.props.placeholder', '0')
        ->assertJsonPath('props.page.schema.0.schema.0.props.prefix', '0')
        ->assertJsonPath('props.page.schema.0.schema.0.props.suffix', '0')
        ->assertJsonPath('props.page.schema.0.schema.0.props.maxLength', null)
        ->assertJsonPath('props.page.schema.0.schema.0.props.datalist', ['Ada', 'Grace', '7'])
        ->assertJsonPath('props.page.schema.0.schema.1.props.datalist', [])
        ->assertJsonPath('props.page.schema.0.schema.1.props.label', 'Site name')
        ->assertJsonPath('props.page.schema.0.schema.1.props.helperText', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.placeholder', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.prefix', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.suffix', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.maxLength', null);
});

it('uses explicit null fill values instead of defaults and does not coerce browser values before validation', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->fillUsing(static fn (): array => ['name' => null])->schema([
            TextInput::make('name')->default('fallback'),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state.name', null);
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 5]])
        ->assertOk()->assertJsonStructure(['errors' => ['name']])->assertJsonMissingPath('submitted');
});

it('uses native text validation and validates fields excluded from submission', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('name')->required()->maxLength(4),
            TextInput::make('email')->email()->required()->maxLength(15)
                ->validationMessages(['email' => 'Enter a valid email address.']),
            TextInput::make('website')->url(),
            TextInput::make('phone')->tel(),
            TextInput::make('confirmation')->required()->submitted(false),
        ]),
    ])])->register();

    $request = ['component' => 'profile', 'method' => 'submit'];
    $this->postJson('/admin/settings', [...$request, 'state' => ['name' => '     ', 'email' => 'invalid', 'website' => 'ftp://example.com', 'phone' => 'letters']])
        ->assertOk()->assertJsonStructure(['errors' => ['name', 'website', 'phone', 'confirmation']])->assertJsonMissingPath('submitted')
        ->assertJsonPath('errors.email', 'Enter a valid email address.');
    $this->postJson('/admin/settings', [...$request, 'state' => ['name' => 'café', 'email' => 'dan@example.com', 'website' => 'https://example.com', 'phone' => '+44 20 1234-5678', 'confirmation' => 'yes']])
        ->assertOk()->assertJsonMissingPath('errors')->assertJsonStructure(['submitted']);
    $this->postJson('/admin/settings', [...$request, 'state' => ['name' => 'cafés', 'email' => '', 'confirmation' => 'yes']])
        ->assertOk()->assertJsonStructure(['errors' => ['name']])->assertJsonPath('errors.email', 'The email field is required.');
    $this->postJson('/admin/settings', [...$request, 'state' => ['name' => 'Dan', 'email' => 'dana@example.com', 'confirmation' => 'yes']])
        ->assertOk()->assertJsonPath('errors.email', 'The email field must not be greater than 15 characters.');
});

it('replaces number input messages by Laravel rule name', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('price')->numeric()->minValue(5)->step(0.5)
                ->validationMessages(['min' => 'Charge at least :min.', 'multiple_of' => 'Charge :min plus steps of :value.']),
        ]),
    ])])->register();

    $request = ['component' => 'profile', 'method' => 'submit'];
    $this->postJson('/admin/settings', [...$request, 'state' => ['price' => 1]])
        ->assertOk()->assertJsonPath('errors.price', 'Charge at least 5.');
    $this->postJson('/admin/settings', [...$request, 'state' => ['price' => 5.2]])
        ->assertOk()->assertJsonPath('errors.price', 'Charge 5 plus steps of 0.5.');
});

it('uses native rule objects, cross-field rules, custom messages and exclusions within the form', function (): void {
    $saved = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('other')->fillUsing(static fn (): array => ['forged' => 'outside'])->schema([TextInput::make('forged')]),
        Form::make('profile')
            ->submitUsing(function (array $data) use (&$saved): void {
                $saved = $data;
            })
            ->schema([
                TextInput::make('plan')->default('team')->hidden(),
                TextInput::make('region')->required(),
                TextInput::make('code')
                    ->rules(['string'])
                    ->rules(static fn (Get $get): array => [Rule::in([$get('region')])])
                    ->validationAttribute(static fn (): string => 'regional code'),
                Section::make('Contact')->statePath('contact')->schema([
                    TextInput::make('email')->email(),
                    TextInput::make('confirmation')
                        ->rules(static fn (Get $get): array => [...($get('../plan') === 'team' ? ['required'] : []), 'same:email'])
                        ->validationMessages(static fn (Request $request): array => ['same' => 'Use the same email address.']),
                ]),
                TextInput::make('unneeded')->required()->rules([Rule::excludeIf(true)])
                    ->submitUsing(static fn (): never => throw new RuntimeException('Excluded value transformed')),
                TextInput::make('extra')->rules(['required_with:forged']),
            ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['region' => 'GB', 'code' => 'US', 'plan' => 'personal', 'contact.email' => 'hello@example.com', 'contact.confirmation' => 'different@example.com'],
    ])->assertOk()->assertJsonPath('errors', [
        'code' => 'The selected regional code is invalid.',
        'contact.confirmation' => 'Use the same email address.',
    ]);
    expect($saved)->toBeNull();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'state' => ['region' => 'GB', 'plan' => 'personal'],
    ])->assertOk()->assertJsonStructure(['errors' => ['contact.confirmation']]);

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['region' => 'GB', 'code' => 'GB', 'contact.email' => 'hello@example.com', 'contact.confirmation' => 'hello@example.com', 'forged' => 'browser'],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect($saved)->toBe(['region' => 'GB', 'code' => 'GB', 'contact' => ['email' => 'hello@example.com', 'confirmation' => 'hello@example.com'], 'extra' => null]);
});

it('checks required values and text types before custom rules while preserving exclusions', function (): void {
    $saved = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitUsing(function (array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            TextInput::make('email')->required()->rules(['email']),
            TextInput::make('code')->rules([
                static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if (strtoupper($value) !== 'GB') {
                        $fail('Use GB.');
                    }
                },
            ]),
            TextInput::make('excluded')->required()->rules(['exclude_if:email,hello@example.com']),
            TextInput::make('conditionally_excluded')->required()->rules([
                Rule::when(static fn (Fluent $input): bool => $input->email === 'hello@example.com', ['exclude']),
            ]),
        ]),
    ])])->register();

    $request = ['component' => 'profile', 'method' => 'submit'];
    $this->postJson('/admin/settings', [...$request, 'state' => ['email' => '', 'code' => ['unexpected' => 'array']]])
        ->assertOk()->assertJsonPath('errors.email', 'The email field is required.')
        ->assertJsonPath('errors.code', 'The code field must be a string.');
    $this->postJson('/admin/settings', [...$request, 'state' => ['email' => 'hello@example.com', 'code' => 'gb']])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($saved)->toBe(['email' => 'hello@example.com', 'code' => 'gb']);
});

it('preserves acronyms and internal capitals in validation labels', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('vat')->label('VAT number')->required(),
            TextInput::make('email')->label('Email Address')->required(),
            TextInput::make('unicode')->label('AⅠ')->required(),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit'])
        ->assertOk()->assertJsonPath('errors', [
            'vat' => 'The VAT number field is required.',
            'email' => 'The email Address field is required.',
            'unicode' => 'The AⅠ field is required.',
        ]);
});

it('inherits disabling across a form boundary without changing the shared form instance', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Section::make('Locked')->key('locked')
            ->disabled(static fn (Context $context): bool => $context->request->header('X-Editable') !== 'yes')
            ->schema([
                Form::make('inner')->schema([
                    Section::make('Details')->schema([TextInput::make('name')->default('Ada')->live()]),
                ]),
            ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.disabled', true)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.live', null);
    $this->get('/admin/settings', ['X-Inertia' => 'true', 'X-Editable' => 'yes'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.disabled', false)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.live', ['onBlur' => false, 'debounce' => null]);

    foreach (['afterStateUpdated', 'submit'] as $method) {
        $this->postJson('/admin/settings', ['component' => 'locked.inner', 'method' => $method])->assertForbidden();
    }
});

it('protects hidden and disabled values, including settings dependent on other protected fields', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->fillUsing(static fn (): array => ['approved' => '', 'payout' => 'safe', 'omitted' => 'private'])
            ->submitUsing(function (Context $context, array $data) use (&$saved): void {
                $saved = $data;
            })
            ->schema([
                TextInput::make('approved')->hidden()->submittedWhenHidden(),
                TextInput::make('payout')->disabled(static fn (Context $context): bool => ! $context->get('approved'))->submittedWhenDisabled(),
                TextInput::make('omitted')->hidden(),
                TextInput::make('trigger')->afterStateUpdated(static function (Context $context): void {
                    $context->set('approved', 'forged');
                    $context->set('payout', 'forged');
                }),
            ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('private')->assertJsonMissingPath('props.page.schema.0.props.state.approved');
    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'updated' => ['trigger'],
        'state' => ['approved' => 'yes', 'payout' => 'unsafe', 'omitted' => 'forged', 'trigger' => 'go'],
    ])->assertOk()->assertJsonStructure(['submitted']);

    expect($saved)->toBe(['approved' => null, 'payout' => 'safe', 'trigger' => 'go']);
});

it('derives item values from protected siblings and current edits before validating and transforming them', function (): void {
    $saved = [];
    $unused = static fn (): never => throw new LogicException('An inactive derivation ran.');
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitUsing(function (array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            TextInput::make('region')->disabled()->default('UK')->deriveUsing($unused),
            TextInput::make('name')->deriveUsing($unused)->deriveUsing(null),
            Repeater::make('lines')->defaultItems(0)->schema([
                TextInput::make('code')->disabled()->submittedWhenDisabled()
                    ->deriveUsing($unused)
                    ->deriveUsing(static fn (Get $get): string => $get('/region') . '-' . $get('number'))
                    ->rule('max:5')->submitUsing(static fn (string $state): string => strtolower($state)),
                TextInput::make('number')->afterStateUpdated(static function (Set $set): void {
                    $set('code', 'hook');
                    $set('number', '81');
                }),
                TextInput::make('label')->disabled()->submittedWhenDisabled()
                    ->default(static fn (Get $get): string => 'Code: ' . $get('code')),
                TextInput::make('price')->default('safe')->submittedWhenDisabled()
                    ->disabled(static fn (Get $get): bool => $get('code') === 'UK-81'),
            ]),
        ]),
    ])])->register();

    $request = ['component' => 'profile', 'method' => 'submit', 'state' => [
        'region' => 'US', 'name' => 'Sam', 'lines' => ['new'], 'lines.new.code' => 'bad', 'lines.new.number' => '512',
        'lines.new.label' => 'bad', 'lines.new.price' => 'forged',
    ]];
    $this->postJson('/admin/settings', $request)->assertOk()->assertJsonStructure(['errors' => ['lines.new.code']]);
    expect($saved)->toBe([]);
    $this->postJson('/admin/settings', $request + ['updated' => ['lines.new.number']])->assertOk()->assertJsonStructure(['submitted']);
    expect($saved)->toBe(['name' => 'Sam', 'lines' => [['code' => 'uk-81', 'number' => '81', 'label' => 'Code: UK-81', 'price' => 'safe']]]);
});

it('computes defaults of omitted fields from restored protected values, never forged ones', function (): void {
    $saved = [];
    $hooked = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->fillUsing(static fn (): array => ['tenant' => 'own'])
            ->submitUsing(function (array $data) use (&$saved): void {
                $saved = $data;
            })
            ->schema([
                TextInput::make('tenant')->hidden()->submittedWhenHidden(),
                TextInput::make('document')->default(static fn (Context $context): string => $context->getString('tenant') . ' document'),
                Repeater::make('items')->schema([
                    TextInput::make('kind')->disabled()->default('K')->submittedWhenDisabled(),
                    TextInput::make('label')->default(static fn (Context $context): string => 'label-' . $context->getString('kind')),
                    TextInput::make('code')->disabled()->submittedWhenDisabled()->default(static fn (Context $context): string => 'code-' . $context->getString('label')),
                ]),
                TextInput::make('trigger')->afterStateUpdated(function (Context $context) use (&$hooked): void {
                    $hooked[] = $context->getString('document') . ', ' . $context->getString('items.n1.code');
                }),
            ]),
    ])])->register();

    $state = ['tenant' => 'foreign', 'trigger' => 'go', 'items' => ['n1'], 'items.n1.kind' => 'forged'];
    $response = $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['trigger'], 'state' => $state])->assertOk();
    expect($response->json('state'))->toMatchArray(['document' => 'own document', 'items.n1.label' => 'label-K', 'items.n1.code' => 'code-label-K']);
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);

    expect($hooked)->toBe(['own document, code-label-K'])
        ->and($saved)->toBe(['tenant' => 'own', 'document' => 'own document', 'items' => [['kind' => 'K', 'label' => 'label-K', 'code' => 'code-label-K']], 'trigger' => 'go']);
});

it('computes protected defaults from values protected in the settled pass, never earlier passes', function (bool $hiddenSibling): void {
    $saved = [];
    $hooked = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->fillUsing(static fn (): array => ['a' => 'real', 'b' => 'server'])
            ->submitUsing(function (array $data) use (&$saved): void {
                $saved = $data;
            })
            ->schema([
                TextInput::make('a')->hidden()->submittedWhenHidden(),
                // `b` is protected only once `a` holds its server value.
                TextInput::make('b')->disabled(static fn (Context $context): bool => $context->get('a') === 'real')->submittedWhenDisabled(),
                Repeater::make('items')->schema([
                    ...($hiddenSibling ? [TextInput::make('y')->hidden()] : []),
                    TextInput::make('x')->disabled($hiddenSibling ? static fn (Context $context): bool => $context->get('../../a') === 'real' : true)->submittedWhenDisabled()
                        ->default(static fn (Context $context): string => 'x-from-' . $context->getString('../../b')),
                ]),
                TextInput::make('trigger')->afterStateUpdated(function (Context $context) use (&$hooked): void {
                    $hooked[] = $context->getString('items.n1.x');
                }),
            ]),
    ])])->register();

    $state = ['a' => 'forged', 'b' => 'forged', 'trigger' => 'go', 'items' => ['n1']];
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['trigger'], 'state' => $state])->assertOk();
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'updated' => ['trigger'], 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);

    expect($hooked)->toBe(['x-from-server', 'x-from-server'])
        ->and($saved['items'][0]['x'])->toBe('x-from-server');
})->with(['with a protected sibling' => [true], 'alone' => [false]]);

it('computes protected defaults from the initial values of protected fields the browser omits', function (): void {
    $hooked = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->fillUsing(static fn (): array => ['tenant' => 'own'])
            ->schema([
                TextInput::make('tenant')->default('fallback')->hidden(),
                Repeater::make('items')->schema([
                    TextInput::make('code')->disabled()->default(static fn (Context $context): string => 'code-' . $context->getString('../../tenant')),
                ]),
                TextInput::make('trigger')->afterStateUpdated(function (Context $context) use (&$hooked): void {
                    $hooked[] = $context->getString('items.n1.code');
                }),
            ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['trigger'], 'state' => ['trigger' => 'go', 'items' => ['n1']]])->assertOk();

    expect($hooked)->toBe(['code-own']);
});

it('protects numeric field names without conflating leading zeroes or explicit null values', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitUsing(function (array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            TextInput::make('0')->disabled()->default('server')->submittedWhenDisabled(),
            TextInput::make('01')->disabled()->default('leading zero')->submittedWhenDisabled(),
            TextInput::make('1')->hidden()->submittedWhenHidden(),
            TextInput::make('visible'),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['0' => 'forged', '01' => 'forged', '1' => 'forged', 'visible' => 'edited'],
    ])->assertOk()->assertJsonStructure(['submitted'])
        ->assertJsonMissingPath('submitted.state.1');

    expect($saved)->toBe(['0' => 'server', '01' => 'leading zero', '1' => null, 'visible' => 'edited']);
});

it('keeps nested numeric field names distinct from a repeater list of keys', function (): void {
    $saved = [];
    $names = Section::make('Names')->statePath('names')->schema([
        TextInput::make('0')->default('Ada')->required(),
        TextInput::make('1')->default('Grace')->required(),
    ]);
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitUsing(static function (array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            $names,
            Repeater::make('teams')->schema([$names])
                ->afterStateUpdated(static fn (Set $set) => $set('teams.a.names.1', 'Sue')),
            TextInput::make('trigger')->submitted(false)->afterStateUpdated(static fn (Set $set) => $set('teams.a.names.1', 'Sue')),
        ]),
    ])])->register();

    $state = $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    expect($state)->toMatchArray(['names.0' => 'Ada', 'names.1' => 'Grace']);

    $state = ['names.0' => 'Jane', 'names.1' => 'Ann', 'teams' => ['a'], 'teams.a.names.0' => 'Mary', 'teams.a.names.1' => 'Liz'];
    $changes = $this->postJson('/admin/settings', ['component' => 'profile.teams', 'method' => 'add', 'state' => $state])
        ->assertOk()->json('state');
    expect($changes)->not->toHaveKey('teams.a.names.0');
    expect($changes['teams.a.names.1'])->toBe('Sue');

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'updated' => ['trigger'], 'state' => [...$state, 'trigger' => 'go'],
    ])->assertOk()->assertJsonStructure(['submitted']);
    expect($saved)->toBe(['names' => ['Jane', 'Ann'], 'teams' => [['names' => ['Mary', 'Sue']]]]);
});

it('validates shared paths when one field is editable and transforms values only after validation', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitUsing(function (Context $context, array $data) use (&$saved): void {
            $saved = $data;
        })
            ->schema([
                TextInput::make('name')->key('hidden-name')->hidden()->submittedWhenHidden(),
                TextInput::make('name')->required()->submitUsing(static fn (Context $context, mixed $state): string => strtoupper($state)),
                TextInput::make('confirmation')->submitted(false),
            ]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => '']])
        ->assertOk()->assertJsonStructure(['errors' => ['name']]);
    expect($saved)->toBe([]);
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'Ada', 'confirmation' => 'yes']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($saved)->toBe(['name' => 'ADA']);
});

it('runs hooks in last-change order, bubbles once inside out and isolates configuration callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('log'),
            Section::make('Outer')->afterStateUpdated(static fn (Context $context) => $context->set('log', $context->get('log') . 'outer '))->schema([
                Section::make('Inner')->afterStateUpdated(static fn (Context $context) => $context->set('log', $context->get('log') . 'inner '))->schema([
                    TextInput::make('a')->afterStateUpdated(static fn (Context $context) => $context->set('log', $context->get('log') . 'a:' . $context->old() . ' ')),
                    TextInput::make('b')->afterStateUpdated(static fn (Context $context) => $context->set('log', $context->get('log') . 'b ')),
                ]),
            ]),
            Text::make(static function (Context $context): string {
                $context->set('log', 'discarded');

                return 'Preview';
            }),
            Text::make(static fn (Context $context): string => $context->get('log'))->key('preview'),
            Checkbox::make('lead')->fixIndistinctState(static function (Set $set): bool {
                $set('log', 'discarded');

                return true;
            }),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['a', 'b', 'a', 'lead'],
        'old' => ['a' => 23], 'state' => ['log' => '', 'a' => 'new', 'b' => 'new', 'lead' => true],
    ])->assertOk()->assertJsonPath('state.log', 'b a:23 inner outer ')->assertJsonPath('schema.3.props.content', 'b a:23 inner outer ');
});

it('runs a slot owner hook once when the update moves the field in a dynamic schema', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('log'),
            Section::make('Profile')->schema(static fn (Context $context): array => [
                ...($context->get('log') ? [Text::make('Updated')] : []),
                TextInput::make('name')
                    ->afterStateUpdated(static fn (Context $context) => $context->set('log', $context->get('log') . 'updated'))
                    ->belowContent(TextInput::make('alias')),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['name', 'alias'],
        'state' => ['name' => 'Jane', 'alias' => 'J', 'log' => ''],
    ])->assertOk()->assertJsonPath('state.log', 'updated');
});

it('bubbles slot edits to an owner enabled after its direct update was skipped', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('name')
                ->disabled(static fn (Context $context): bool => $context->get('mode') === 'locked')
                ->afterStateUpdated(static fn (Context $context) => $context->set('log', 'updated'))
                ->belowContent(TextInput::make('alias')),
            TextInput::make('unlock')->afterStateUpdated(static fn (Context $context) => $context->set('mode', 'open')),
            TextInput::make('mode'),
            TextInput::make('log'),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['name', 'unlock', 'alias'],
        'state' => ['name' => 'Jane', 'alias' => 'J', 'unlock' => 'yes', 'mode' => 'locked', 'log' => ''],
    ])->assertOk()->assertJsonPath('state.log', 'updated');
});

it('bounds dynamic schema resolution when updating many fields, with or without a hook', function (): void {
    $resolutions = 0;
    $hooks = 0;
    $fields = [];
    $state = ['hooked' => 'edited'];

    foreach (range(0, 99) as $index) {
        $fields[] = TextInput::make("field_{$index}");
        $state["field_{$index}"] = 'edited';
    }

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('hooked')->afterStateUpdated(function () use (&$hooks): void {
                $hooks++;
            }),
            Section::make('Details')->schema(static function () use (&$resolutions, $fields): array {
                $resolutions++;

                return $fields;
            }),
        ]),
    ])])->register();

    $unhooked = array_values(array_diff(array_keys($state), ['hooked']));

    foreach ([$unhooked, ['hooked', ...$unhooked]] as $updated) {
        $resolutions = 0;
        $this->postJson('/admin/settings', [
            'component' => 'profile', 'method' => 'afterStateUpdated',
            'updated' => $updated, 'state' => $state,
        ])->assertOk()->assertJsonCount(100, 'schema.1.schema');

        expect($resolutions)->toBeLessThanOrEqual(20);
    }

    expect($hooks)->toBe(1);
});

it('runs a hook that an earlier hook attaches to a later updated path', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('mode'),
            TextInput::make('trigger')->afterStateUpdated(static fn (Context $context) => $context->set('mode', 'hooked')),
            Section::make('Dynamic')->schema(static fn (Context $context): array => [$context->get('mode') === 'hooked'
                ? TextInput::make('later')->afterStateUpdated(static fn (Context $context) => $context->set('result', 'later ran'))
                : TextInput::make('later')]),
            TextInput::make('result'),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['trigger', 'later'],
        'state' => ['mode' => 'plain', 'trigger' => 'x', 'later' => 'y', 'result' => ''],
    ])->assertOk()->assertJsonPath('state.mode', 'hooked')->assertJsonPath('state.result', 'later ran');
});

it('resolves dynamic fields after hooks and removes fields from inactive branches', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitUsing(function (Context $context, array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            TextInput::make('kind')->afterStateUpdated(static fn (Context $context) => $context->set('kind', 'company')),
            Section::make('Details')->key('details')->schema(static fn (Context $context): array => $context->get('kind') === 'company'
                ? [TextInput::make('company')->default('Acme')->required()]
                : [TextInput::make('person')->required()]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'submit', 'updated' => ['kind'], 'state' => ['kind' => 'person', 'person' => 'Grace'],
    ])->assertOk()->assertJsonPath('state.company', 'Acme')->assertJsonStructure(['submitted']);
    expect($saved)->toBe(['kind' => 'company', 'company' => 'Acme']);
});

it('bubbles writing methods only when they change state without dropping pending field changes', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('touched'),
            Section::make('Details')->key('details')
                ->afterStateUpdated(static fn (Context $context) => $context->set('touched', 'bubbled'))
                ->schema([
                    TextInput::make('name'),
                    Text::make('Tools')->key('tool')->methods([
                        'nothing' => Method::write(static fn (): null => null),
                        'change' => Method::write(static fn (Context $context) => $context->set('name', 'Grace')),
                    ]),
                ]),
        ]),
    ])])->register();

    $request = ['component' => 'profile.details.tool', 'state' => ['name' => 'Ada', 'touched' => '']];
    $this->postJson('/admin/settings', [...$request, 'method' => 'nothing'])
        ->assertOk()->assertJsonMissingPath('state');
    $this->postJson('/admin/settings', [...$request, 'method' => 'change'])
        ->assertOk()->assertJsonPath('state.name', 'Grace')->assertJsonPath('state.touched', 'bubbled');
    $this->postJson('/admin/settings', [...$request, 'method' => 'nothing', 'updated' => ['name']])
        ->assertOk()->assertJsonPath('state.touched', 'bubbled');
});

it('accepts native validation errors from the submit handler without swallowing other exceptions', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([TextInput::make('name')])->submitUsing(static function (Context $context, array $data): never {
            if ($data['name'] === 'conflict') {
                abort(409);
            }

            throw ValidationException::withMessages(['name' => 'Reserved.']);
        }),
    ])])->register();
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'admin']])
        ->assertOk()->assertExactJson(['result' => null, 'errors' => ['name' => 'Reserved.']]);
    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'conflict']])->assertConflict();
});

it('only reports a save when a handler succeeded before rendering failed', function (): void {
    $saved = 0;
    $content = static fn (): never => abort(409, 'Private details');
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([Text::make($content)])
            ->submitUsing(static function () use (&$saved): void {
                $saved++;
                Notification::make('post')->title('Saved')->send();
            }),
        Form::make('preview')->schema([Text::make($content)]),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'submit'])
        ->assertOk()->assertExactJson(['result' => null, 'savedWithoutReload' => true, 'notifications' => [['id' => 'post', 'title' => 'Saved']]]);
    expect($saved)->toBe(1);
    $this->postJson('/admin/settings', ['component' => 'preview', 'method' => 'submit'])->assertConflict();
});

it('encodes the response once and only recovers from encoding failures after a successful write', function (): void {
    $content = new class extends Component implements JsonSerializable
    {
        public int $encodes = 0;

        public bool $fail = false;

        public function getType(): string
        {
            return 'status';
        }

        public function getProps(Context $context): array
        {
            return ['content' => $this];
        }

        public function jsonSerialize(): string
        {
            $this->encodes++;

            return $this->fail ? throw new RuntimeException('Private details') : 'Ready';
        }
    };
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([$content])->submitUsing(static fn () => null),
        Form::make('preview')->schema([$content]),
    ])])->register();

    $request = ['component' => 'profile', 'method' => 'submit'];
    $this->postJson('/admin/settings', $request)->assertOk()->assertJsonPath('submitted.schema.0.props.content', 'Ready');
    expect($content->encodes)->toBe(1);
    $content->fail = true;
    $this->postJson('/admin/settings', $request)->assertOk()->assertExactJson(['result' => null, 'savedWithoutReload' => true]);
    expect($content->encodes)->toBe(2);
    $this->postJson('/admin/settings', ['component' => 'preview', 'method' => 'submit'])->assertServerError();
});

it('replaces every `live()` setting and resolves named parameter callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('name')->live(
                condition: static fn (): never => throw new RuntimeException('Replaced condition'),
                onBlur: static fn (): never => throw new RuntimeException('Replaced blur'),
                debounce: static fn (): never => throw new RuntimeException('Replaced debounce'),
            )->live(),
            TextInput::make('email')->live(onBlur: true)->live(false, debounce: static fn (): never => throw new RuntimeException('Disabled live')),
            TextInput::make('phone')->live(
                onBlur: static fn (Get $get): bool => $get('mode') === 'slow',
                debounce: static fn (Get $get): int => $get('mode') === 'slow' ? 900 : 100,
            ),
            TextInput::make('zero')->live(debounce: 0),
            TextInput::make('locked')->live()->disabled(),
            Section::make('Disabled')->disabled()->schema([TextInput::make('inner')->live()]),
            TextInput::make('mode'),
            TextInput::make('conditional')->live(condition: static fn (Get $get): bool => $get('mode') === 'slow', onBlur: true),
        ]),
    ])])->register();
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.live', ['onBlur' => false, 'debounce' => null])
        ->assertJsonPath('props.page.schema.0.schema.1.props.live', null)
        ->assertJsonPath('props.page.schema.0.schema.2.props.live', ['onBlur' => false, 'debounce' => 100])
        ->assertJsonPath('props.page.schema.0.schema.3.props.live', ['onBlur' => false, 'debounce' => null])
        ->assertJsonPath('props.page.schema.0.schema.4.props.live', null)
        ->assertJsonPath('props.page.schema.0.schema.5.schema.0.props.live', null)
        ->assertJsonPath('props.page.schema.0.schema.7.props.live', null);

    $this->postJson('/admin/settings', ['component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['mode'], 'state' => ['mode' => 'slow']])
        ->assertOk()
        ->assertJsonPath('schema.2.props.live', ['onBlur' => true, 'debounce' => 900])
        ->assertJsonPath('schema.7.props.live', ['onBlur' => true, 'debounce' => null]);
});

it('renders live configuration through overridden getters', function (): void {
    $field = new class('name') extends TextInput
    {
        public function isLive(Context $context): bool
        {
            return true;
        }

        public function isLiveOnBlur(Context $context): bool
        {
            return true;
        }

        public function getLiveDebounce(Context $context): ?int
        {
            return 250;
        }
    };
    Panel::make('admin')->pages([Page::make('settings')->content([Form::make('profile')->schema([$field])])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.live', ['onBlur' => true, 'debounce' => 250]);
});

it('rejects negative live debounce from fixed values and callbacks', function (bool $dynamic): void {
    $this->withoutExceptionHandling();
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([TextInput::make('name')->live(debounce: $dynamic ? static fn (): int => -1 : -1)]),
    ])])->register();

    expect(fn () => $this->get('/admin/settings', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'The live debounce must be a non-negative integer number of milliseconds or null.');
})->with([false, true]);

it('refuses too many hooked changes before invoking any hook', function (): void {
    $fields = [];

    for ($index = 0; $index < 101; $index++) {
        $fields[] = TextInput::make('field' . $index)->afterStateUpdated(static fn (): never => throw new RuntimeException('Hook ran'));
    }
    Panel::make('admin')->pages([Page::make('settings')->content([Form::make('profile')->schema($fields)])])->register();
    $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => array_map(static fn (int $index): string => 'field' . $index, range(0, 100)),
    ])->assertUnprocessable()->assertJsonValidationErrors('updated');
});

it('rejects oversized value counts before expanding per-entry validation errors', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([Form::make('profile')])])->register();

    $response = $this->postJson('/admin/settings', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => array_fill(0, 2000, 1),
    ])->assertStatus(413);

    expect(strlen($response->getContent()))->toBeLessThan(1024);
});

it('sends field wrapper settings, adding hint actions and inheriting a schema\'s inline labels', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Form::make('form')->schema(Schema::make()->inlineLabel()->components([
                TextInput::make('name')
                    ->hint('Max 20')
                    ->hintIcon('heroicon-o-information-circle', 'Tip')
                    ->hintColor('danger')
                    ->hintAction(Action::make('fill'))
                    ->hintAction(static fn (): Action => Action::make('clear'))
                    ->hiddenLabel()
                    ->autofocus()
                    ->required()
                    ->markAsRequired(false)
                    ->extraAttributes(['data-replaced' => 'yes'])
                    ->extraAttributes(['class' => 'a'])
                    ->extraAttributes(['class' => 'b', 'data-on' => true], merge: true)
                    ->extraFieldWrapperAttributes(['data-wrapper' => 'name']),
                TextInput::make('plain')->inlineLabel(false),
            ])),
        ]),
    ])->register();

    $schema = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');

    expect($schema[0]['props'])->toMatchArray([
        'hint' => 'Max 20',
        'hintIcon' => 'heroicon-o-information-circle',
        'hintIconTooltip' => 'Tip',
        'hintColor' => 'danger',
        'hiddenLabel' => true,
        'inlineLabel' => true,
        'autofocus' => true,
        'required' => true,
        'markedAsRequired' => false,
        'extraAttributes' => ['class' => 'a b', 'data-on' => true],
        'extraFieldWrapperAttributes' => ['data-wrapper' => 'name'],
    ])
        ->and(array_column($schema[0]['schema'], 'key'))->toBe(['form.name.@hintActions'])
        ->and(array_column($schema[0]['schema'][0]['schema'], 'key'))->toBe(['form.name.@hintActions.fill', 'form.name.@hintActions.clear'])
        ->and($schema[1]['props'])->not->toHaveKeys(['inlineLabel', 'hiddenLabel', 'markedAsRequired', 'autofocus', 'hint', 'extraAttributes', 'extraFieldWrapperAttributes']);
});

it('renders content slots from text, components and callbacks, and `null` removes one', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Form::make('form')->schema([
                TextInput::make('name')
                    ->aboveLabel('Above')
                    ->belowContent([Text::make('Below'), 'More'])
                    ->afterLabel('Removed')
                    ->afterLabel(null)
                    ->belowErrorMessage(static fn (Get $get): string => 'Status: ' . $get('status')),
                TextInput::make('status')->default('draft'),
            ]),
        ]),
    ])->register();

    $slots = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0.schema');
    $contents = array_map(static fn (array $slot): array => array_column(array_column($slot['schema'], 'props'), 'content'), $slots);

    expect(array_column(array_column($slots, 'props'), 'slot'))->toBe(['aboveLabel', 'belowContent', 'belowErrorMessage'])
        ->and($contents)->toBe([['Above'], ['Below', 'More'], ['Status: draft']]);
});

it('sends `extraAttributes()` from sections and prime components', function (): void {
    Panel::make('admin')->pages([
        Page::make('dashboard')->content([
            Section::make('Billing')->extraAttributes(['id' => 'billing'])->schema([
                Text::make('Note')->extraAttributes(['data-note' => 'yes']),
                UnorderedList::make()->extraAttributes(['class' => 'one'])->extraAttributes(['class' => 'two'], merge: true)
                    ->schema([Text::make('Item')]),
            ]),
        ]),
    ])->register();

    $schema = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');

    expect($schema[0]['props']['extraAttributes'])->toBe(['id' => 'billing'])
        ->and($schema[0]['schema'][0]['props']['extraAttributes'])->toBe(['data-note' => 'yes'])
        ->and($schema[0]['schema'][1]['props']['extraAttributes'])->toBe(['class' => 'one two'])
        ->and($schema[0]['schema'][1]['schema'][0]['props'])->not->toHaveKey('extraAttributes');
});
