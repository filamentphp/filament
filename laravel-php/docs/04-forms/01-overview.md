---
title: Overview
---

## Introduction

A form holds fields, loads their values, validates them and passes them to your submit handler. Create one with `Form::make()`, passing its [key](../schemas/overview#setting-component-keys), and add it to a page's schema:

```php
use App\Models\User;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Illuminate\Container\Attributes\CurrentUser;

Page::make('settings')
    ->content([
        Form::make('settings')
            ->fillUsing(static fn (#[CurrentUser] User $user): array => [
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->schema([
                TextInput::make('name')
                    ->required(),
                TextInput::make('email')
                    ->email()
                    ->required(),
            ])
            ->submitUsing(static function (#[CurrentUser] User $user, array $data): void {
                $user->name = $data['name'];
                $user->email = $data['email'];
                $user->saveOrFail();
            }),
    ]);
```

To load and save an Eloquent record instead, use [persistence](persistence). To give callbacks a record without saving it, bind a [subject](subjects).

## Adding fields

Filament provides these fields:

- [Text input](text-input)
- [Select](select)
- [File upload](file-upload)
- [Repeater](repeater)

You may also build your own [custom fields](custom-fields).

A field's name is its [state path](../schemas/overview#nesting-state) relative to the components around it, and its [key](../schemas/overview#setting-component-keys) unless you set another.

## Filling a form

You may load the form's initial values, such as a record's attributes, using the `fillUsing()` method. It runs each time the page renders and returns an array nested by state path, or `null`:

```php
use Filament\Forms\Components\Form;

Form::make('settings')
    ->fillUsing(static fn (): array => ['site_name' => 'Acme Inc.']);
```

Fields missing from the array use their [default](#setting-the-default-value-of-a-field). A `null` value replaces the default.

<DynamicSetting language="php" methods="fillUsing()" expressions="none" />

### Changing a field's filled value

You may transform a field's loaded value or default using its `fillUsing()` method, which receives the value as `$state`:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('slug')
    ->fillUsing(static fn (?string $state): string => strtolower(trim($state ?? '')));
```

It doesn't run for values from the browser or hooks.

<DynamicSetting language="php" methods="fillUsing()" expressions="none" />

Fields fill in schema order, so a callback sees a sibling's transformed value only if the sibling comes first.

## Submitting a form

<DynamicSetting language="php" methods="submitUsing()" expressions="none" />

You may handle a valid submission using the `submitUsing()` method. The handler receives the values of the form's enabled, visible fields as `$data`, nested by state path:

```php
use Filament\Forms\Components\Form;

Form::make('settings')
    ->submitUsing(static function (array $data): void {
        // Save `$data`...
    });
```

> [!WARNING]
> The submitted values come from the browser, so check what the user may change from the request, as [authorizing users](../security/authorizing-users) explains.

After the handler runs, the form shows the values that `fillUsing()` loads.

An empty text input or single select submits `null`, and an empty [multiple select](select#multi-select) submits an empty array.

You may request `array $arguments` to read the [submit action's arguments](../actions/modals#customizing-the-footer), which come from the browser.

### Returning validation errors from the submit handler

Throw Laravel's `ValidationException` to show messages under fields by state path. Other exceptions, such as `abort(409)`, fail the request:

```php
use Filament\Forms\Components\Form;
use Illuminate\Validation\ValidationException;

Form::make('settings')
    ->submitUsing(static function (array $data): void {
        if ($data['site_name'] === 'admin') {
            throw ValidationException::withMessages(['site_name' => 'This name is reserved.']);
        }
    });
```

For a [repeater](repeater), use positions in the list your handler receives, starting at `0`. For example, `teams.0.members.1.email` is the second member of the first team.

### Changing the submit button's label

You may set the label of the submit button using the `submitActionLabel()` method:

```php
use Filament\Forms\Components\Form;

Form::make('settings')
    ->submitActionLabel('Save settings');
```

<DynamicSetting language="php" methods="submitActionLabel()" expressions="server" />

A callback reads the form's initial state, such as to show "Create" or "Save" for a new or an existing record. Pass `null` to hide the button when a [modal footer](../actions/modals#customizing-the-footer) submits the form instead.

## Setting a field's label

A field's label comes from its name until you set one, so `support_email` is labelled "Support email". You may set another using the `label()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->label('Full name');
```

<DynamicSetting language="php" methods="label()" expressions="browser" />

For example, change the label by account type:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->label(Expression::when(Expression::state('type')->is('company'), 'Company name', 'Full name'));
```

### Hiding a field's label

You may hide a field's label using the `hiddenLabel()` method. Screen readers still read it, so keep a meaningful label instead of setting an empty one:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->hiddenLabel();
```

<DynamicSetting language="php" methods="hiddenLabel()" expressions="browser" />

### Displaying a field's label inline

You may show a field's label beside its content instead of above it using the `inlineLabel()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->inlineLabel();
```

<DynamicSetting language="php" methods="inlineLabel()" expressions="browser" />

To show every label in a schema inline, call `inlineLabel()` on the schema. A field can opt out with `inlineLabel(false)`:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;

Form::make('settings')
    ->schema(Schema::make()->inlineLabel()->components([
        TextInput::make('site_name'),
        TextInput::make('support_email')
            ->inlineLabel(false),
    ]));
```

## Adding a hint to a field

You may show a hint beside a field's label using the `hint()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('password')
    ->hint('At least 12 characters');
```

<DynamicSetting language="php" methods="hint() hintIcon() hintIconTooltip() hintColor()" expressions="browser" />

You may add an icon with `hintIcon()`, whose second argument is its tooltip, and change the color of the hint and its icon with `hintColor()`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;

TextInput::make('password')
    ->hint('At least 12 characters')
    ->hintIcon(Heroicon::InformationCircle, 'Use a passphrase you don\'t use anywhere else.')
    ->hintColor('warning');
```

You may add [actions](../actions/overview) to the hint using the `hintAction()` method. Each call adds another action, and `hintActions()` adds several:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;

TextInput::make('slug')
    ->hintAction(Action::make('generate'));
```

## Adding helper text

You may set the text shown under a field using the `helperText()` method. Pass `null` to show none:

<DynamicSetting language="php" methods="helperText()" expressions="browser" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('support_email')
    ->helperText('Customers reply to this address.');
```

## Setting the default value of a field

You may set the value a field starts with when the form's fill has none using the `default()` method:

<DynamicSetting language="php" methods="default()" expressions="server" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name')
    ->default('Acme Inc.');
```

A [repeater](repeater#setting-default-items) takes its starting items. To show an existing [file upload](file-upload), fill the form with an authorized application ID.

## Validating fields

You may require a value using the `required()` method. A blank value fails:

<DynamicSetting language="php" methods="required()" expressions="browser" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name')
    ->required();
```

Each field also validates its own settings, such as a text input's `maxLength()` or a select's options.

The [validation](11-validation.md) page lists every validation rule method, such as `in()`, `unique()` and `requiredIf()`.

### Marking a field as required

Required fields show an asterisk after their label. You may hide it, or show it on a field that isn't required, using the `markAsRequired()` method. It doesn't change validation:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->required()
    ->markAsRequired(false);
```

<DynamicSetting language="php" methods="markAsRequired()" expressions="browser" />

### Adding validation rules

You may add Laravel validation rules to a field using the `rules()` method. Pass an array or a pipe-separated string of rule strings, rule objects or Laravel validation closures:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('username')
    ->required()
    ->maxLength(20)
    ->rules(['alpha_dash']);
```

A field stops at its first failing rule, so put database rules last. Calling `rules()` again adds to the earlier rules, `rule()` adds one, and both take a `$condition` as their second argument.

You may pass a callback to `rules()` for rules that depend on other fields:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

TextInput::make('seats')
    ->rules(static fn (Get $get): array => $get('plan') === 'team' ? ['required'] : []);
```

<DynamicSetting language="php" methods="rules()" expressions="none" />

A rule that names another field, such as `same:email`, reads it relative to the object holding the field, as `Get` does, so inside a [repeater](repeater) item it reads the item's `email`. Use `../` or a leading `/` to read outside it, as [comparing with other fields](validation#comparing-with-other-fields) explains. Rule objects, such as `Rule::when()`, don't read paths this way, so use `Get` in a `rules()` callback instead.

Rules see each field's converted value, such as `null` for an empty text input, before `submitUsing()` runs. They include fields left out with `submitted(false)`. A disabled field, or one hidden by a fixed value or callback, gives its server value. A repeater gives its items as an array keyed by item key, not as a list.

> [!WARNING]
> Rules see values from the browser. Scope database rules such as `exists()` and `unique()` to the records the user may access, as [authorizing users](../security/authorizing-users#validating-with-the-database) explains.

Exclusion rules, such as `exclude_if`, leave the field out of the submit handler's `$data`, not out of the form.

### Changing how messages name a field

You may change how validation messages name the field, without changing its label, using the `validationAttribute()` method:

<DynamicSetting language="php" methods="validationAttribute()" expressions="server" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('username')
    ->required()
    ->validationAttribute('login name');
```

An empty username now shows "The login name field is required." Pass `null` to name the field by its label again.

### Changing built-in validation messages

You may replace the messages of a field's validation using the `validationMessages()` method. Key each message by the Laravel rule that fails. `:attribute` in a message names the field, and `:max` gives the limit:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('nickname')
    ->required()
    ->maxLength(30)
    ->validationMessages([
        'required' => 'We need your :attribute.',
        'max' => 'Keep your :attribute to :max characters.',
    ]);
```

<DynamicSetting language="php" methods="validationMessages()" expressions="server" />

These messages also apply to the rules you add with `rules()`. Calling `validationMessages()` again replaces the previous messages.

### Skipping validation of a field that isn't submitted

A field with `submitted(false)` still validates. You may skip all its validation, built-in and `rules()`, by passing `false` to the `validated()` method:

<DynamicSetting language="php" methods="validated()" expressions="server" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('token')
    ->submitted(false)
    ->validated(false)
    ->rules(['min:10']);
```

`validated(false)` can't skip validating a value the browser submits. [Disabled](#disabling-a-field) and [hidden](#hiding-a-field) fields skip validation, unless they submit the browser's value or are [file uploads](file-upload) that submit their server value.

## Disabling a field

You may stop the user changing a field's value using the `disabled()` method:

<DynamicSetting language="php" methods="disabled()" expressions="browser" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name')
    ->disabled();
```

A disabled field keeps its initial value. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `submittedWhenDisabled()` method. The submit handler then receives the value the server has for it, not the browser's:

<DynamicSetting language="php" methods="submittedWhenDisabled()" expressions="server" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('slug')
    ->disabled()
    ->submittedWhenDisabled();
```

Don't disable a field based on its own value. Read another field or the request instead.

## Hiding a field

You may hide a field using the `hidden()` method, or show it using its opposite, the `visible()` method:

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('company_name')
    ->visible(Expression::state('type')->is('company'));
```

A hidden field isn't validated or submitted, its hook doesn't run, and its methods can't be called. A field that an expression hides is still sent to the browser, so hide what the user mustn't see with a fixed value or a callback.

You may submit a hidden field anyway using the `submittedWhenHidden()` method:

<DynamicSetting language="php" methods="submittedWhenHidden()" expressions="server" />

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('company_name')
    ->visible(Expression::state('type')->is('company'))
    ->submittedWhenHidden();
```

A field hidden by a fixed value or a callback submits the value the server has for it, and one that an expression hides submits the browser's value. A field that is both hidden and disabled needs both methods.

## Changing a field's submitted value

<DynamicSetting language="php" methods="submitUsing()" expressions="none" />

You may transform a field's value before the submit handler receives it using the `submitUsing()` method, such as to hash a password. It runs after validation, including when an action validates the form without saving it, so keep it free of side effects:

```php
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Hash;

TextInput::make('password')
    ->password()
    ->required()
    ->submitUsing(static fn (string $state): string => Hash::make($state));
```

### Leaving a field out of the submission

You may leave a field out of the values the submit handler receives by passing `false` to the `submitted()` method. It still validates:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('password_confirmation')
    ->password()
    ->submitted(false);
```

<DynamicSetting language="php" methods="submitted()" expressions="server" />

For example, keep an empty password from replacing the current one:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('password')
    ->password()
    ->submitted(Expression::state('password')->isFilled());
```

## Autofocusing a field when the page loads

You may focus a field when its page loads using the `autofocus()` method. Typically, you should autofocus only the first significant field on a page:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->autofocus();
```

<DynamicSetting language="php" methods="autofocus()" expressions="none" />

## Adding extra content to a field

Fields have slots where you may add text, [schema components](../schemas/overview) and [actions](../actions/overview):

- `aboveLabel()`
- `beforeLabel()`
- `afterLabel()`
- `belowLabel()`
- `aboveContent()`
- `beforeContent()`
- `afterContent()`
- `belowContent()`
- `aboveErrorMessage()`
- `belowErrorMessage()`

Pass a string, a component, or an array of them. Pass `null` to empty the slot:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->belowContent([
        'This is the user\'s full name.',
        Action::make('generate'),
    ]);
```

<DynamicSetting language="php" methods="aboveLabel() belowContent()" expressions="none" />

The `aboveErrorMessage()` and `belowErrorMessage()` slots show only while the field has a validation error.

## Adding extra HTML attributes to a field

You may pass extra HTML attributes to the field's outer element using the `extraAttributes()` method. The component's own attributes take precedence, except `class`, which is merged, and event handler attributes are ignored:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->extraAttributes(['title' => 'Text input']);
```

Calling `extraAttributes()` again replaces the previous attributes. Pass `merge: true` to add to them instead.

<DynamicSetting language="php" methods="extraAttributes()" expressions="none" />

### Adding extra HTML attributes to the input element of a field

You may pass extra HTML attributes to the field's input element using the `extraInputAttributes()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('categories')
    ->extraInputAttributes(['width' => 200]);
```

<DynamicSetting language="php" methods="extraInputAttributes()" expressions="none" />

### Adding extra HTML attributes to the field wrapper

You may pass extra HTML attributes to the wrapper around the field's label and content using the `extraFieldWrapperAttributes()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('categories')
    ->extraFieldWrapperAttributes(['class' => 'components-locked']);
```

<DynamicSetting language="php" methods="extraFieldWrapperAttributes()" expressions="none" />

Both methods take `merge: true`, as `extraAttributes()` does.

## Field callbacks

Every callback, whether it works out a [setting](../schemas/expressions) or is a callback such as `fillUsing()` or a hook, may request these arguments by name or type, in any order:

- `Context $context` is the scoped context.
- `Request $request` is the current request. Use `#[CurrentUser]` to inject the logged-in user.
- `$subjectType`, `$subject` and `$parentSubject`, or the [subject's](subjects) class type, are the nearest subject.
- `Get $get` and `Set $set`, from `Filament\Forms`, read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `FormState $formState`, from `Filament\Forms`, is the whole form's state, read and written by absolute state path.
- `$state` is the current field's value, and `$old`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is its value before the change.
- `$component`, or the component's class type, is the current component.

Other parameters resolve through Laravel's container, including contextual attributes such as `#[Config]`.

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

TextInput::make('slug')
    ->helperText(static fn (Get $get): string => 'Address: /' . $get('slug'));
```

Callbacks may run several times per request, so keep them free of side effects. Only [hooks](live-updates#running-a-hook-when-a-field-changes) and component methods change the form's state.
