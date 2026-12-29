<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Method;
use Illuminate\Support\Facades\Lang;

it('resolves wizard navigation and accessible step statuses in the request locale', function (): void {
    $form = Form::make('order')->schema([Wizard::make([Step::make('Project'), Step::make('Owner')])]);
    Panel::make('admin')->pages([Page::make('orders')->content([$form])])->register();
    app()->setLocale('ar');
    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.schema.0.props.label', 'الخطوة التالية');

    Lang::addLines([
        'components.wizard.actions.next_step.label' => 'متابعة',
        'components.wizard.header.step.statuses.completed' => 'تمت',
    ], 'ar', 'filament-schemas');

    $props = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()->json('props');
    $steps = $props['page']['schema'][0]['schema'][0]['schema'];
    expect($steps[0]['schema'][0]['props']['label'])->toBe('الخطوة السابقة')
        ->and($steps[1]['schema'][0]['props']['label'])->toBe('متابعة')
        ->and($steps[2]['props']['label'])->toBe('Project')
        ->and($props['localization']['translations']['filament-schemas::components.wizard.header.step.statuses.completed'])->toBe('تمت');

    app()->setLocale('en');
    $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.schema.0.props.label', 'Next');
});

it('can validate a section from a custom writing method without running submit callbacks or unrelated rules', function (): void {
    $form = Form::make('order')->schema([
        TextInput::make('reference')->rules(static fn (): never => throw new LogicException('Unrelated rules ran.')),
        Section::make('Billing')->key('billing')->schema([
            TextInput::make('confirmation')->required()->rules(['same:reference'])
                ->submitUsing(static fn (): never => throw new LogicException('Unexpected transform.')),
        ])->methods(['check' => Method::write(static function (Context $context): bool {
            $context->validateSchema('.');

            return true;
        })]),
    ]);
    Panel::make('admin')->pages([Page::make('orders')->content([$form])])->register();

    $check = fn (string $confirmation) => $this->postJson('/admin/orders', [
        'component' => 'order.billing', 'method' => 'check', 'arguments' => (object) [],
        'state' => ['reference' => 'A12', 'confirmation' => $confirmation],
    ])->assertOk()->assertJsonPath('validatedPaths', ['confirmation']);
    $check('B34')->assertJsonStructure(['errors' => ['confirmation']]);
    $check('A12')->assertJsonPath('result', true)->assertJsonMissingPath('errors');
});

it('validates the accepted step even when `beforeValidation()` removes it', function (): void {
    $form = Form::make('order')->schema([
        Wizard::make(static fn (Get $get): array => [
            ...($get('mode') === 'done' ? [] : [
                Step::make('Details')->key('details')->schema([
                    TextInput::make('name')->required(),
                    TextInput::make('amount')->numeric(static fn (Get $get): bool => $get('code') === '7'),
                    TextInput::make('code'),
                ])
                    ->beforeValidation(static function (Set $set): void {
                        $set('amount', 42);
                        $set('code', 7);
                        $set('mode', 'done');
                    })->afterValidation(static function (Get $get, Set $set): void {
                        expect($get('code'))->toBe('7')->and($get('amount'))->toBe(42);
                        $set('review', $get('name') . ' by ' . $get('owner'));
                    }),
            ]),
            Step::make('Review')->schema([TextInput::make('mode'), TextInput::make('review')]),
        ]),
        TextInput::make('owner')->default('Original')->disabled(static fn (Get $get): bool => $get('mode') === 'done'),
    ]);
    Panel::make('admin')->pages([Page::make('orders')->content([$form])])->register();

    $next = fn (string $name) => $this->postJson('/admin/orders', [
        'component' => 'order.wizard.nextAction.next', 'method' => 'action',
        'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'order.wizard.details'],
        'state' => ['name' => $name, 'owner' => 'Edited'],
    ])->assertOk()->assertJsonPath('validatedPaths', ['name', 'amount', 'code']);

    $next('')->assertJsonStructure(['errors' => ['name']]);
    $next('Atlas')->assertJsonPath('result', true)->assertJsonPath('state.mode', 'done')->assertJsonPath('state.review', 'Atlas by Original');
});

it('injects the validated draft into `afterValidation()` when a field becomes protected', function (): void {
    $form = Form::make('order')->schema([
        Wizard::make([
            Step::make('Details')->key('details')->schema([
                TextInput::make('owner')->default('Original')->submittedWhenDisabled()
                    ->disabled(static fn (Get $get): bool => $get('mode') === '7'),
            ])->beforeValidation(static function (Set $set): void {
                $set('mode', 7);
            })->afterValidation(static function (Get $get, Set $set): void {
                $set('review', $get('owner'));
            }),
            Step::make('Review')->schema([TextInput::make('mode'), TextInput::make('review')]),
        ]),
    ]);
    Panel::make('admin')->pages([Page::make('orders')->content([$form])])->register();

    $this->postJson('/admin/orders', [
        'component' => 'order.wizard.nextAction.next', 'method' => 'action',
        'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'order.wizard.details'],
        'state' => ['mode' => 'draft', 'owner' => 'Edited'],
    ])->assertOk()->assertJsonPath('result', true)->assertJsonPath('state.review', 'Original');
});

it('rolls back excess items from a hook before validating the step', function (): void {
    $form = Form::make('order')->maxItemsForProcessing(1)->schema([
        Wizard::make([
            Step::make('Details')->key('details')->schema([TextInput::make('name')->required()])
                ->beforeValidation(static function (Set $set): void {
                    $set('items', ['a' => [], 'b' => []]);
                }),
            Step::make('Review')->schema([Repeater::make('items')->defaultItems(0)]),
        ]),
    ]);
    Panel::make('admin')->pages([Page::make('orders')->content([$form])])->register();

    $this->postJson('/admin/orders', [
        'component' => 'order.wizard.nextAction.next', 'method' => 'action',
        'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'order.wizard.details'],
        'state' => ['name' => '', 'items' => []],
    ])->assertOk()->assertJsonStructure(['errors' => ['name']])->assertJsonMissingPath('state.items');
});

it('checks values after pending container updates and isolates the `skippable()` setting', function (): void {
    $form = Form::make('order')->schema([
        Wizard::make([
            Step::make('Details')->key('details')->schema([
                Section::make('Country')->schema([TextInput::make('country')])
                    ->afterStateUpdated(static function (Set $set): void {
                        $set('city', null);
                    }),
                TextInput::make('city')->required(),
            ]),
            Step::make('Review'),
        ])->skippable(static function (Set $set): bool {
            $set('city', 'Paris');

            return false;
        })->methods([
            'check' => Method::write(static function (Context $context): void {
                $context->validateSchema('./details');
            }, settleUpdates: true),
        ]),
    ]);
    Panel::make('admin')->pages([Page::make('orders')->content([$form])])->register();

    $this->postJson('/admin/orders', [
        'component' => 'order.wizard.nextAction.next', 'method' => 'action',
        'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'order.wizard.details'],
        'state' => ['country' => 'Italy', 'city' => 'London'], 'updated' => ['country'],
    ])->assertOk()->assertJsonStructure(['errors' => ['city']])->assertJsonPath('result', null);

    $this->postJson('/admin/orders', [
        'component' => 'order.wizard', 'method' => 'check', 'arguments' => (object) [],
        'state' => ['country' => 'Italy', 'city' => 'London'], 'updated' => ['country'],
    ])->assertOk()->assertJsonStructure(['errors' => ['city']])->assertJsonPath('result', null);
});

it('validates the selected repeater item and resolves new steps after a hook changes its draft', function (): void {
    $form = Form::make('order')->schema([
        Repeater::make('items')->defaultItems(0)->schema([
            Wizard::make(static fn (Get $get): array => [
                Step::make('Name')->key('details')->schema([TextInput::make('name')->required()])
                    ->beforeValidation(static function (Get $get, Set $set): void {
                        $set('name', trim((string) $get('name')));
                    })
                    ->afterValidation(static function (Set $set): void {
                        $set('delivery', 'express');
                    }),
                ...($get('delivery') === 'express' ? [Step::make('Shipping')->key('shipping')->schema([TextInput::make('address')->default('Home')])] : []),
                Step::make('Review')->key('review')->schema([TextInput::make('delivery')->required()]),
            ])->key('setup')->methods([
                'checkName' => Method::write(static function (Context $context): void {
                    $context->validateSchema('./details');
                }),
                'checkShipping' => Method::write(static function (Context $context): void {
                    $context->validateSchema('./shipping');
                }),
            ]),
        ]),
    ]);
    Panel::make('admin')->pages([Page::make('orders')->content([$form])])->register();

    $check = fn (string $method) => $this->postJson('/admin/orders', [
        'component' => 'order.items.b.setup', 'method' => $method, 'arguments' => (object) [],
        'state' => ['items' => ['a', 'b'], 'items.a.name' => '', 'items.b.name' => 'Atlas'],
    ]);
    $check('checkName')->assertOk()->assertJsonPath('validatedPaths', ['items.b.name'])->assertJsonMissingPath('errors');
    $check('checkShipping')->assertNotFound();

    $next = fn (string $name) => $this->postJson('/admin/orders', [
        'component' => 'order.items.b.setup.nextAction.next', 'method' => 'action',
        'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'order.items.b.setup.details'],
        'state' => ['items' => ['a', 'b'], 'items.a.name' => '', 'items.b.name' => $name],
    ])->assertOk()->assertJsonPath('validatedPaths', ['items.b.name']);

    expect($next('')->json('errors'))->toHaveKeys(['items.b.name'])->toHaveCount(1);
    $response = $next('  Atlas  ')->assertJsonPath('result', true)->assertSee('order.items.b.setup.shipping');
    expect($response->json('state'))->toMatchArray(['items.b.name' => 'Atlas', 'items.b.delivery' => 'express', 'items.b.address' => 'Home']);
});
