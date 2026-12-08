<?php

use Filament\Laravel\Context;
use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\Get;
use Filament\Laravel\Forms\Live;
use Filament\Laravel\Forms\Set;
use Filament\Laravel\Forms\TextInput;
use Filament\Laravel\Method;
use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

it('fills nested state, converts text values, and submits only declared fields as an array', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')
            ->fillUsing(function () use (&$saved): array {
                return $saved;
            })
            ->submitLabel(static fn (Context $context): string => $context->get('name') ?: 'Create')
            ->submitUsing(function (Context $context, array $data) use (&$saved): void {
                expect($context->state->all())->toBe($data);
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
        ->assertJsonPath('props.page.schema.0.props.submitLabel', '42');

    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['name' => 'Dan', 'address.city' => 'York', 'optional' => '', 'flag' => 'true', 'admin' => true],
    ])->assertOk()->assertJsonPath('submitted.state.name', 'Dan');

    expect($saved)->toBe(['name' => 'Dan', 'address' => ['city' => 'York'], 'optional' => null, 'flag' => 'true']);
});

it('injects scoped utilities into fills, settings, hooks, transforms and submit handlers', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->schema([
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
                        ->fillUsing(static function (mixed $value, Set $write): string {
                            $write('../summary', 'Must stay isolated');

                            return '[' . $value . ']';
                        })
                        ->placeholder(static function (Set $write): string {
                            $write('city', 'Must stay isolated');

                            return 'Choose a city';
                        })
                        ->afterStateUpdated(static function ($value, Set $write, $old): void {
                            $write('../summary', $old . ' to ' . $value);
                        })
                        ->submitUsing(static fn (): never => throw new RuntimeException('Replaced submit ran'))
                        ->submitUsing(static fn ($value, Get $read): string => strtoupper($value) . ':' . $read('../summary')),
                ]),
                TextInput::make('summary'),
            ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true', 'X-City' => 'Lyon'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['address.city' => '[Lyon]', 'summary' => '']);
    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['address.city' => 'York'], 'updated' => ['address.city'], 'old' => ['address.city' => 'Paris'],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect($saved)->toBe(['address' => ['city' => 'YORK:Paris to York'], 'summary' => 'Paris to York']);
});

it('keeps method arguments separate from contextual injections and reading methods isolated', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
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

    $this->postJson('/admin/settings/methods', [
        'component' => 'profile.name', 'method' => 'preview',
        'arguments' => ['context' => 'Forged', 'set' => 'Forged', 'component' => 'Forged'],
    ])->assertOk()->assertExactJson(['result' => ['Forged', 'name', 'Local preview', 'admin/settings/methods']]);
    $this->postJson('/admin/settings/methods', [
        'component' => 'profile.name', 'method' => 'rename', 'arguments' => ['suffix' => ' North'],
    ])->assertOk()->assertJsonPath('result', 'Studio North')->assertJsonPath('state.name', 'Studio North');
});

it('infers readable labels and preserves zero text in optional field props', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->schema([
            TextInput::make('owner_id')->helperText('0')->placeholder(static fn (): string => '0')->prefix('0')->suffix('0')->maxLength(-1),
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
        ->assertJsonPath('props.page.schema.0.schema.1.props.label', 'Site name')
        ->assertJsonPath('props.page.schema.0.schema.1.props.helperText', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.placeholder', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.prefix', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.suffix', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.maxLength', null);
});

it('uses explicit null fill values instead of defaults and does not coerce browser values before validation', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->fillUsing(static fn (): array => ['name' => null])->schema([
            TextInput::make('name')->default('fallback'),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state.name', '');
    $this->postJson('/admin/settings/methods', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 5]])
        ->assertOk()->assertJsonStructure(['errors' => ['name']])->assertJsonMissingPath('submitted');
});

it('uses native text validation and validates fields excluded from submission', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->schema([
            TextInput::make('name')->required()->maxLength(4),
            TextInput::make('email')->email(),
            TextInput::make('website')->url(),
            TextInput::make('phone')->tel(),
            TextInput::make('confirmation')->required()->submitted(false),
        ]),
    ])])->register();

    $request = ['component' => 'profile', 'method' => 'submit'];
    $this->postJson('/admin/settings/methods', [...$request, 'state' => ['name' => '     ', 'email' => 'invalid', 'website' => 'ftp://example.com', 'phone' => 'letters']])
        ->assertOk()->assertJsonStructure(['errors' => ['name', 'email', 'website', 'phone', 'confirmation']])->assertJsonMissingPath('submitted');
    $this->postJson('/admin/settings/methods', [...$request, 'state' => ['name' => 'café', 'email' => 'dan@example.com', 'website' => 'https://example.com', 'phone' => '+44 (20) 1234-5678', 'confirmation' => 'yes']])
        ->assertOk()->assertJsonMissingPath('errors')->assertJsonStructure(['submitted']);
    $this->postJson('/admin/settings/methods', [...$request, 'state' => ['name' => 'cafés', 'confirmation' => 'yes']])
        ->assertOk()->assertJsonStructure(['errors' => ['name']]);
});

it('uses native rule objects, cross-field rules, custom messages and exclusions within the form', function (): void {
    $saved = null;
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('other')->fillUsing(static fn (): array => ['forged' => 'outside'])->schema([TextInput::make('forged')]),
        Form::make('profile')
            ->submitUsing(function (array $data) use (&$saved): void {
                $saved = $data;
            })
            ->schema([
                TextInput::make('plan')->default('team')->hidden(),
                TextInput::make('region')->required(),
                TextInput::make('code')
                    ->rules(static fn (): never => throw new RuntimeException('Replaced rules ran'))
                    ->rules(static fn (Get $get): array => [Rule::in([$get('region')])])
                    ->validationAttribute(static fn (): string => 'regional code'),
                Section::make('Contact')->statePath('contact')->schema([
                    TextInput::make('email')->email(),
                    TextInput::make('confirmation')
                        ->rules(['required_if:plan,team', 'same:contact.email'])
                        ->validationMessages(static fn (Request $request): array => ['same' => 'Use the same email address.']),
                ]),
                TextInput::make('unneeded')->required()->rules([Rule::excludeIf(true)])
                    ->submitUsing(static fn (): never => throw new RuntimeException('Excluded value transformed')),
                TextInput::make('extra')->rules(['required_with:forged']),
            ]),
    ])])->register();

    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['region' => 'GB', 'code' => 'US', 'plan' => 'personal', 'contact.email' => 'hello@example.com', 'contact.confirmation' => 'different@example.com'],
    ])->assertOk()->assertJsonPath('errors', [
        'code' => 'The selected regional code is invalid.',
        'contact.confirmation' => 'Use the same email address.',
    ]);
    expect($saved)->toBeNull();

    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'submit', 'state' => ['region' => 'GB', 'plan' => 'personal'],
    ])->assertOk()->assertJsonStructure(['errors' => ['contact.confirmation']]);

    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['region' => 'GB', 'code' => 'GB', 'contact.email' => 'hello@example.com', 'contact.confirmation' => 'hello@example.com', 'forged' => 'browser'],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect($saved)->toBe(['region' => 'GB', 'code' => 'GB', 'contact' => ['email' => 'hello@example.com', 'confirmation' => 'hello@example.com'], 'extra' => null]);
});

it('checks required values and text types before custom rules while preserving exclusions', function (): void {
    $saved = null;
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->submitUsing(function (array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            TextInput::make('email')->required()->rules(['email']),
            TextInput::make('code')->rules([
                static function (string $attribute, mixed $value, Closure $fail): void {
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
    $this->postJson('/admin/settings/methods', [...$request, 'state' => ['email' => '', 'code' => ['unexpected' => 'array']]])
        ->assertOk()->assertJsonPath('errors.email', 'The email field is required.')
        ->assertJsonPath('errors.code', 'The code field must be a string.');
    $this->postJson('/admin/settings/methods', [...$request, 'state' => ['email' => 'hello@example.com', 'code' => 'gb']])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($saved)->toBe(['email' => 'hello@example.com', 'code' => 'gb']);
});

it('preserves acronyms and internal capitals in validation labels', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->schema([
            TextInput::make('vat')->label('VAT number')->required(),
            TextInput::make('email')->label('Email Address')->required(),
            TextInput::make('unicode')->label('AⅠ')->required(),
        ]),
    ])])->register();

    $this->postJson('/admin/settings/methods', ['component' => 'profile', 'method' => 'submit'])
        ->assertOk()->assertJsonPath('errors', [
            'vat' => 'The VAT number field is required.',
            'email' => 'The email Address field is required.',
            'unicode' => 'The AⅠ field is required.',
        ]);
});

it('inherits disabling across a form boundary without changing the shared form instance', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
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
        $this->postJson('/admin/settings/methods', ['component' => 'locked.inner', 'method' => $method])->assertForbidden();
    }
});

it('protects hidden and disabled values, including settings dependent on other protected fields', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->schema([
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
    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'submit', 'updated' => ['trigger'],
        'state' => ['approved' => 'yes', 'payout' => 'unsafe', 'omitted' => 'forged', 'trigger' => 'go'],
    ])->assertOk()->assertJsonStructure(['submitted']);

    expect($saved)->toBe(['approved' => null, 'payout' => 'safe', 'trigger' => 'go']);
});

it('validates shared paths when one field is editable and transforms values only after validation', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->submitUsing(function (Context $context, array $data) use (&$saved): void {
            $saved = $data;
        })
            ->schema([
                TextInput::make('name')->key('hidden-name')->hidden()->submittedWhenHidden(),
                TextInput::make('name')->required()->submitUsing(static fn (Context $context, mixed $value): string => strtoupper($value)),
                TextInput::make('confirmation')->submitted(false),
            ]),
    ])])->register();

    $this->postJson('/admin/settings/methods', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => '']])
        ->assertOk()->assertJsonStructure(['errors' => ['name']]);
    expect($saved)->toBe([]);
    $this->postJson('/admin/settings/methods', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'Ada', 'confirmation' => 'yes']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($saved)->toBe(['name' => 'ADA']);
});

it('runs hooks in last-change order, bubbles once inside out and isolates configuration callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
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
        ]),
    ])])->register();

    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => ['a', 'b', 'a'],
        'old' => ['a' => 23], 'state' => ['log' => '', 'a' => 'new', 'b' => 'new'],
    ])->assertOk()->assertJsonPath('state.log', 'b a:23 inner outer ')->assertJsonPath('schema.3.props.content', 'b a:23 inner outer ');
});

it('resolves dynamic fields after hooks and removes fields from inactive branches', function (): void {
    $saved = [];
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->submitUsing(function (Context $context, array $data) use (&$saved): void {
            $saved = $data;
        })->schema([
            TextInput::make('kind')->afterStateUpdated(static fn (Context $context) => $context->set('kind', 'company')),
            Section::make('Details')->key('details')->schema(static fn (Context $context): array => $context->get('kind') === 'company'
                ? [TextInput::make('company')->default('Acme')->required()]
                : [TextInput::make('person')->required()]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'submit', 'updated' => ['kind'], 'state' => ['kind' => 'person', 'person' => 'Grace'],
    ])->assertOk()->assertJsonPath('state.company', 'Acme')->assertJsonStructure(['submitted']);
    expect($saved)->toBe(['kind' => 'company', 'company' => 'Acme']);
});

it('bubbles writing methods only when they change state without dropping pending field changes', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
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
    $this->postJson('/admin/settings/methods', [...$request, 'method' => 'nothing'])
        ->assertOk()->assertJsonMissingPath('state');
    $this->postJson('/admin/settings/methods', [...$request, 'method' => 'change'])
        ->assertOk()->assertJsonPath('state.name', 'Grace')->assertJsonPath('state.touched', 'bubbled');
    $this->postJson('/admin/settings/methods', [...$request, 'method' => 'nothing', 'updated' => ['name']])
        ->assertOk()->assertJsonPath('state.touched', 'bubbled');
});

it('uses runtime configuration and middleware for methods after route caching', function (): void {
    Route::aliasMiddleware('panel-access', PanelAccessMiddleware::class);
    Panel::make('admin')->middleware(['panel-access'])->pages([Page::make('settings')->schema([
        Form::make('profile')->schema([TextInput::make('name')->required()]),
    ])])->register();
    $routes = Route::getRoutes();
    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }
    Route::setCompiledRoutes($routes->compile());

    $request = ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'Dan']];
    $this->postJson('/admin/settings/methods', $request)->assertForbidden();
    $this->postJson('/admin/settings/methods', $request, ['X-Panel-Access' => 'allowed'])->assertOk()->assertJsonStructure(['submitted']);
    expect(route('filament.admin.pages.settings.methods', absolute: false))->toBe('/admin/settings/methods');
});

it('accepts native validation errors from the submit handler without swallowing other exceptions', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->schema([TextInput::make('name')])->submitUsing(static function (Context $context, array $data): void {
            if ($data['name'] === 'conflict') {
                abort(409);
            }

            throw ValidationException::withMessages(['name' => 'Reserved.']);
        }),
    ])])->register();
    $this->postJson('/admin/settings/methods', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'admin']])
        ->assertOk()->assertExactJson(['result' => null, 'errors' => ['name' => 'Reserved.']]);
    $this->postJson('/admin/settings/methods', ['component' => 'profile', 'method' => 'submit', 'state' => ['name' => 'conflict']])->assertConflict();
});

it('replaces fixed and callback live settings and combines blur and debounce shortcuts', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([
        Form::make('profile')->schema([
            TextInput::make('name')->live(static fn (): never => throw new RuntimeException('Replaced callback'))->liveOnBlur()->liveDebounce(750),
            TextInput::make('email')->live(new Live(onBlur: true))->live(false),
            TextInput::make('phone')->live(static fn (): Live => new Live(debounce: 100)),
            TextInput::make('zero')->liveDebounce(0),
            TextInput::make('locked')->live()->disabled(),
            Section::make('Disabled')->disabled()->schema([TextInput::make('inner')->live()]),
        ]),
    ])])->register();
    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.live', ['onBlur' => true, 'debounce' => 750])
        ->assertJsonPath('props.page.schema.0.schema.1.props.live', null)
        ->assertJsonPath('props.page.schema.0.schema.2.props.live', ['onBlur' => false, 'debounce' => 100])
        ->assertJsonPath('props.page.schema.0.schema.3.props.live', ['onBlur' => false, 'debounce' => null])
        ->assertJsonPath('props.page.schema.0.schema.4.props.live', null)
        ->assertJsonPath('props.page.schema.0.schema.5.schema.0.props.live', null);
});

it('refuses too many hooked changes before invoking any hook', function (): void {
    $fields = [];
    for ($index = 0; $index < 101; $index++) {
        $fields[] = TextInput::make('field' . $index)->afterStateUpdated(static fn (): never => throw new RuntimeException('Hook ran'));
    }
    Panel::make('admin')->pages([Page::make('settings')->schema([Form::make('profile')->schema($fields)])])->register();
    $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => array_map(static fn (int $index): string => 'field' . $index, range(0, 100)),
    ])->assertUnprocessable()->assertJsonValidationErrors('updated');
});

it('rejects oversized value counts before expanding per-entry validation errors', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->schema([Form::make('profile')])])->register();

    $response = $this->postJson('/admin/settings/methods', [
        'component' => 'profile', 'method' => 'afterStateUpdated', 'updated' => array_fill(0, 2000, 1),
    ])->assertStatus(413);

    expect(strlen($response->getContent()))->toBeLessThan(1024);
});
