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

You may load the form's initial values each time the page renders, such as a record's attributes, using the `fillUsing()` method. The callback returns an array nested by state path, or `null`:

```php
use Filament\Forms\Components\Form;

Form::make('settings')
    ->fillUsing(static fn (): array => ['site_name' => 'Acme Inc.']);
```

Fields without a value there use their [default](#setting-the-default-value-of-a-field). A `null` in the fill counts as a value and replaces the default. To use the default, leave the key out.

<DynamicSetting language="php" methods="fillUsing()" expressions="none" />

Each field converts its filled value to the type its React component sends back, so a text input's integer becomes text. When a dynamic section adds a field, [persistence](persistence#mapping-allowed-attributes) checks the record for a stored value before using the default.

### Changing a field's filled value

You may transform a loaded value or default using the field's `fillUsing()` method. It receives the raw value as `$state`, before the field normalizes it for the browser:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('slug')
    ->fillUsing(static fn (?string $state): string => strtolower(trim($state ?? '')));
```

It also runs for defaults filled later, such as the fields of a new repeater item, but not for values from the browser or hooks. Return the transformed value instead of setting it.

<DynamicSetting language="php" methods="fillUsing()" expressions="none" />

Fields fill in schema order, so a callback that reads a sibling sees its transformed value only if the sibling comes first.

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

Submitting runs the hooks of any changes not yet sent, validates the values and calls the handler. The form then shows the values that `fillUsing()` loads.

An empty text input or single select submits `null`, and an empty [multiple select](select#multi-select) submits an empty array. Map `$data` to your application's types yourself.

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

The label reads the form's initial state each time the page renders, such as "Create" or "Save" for a new or an existing record. Pass `null` to hide the button when a [modal footer](../actions/modals#customizing-the-footer) submits the form instead.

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

Fields with items, such as repeaters, don't accept a default yet.

To show an existing [file upload](file-upload), fill the form with an authorized application ID.

## Validating fields

You may require a value using the `required()` method. A blank value fails:

<DynamicSetting language="php" methods="required()" expressions="browser" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name')
    ->required();
```

Each field also validates its own value, such as a text input's `maxLength()` or a select's options. Validation runs when the form submits, and each error shows under its field, using the field's label.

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

Each field shows its first failure and stops checking further rules. Put inexpensive rules before database rules to avoid unnecessary queries. Calling `rules()` again adds to the earlier rules, and `rule()` adds one. Both take a `$condition` as their second argument.

The `rules()` method also takes a callback, which works out the rules when the form validates. Use one for rules that depend on other fields:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

TextInput::make('seats')
    ->rules(static fn (Get $get): array => $get('plan') === 'team' ? ['required'] : []);
```

<DynamicSetting language="php" methods="rules()" expressions="none" />

A rule that names another field, such as `same:email` or `required_if:plan,team`, reads it relative to the object holding the field, as `Get` does. Inside a [repeater](repeater) item, `same:email` reads the item's `email`, not the form's. Use `../` to go up a level, or a leading `/` to start from the form, as [comparing with other fields](validation#comparing-with-other-fields) explains. Rule objects, such as `Rule::when()`, don't read paths this way; read the field with `Get` in a `rules()` callback instead.

Rules read values after each field's built-in conversion, such as an empty text input to `null`, and before any `submitUsing()` callback. They include fields left out of the submission with `submitted(false)`. A disabled field or one hidden by a fixed value or callback contributes its protected server value. A field hidden by an expression retains the browser's value. A repeater inside the object holds its items as an array keyed by item key, not as a list.

> [!WARNING]
> Rules see values from the browser. Scope database rules such as `exists()` and `unique()` to the records the user may access, as [authorizing users](../security/authorizing-users#validating-with-the-database) explains.

Laravel exclusion rules, such as `exclude_if`, run first and omit the field from the submit handler and its submission transform. They don't remove it from the rendered form.

### Changing how messages name a field

You may change how validation messages name the field, without changing its label, using the `validationAttribute()` method. It names the field in its built-in messages and its rules' messages:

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

`validated(false)` can't skip validation of a submitted browser value. [Disabled](#disabling-a-field) and [hidden](#hiding-a-field) fields skip validation by default. If you opt into submitting them, Filament validates browser values but normally skips protected server values. [File uploads](file-upload) also validate submitted server values because access can change. A repeater that skips validation skips the fields inside its items too.

## Disabling a field

You may stop the user changing a field's value using the `disabled()` method:

<DynamicSetting language="php" methods="disabled()" expressions="browser" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name')
    ->disabled();
```

A disabled field keeps its initial value, or its default when the fill has none. It isn't submitted, its hook doesn't run, and a method can't change it.

You may submit a disabled field anyway using the `submittedWhenDisabled()` method. The submit handler then receives the value the server has for it, not the browser's:

<DynamicSetting language="php" methods="submittedWhenDisabled()" expressions="server" />

```php
use Filament\Forms\Components\TextInput;

TextInput::make('slug')
    ->disabled()
    ->submittedWhenDisabled();
```

Don't disable a field based on its own value, since restoring its server value can reverse the decision. Read another field or the request instead.

## Hiding a field

You may hide a field using the `hidden()` method, or show it using its opposite, the `visible()` method:

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('company_name')
    ->visible(Expression::state('type')->is('company'));
```

A hidden field isn't validated or submitted, its hook doesn't run, and its methods can't be called. It keeps its place, so it shows there again. A field that an expression hides is still sent to the browser, so hide what the user mustn't see with a fixed value or a callback.

You may submit a hidden field anyway using the `submittedWhenHidden()` method:

<DynamicSetting language="php" methods="submittedWhenHidden()" expressions="server" />

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('company_name')
    ->visible(Expression::state('type')->is('company'))
    ->submittedWhenHidden();
```

A field hidden by a fixed value or a callback submits the value the server has for it, as a disabled field does. A field that an expression hides submits the browser's value, which is validated. A field that is both hidden and disabled needs both methods, and a [repeater](repeater) that opts in submits the fields inside its items too.

## Changing a field's submitted value

<DynamicSetting language="php" methods="submitUsing()" expressions="none" />

You may transform a field's value before the submit handler receives it using the `submitUsing()` method, such as to hash a password. It runs only when the form saves, after validation and the field's built-in submitted-value conversion. Calling it again replaces the previous callback:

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

The `aboveErrorMessage()` and `belowErrorMessage()` slots show only while the field has a validation error. With an [inline label](#displaying-a-fields-label-inline), `belowLabel()` sits under the label, and `aboveContent()` sits above the input.

## Adding extra HTML attributes to a field

You may pass extra HTML attributes to the field's outer element using the `extraAttributes()` method, such as a text input's wrapper around its input. A component's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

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

Every callback, whether it works out a [setting](../schemas/expressions) or is a callback such as `fillUsing()` or a hook, requests only the arguments it needs, by name or type, in any order:

- `Context $context` is the scoped context.
- `Request $request` is the current request. Use `#[CurrentUser]` to inject the logged-in user.
- `$subjectType`, `$subject` and `$parentSubject`, or the [subject's](subjects) class type, expose the nearest subject separately from unvalidated state.
- `Get $get` and `Set $set`, from `Filament\Forms`, read and write values relative to the component's container, such as a sibling field's name. Each leading `../` leaves one level, such as a [repeater](repeater) item, and a leading `/` starts from the form.
- `FormState $formState`, from `Filament\Forms`, is the whole form's state, read and written by absolute state path.
- `$state` is the current field's value, and `$old`, in a [hook](live-updates#running-a-hook-when-a-field-changes), is its value before the change.
- `$component`, or the component's class type, is the current component.

Other parameters resolve through Laravel's container, including contextual attributes such as `#[Config]`. A parameter with a default may be left unresolved; an unresolved required parameter fails clearly.

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

TextInput::make('slug')
    ->helperText(static fn (Get $get): string => 'Address: /' . $get('slug'));
```

Callbacks may run several times per request, so keep them free of side effects. Only [hooks](live-updates#running-a-hook-when-a-field-changes) and component methods change the form's state; other callbacks get their own copy of it.
