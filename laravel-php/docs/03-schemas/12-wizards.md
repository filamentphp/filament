---
title: Wizards
---

## Introduction

Use a `Wizard` to divide a [form](../forms/overview) into steps. **Next** validates the current step without saving it. **Previous** lets you go back without validating or clearing your changes:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Form::make('order')
    ->schema([
        Wizard::make([
            Step::make('Order')
                ->schema([
                    TextInput::make('reference')
                        ->required(),
                ]),
            Step::make('Delivery')
                ->schema([
                    TextInput::make('address')
                        ->required(),
                ]),
            Step::make('Billing')
                ->schema([
                    TextInput::make('billing_email')
                        ->email()
                        ->required(),
                ]),
        ]),
    ]);
```

Use a regular form, since [direct submission](../panels/pages#submitting-a-form-directly) disables the **Next** action. Pressing Enter in a text field activates **Next** or the last step's submit button.

Submitting validates all steps together. [Authorize the write](../security/authorizing-users) in your submit handler.

For an [action modal](#rendering-a-wizard-in-a-modal) or a [create page](#using-a-wizard-to-create-a-record), use `steps()` on the action instead.

## Rendering a submit button on the last step

Pass a [submit action](../actions/overview) to `submitAction()` to show it on the last step instead of below the form. Use `cancelAction()` to display an action on the first step:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Wizard::make([
    Step::make('Order')
        ->schema([TextInput::make('reference')]),
    Step::make('Delivery')
        ->schema([TextInput::make('address')]),
])
    ->cancelAction(Action::make('cancel')
        ->url('/admin/orders'))
    ->submitAction(Action::make('placeOrder')
        ->label('Place order')
        ->submit());
```

By default, the form's submit button is available on every step. Both methods also accept text, an `Htmlable` or a schema. Text alone replaces the button without providing a way to submit. Pass `null` to remove the content.

## Setting a step icon

Use `icon()` to replace the step number with an [icon](primes#showing-an-icon):

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Wizard\Step;

Step::make('Order')
    ->icon(Heroicon::ShoppingBag);
```

<DynamicSetting language="php" methods="icon()" expressions="browser" />

## Customizing the icon for completed steps

Use `completedIcon()` to replace the check mark:

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Wizard\Step;

Step::make('Order')
    ->completedIcon(Heroicon::HandThumbUp);
```

<DynamicSetting language="php" methods="completedIcon()" expressions="browser" />

## Adding descriptions to steps

Use `description()` to display a short description below a step's label:

```php
use Filament\Schemas\Components\Wizard\Step;

Step::make('Order')
    ->description('Review your basket');
```

Use `label()` to change a step's label or `hiddenLabel()` to hide it visually.

<DynamicSetting language="php" methods="description() label() hiddenLabel()" expressions="browser" />

## Setting the default active step

Use `startOnStep()` to choose the initial step, counting visible steps from 1:

```php
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Wizard::make([Step::make('Order'), Step::make('Delivery')])
    ->startOnStep(2);
```

<DynamicSetting language="php" methods="startOnStep()" expressions="browser" />

## Allowing steps to be skipped

Use `skippable()` to allow users to jump to any step. **Next** also skips step validation and its hooks. Submitting still validates the entire form.

```php
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Wizard::make([Step::make('Order'), Step::make('Delivery')])
    ->skippable();
```

<DynamicSetting language="php" methods="skippable()" expressions="browser" />

## Persisting the current step in the URL's query string

Use `persistStepInQueryString()` to remember the current step in the `step` query parameter. Pass a different parameter for each wizard on a page:

```php
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Wizard::make([
    Step::make('Order')->key('order'),
    Step::make('Delivery')->key('delivery'),
])
    ->key('checkout')
    ->persistStepInQueryString('stage');
```

Filament stores only the [absolute step key](overview#setting-component-keys). Give steps explicit keys if their labels repeat or may change. Pass `null` to turn persistence off.

<DynamicSetting language="php" methods="persistStepInQueryString()" expressions="browser" />

## Step lifecycle hooks

Use `beforeValidation()` to run code just before **Next** validates a step. `afterValidation()` runs only when the step passes:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Schemas\Components\Wizard\Step;

Step::make('Order')
    ->schema([TextInput::make('reference')
        ->required()])
    ->beforeValidation(static function (Get $get, Set $set): void {
        $set('reference', trim((string) $get('reference')));
    })
    ->afterValidation(static function (Get $get, Set $set): void {
        $set('reference', strtoupper($get('reference')));
    });
```

Pass `null` to remove a hook. Put rules that must also run on submission on the fields themselves.

Before validating the step, Filament converts values set by `beforeValidation()`, restores protected values and fills defaults for new fields.

You may also [validate part of a form from a custom writing method](custom-components#changing-the-forms-state-from-a-method).

### Preventing the next step from being loaded

Throw `Halt` from either step hook to stay on the current step:

```php
use Filament\Forms\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;

Step::make('Order')
    ->afterValidation(static function (Get $get): void {
        if ($get('status') === 'paused') {
            throw new Halt;
        }
    });
```

In an [action handler](../actions/overview#running-code-before-or-after-an-action), call `$action->halt()` instead.

## Using grid columns within a step

Use `columns()` to customize the [grid](layouts#grid-system) inside a step:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Wizard\Step;

Step::make('Delivery')
    ->columns(2)
    ->schema([TextInput::make('city'), TextInput::make('postcode')]);
```

## Customizing the wizard header

Use `label()` to name the list of steps, `hiddenHeader()` to hide it or `contained(false)` to remove the surrounding card:

```php
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Wizard::make([Step::make('Order'), Step::make('Delivery')])
    ->label('Checkout')
    ->contained(false);
```

<DynamicSetting language="php" methods="label() hiddenHeader() contained()" expressions="browser" />

## Customizing the wizard action objects

Use `nextAction()` and `previousAction()` to customize the [actions](../actions/overview) that move between steps:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Wizard::make([Step::make('Order'), Step::make('Delivery')])
    ->nextAction(static fn (Action $action): Action => $action->label('Continue to delivery'))
    ->previousAction(static fn (Action $action): Action => $action->label('Back to order'));
```

Pass `null` to restore the default action.

## Changing the steps dynamically

`Wizard::make()` and `steps()` accept a callback that returns the steps for the current draft. Use `visible()` on a step to [show it conditionally](overview#hiding-components) without rebuilding the list:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Wizard::make(static function (Get $get): array {
    $steps = [Step::make('Order')
        ->schema([Toggle::make('delivery')
            ->live()])];

    if ($get('delivery')) {
        $steps[] = Step::make('Delivery')
            ->schema([TextInput::make('address')
                ->required()]);
    }

    $steps[] = Step::make('Billing')
        ->schema([TextInput::make('billing_email')]);

    return $steps;
});
```

## Lazy loading step content

Pass a [lazy-loaded schema](overview#lazy-loading-a-child-schema) to `schema()` to delay rendering the step content until the user reaches it:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Filament\Schemas\Components\Wizard\Step;

Step::make('Delivery')
    ->key('delivery')
    ->schema(Schema::make()
        ->lazyLoaded()
        ->components([TextInput::make('address')]));
```

## Rendering a wizard in a modal

Use `steps()` instead of `schema()` on a [writing action](../actions/modals). The modal supplies the cancel and submit actions, and shows the submit action only on the last step:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;

Action::make('invite')
    ->steps([
        Step::make('Contact')
            ->schema([TextInput::make('email')
                ->email()
                ->required()]),
        Step::make('Access')
            ->schema([TextInput::make('role')
                ->required()]),
    ])
    ->modifyWizardUsing(static fn (Wizard $wizard): Wizard => $wizard->label('Invitation'))
    ->action(static function (array $data): void {
        // Check permission to assign `$data['role']` before inviting `$data['email']`.
    });
```

Pass `null` to `modifyWizardUsing()` to remove the customization. Calling `schema()` after `steps()` replaces the wizard.

<DynamicSetting language="php" methods="startOnStep() skippableSteps()" expressions="browser" />

Callbacks for `steps()`, `startOnStep()` and `skippableSteps()` read the modal's draft and may also request the owning `Action`.

## Using a wizard to create a record

Set `steps()` on the resource's [create action](../actions/create). Register a [create page](../resources/creating-records) to open the wizard on its own page instead of in a modal:

```php
use App\Models\Project;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Wizard\Step;

$projects = Resource::make(Project::class)
    ->actions([
        CreateAction::make()
            ->steps([
                Step::make('Project')
                    ->schema([TextInput::make('name')
                        ->required()]),
                Step::make('Publishing')
                    ->schema([TextInput::make('status')
                        ->default('draft')]),
            ]),
    ])
    ->pages([
        'create' => CreateRecord::route('/create'),
    ]);
```

To create only one record when the same submission arrives twice, make the create action [retryable](../resources/creating-records#retrying-a-submission-safely).

You may also use `steps()` on an [edit action](../actions/edit). The modal and [full-page edit form](../actions/edit#displaying-the-form-on-a-page) both load the record into the wizard.
