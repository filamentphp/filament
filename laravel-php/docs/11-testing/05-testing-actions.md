---
title: Testing actions
---

## Calling an action in a test

Pass the action's name to `callAction()` on a [page](overview). The examples use a project page where you've already signed in as a member of the `north` organization.

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects/7')
    ->callAction('archive')
    ->assertActionOutcome('success')
    ->assertNotified('Project archived')
    ->assertRedirect('/workspace/north/projects');
```

For an action class with a `getDefaultName()` method, you can pass the class name instead.

## Passing arguments and filling a dialog

Use `arguments` for the values passed to the action and `data` for the fields in its dialog:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects/7')
    ->callAction('archive', data: ['reason' => 'Complete'], arguments: ['source' => 'review'])
    ->assertHasNoActionErrors();
```

## Testing an action in a section

Pass a `TestAction` instead of a name to target a specific component. Use `schemaComponent()` to search only within forms. If multiple forms contain a section with the same key, specify the form with `schemaComponent('details', schema: 'project')`.

```php
use Filament\Actions\Testing\TestAction;

use function Filament\Testing\page;

$archive = TestAction::make('archive')
    ->schemaComponent('details')
    ->arguments(['source' => 'review']);

page($this, '/workspace/north/projects/7')
    ->assertActionVisible($archive)
    ->callAction($archive, data: ['reason' => 'Complete']);
```

## Testing nested actions

Pass an array to open each parent dialog before calling the last action. Dots in a name are literal, so `'edit.archive'` targets one action.

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects/7')
    ->callAction(['edit', 'archive'], data: ['reason' => 'Complete'])
    ->assertActionMounted('edit')
    ->unmountAction()
    ->assertActionNotMounted();
```

## Testing dialog validation

Use `mountAction()` to open the dialog. You can then check its fields and initial values with the [page assertions](overview). Mounting an action without a dialog runs it immediately.

Pass field names or exact validation messages to `assertHasActionErrors()`:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects/7')
    ->mountAction('archive')
    ->assertFormFieldExists('reason')
    ->assertSchemaStateSet(['reason' => 'Complete'])
    ->fillForm(['reason' => ''])
    ->callMountedAction()
    ->assertHasActionErrors(['reason'])
    ->assertHasActionErrors(['reason' => 'The reason field is required.'])
    ->assertActionMounted('archive')
    ->fillForm(['reason' => 'Complete'])
    ->callMountedAction()
    ->assertHasNoActionErrors();
```

## Testing submit buttons

When a button submits a form, check the form's notifications, such as `Saved`. For a dialog's primary form, check the notifications of the action that opened the dialog instead.

Direct submissions don't accept action arguments. Test buttons that use `resetFormAfterSubmit()` in a browser. `callAction()` fails the test before submitting these forms.

## Checking action properties

Use `assertActionExists()` with an optional closure to check the rendered properties. Use `assertActionDoesNotExist()` when the page omits an action entirely.

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects/7')
    ->assertActionExists('archive', static fn (array $props): bool => $props['label'] === 'Archive')
    ->assertActionVisible('archive')
    ->assertActionEnabled('archive')
    ->assertActionDisabled('publish')
    ->assertActionHasLabel('open', 'Open project')
    ->assertActionHasIcon('open', 'heroicon-eye')
    ->assertActionHasColor('open', 'primary')
    ->assertActionHasUrl('open', '/projects/7')
    ->assertActionShouldOpenUrlInNewTab('open');
```

## Testing access

Calling an action sends a request as the signed-in user. For example, if the page hides `archive` from a viewer and the server returns a 404:

```php
use App\Models\User;

use function Filament\Testing\page;

$viewer = User::query()->where('email', 'viewer@example.com')->sole();

page($this->actingAs($viewer), '/workspace/north/projects/7')
    ->assertActionHidden('archive')
    ->callAction('archive', data: ['reason' => 'Complete'])
    ->response->assertNotFound();
```

## Checking outcomes and notifications

Use `assertActionOutcome()` to check a reported outcome such as `success`, `failure`, `partialSuccess` or `unknown`. Use `assertActionHalted()` to distinguish a halt from a validation error that also leaves the dialog open.

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects/7')
    ->callAction('archive', data: ['reason' => 'Review'])
    ->assertActionHalted('archive')
    ->assertNotNotified();
```

`assertNotified()` and `assertNotNotified()` check the last action's notifications. Pass a title, a `Notification` to compare the entire popup except its ID, or no argument to match any notification.

```php
use Filament\Notifications\Notification;

use function Filament\Testing\page;

page($this, '/workspace/north/projects/7')
    ->callAction('archive', data: ['reason' => 'Complete'])
    ->assertNotified(Notification::make()->title('Project archived')->success());
```
