---
title: Overview
---

## Adding actions to a schema

Use `Action` to name something the user can do. The name is its local schema key. Filament turns `viewProjects` into “View projects” unless you override `label()`. Give each action at the same address a unique key, even when its label changes.

Choose how to present the action independently of what it does. These alternatives navigate to the same URL:

```php
use Filament\Heroicon;
use Filament\Actions\Action;

Action::make('viewProjects')
    ->url('/admin/projects');

Action::make('view-projects')
    ->link()
    ->url('/admin/projects');

Action::make('view-projects')
    ->iconButton()
    ->icon(Heroicon::ArrowRight)
    ->url('/admin/projects');
```

An icon button's label is its accessible name, even though it is not visible. `icon()` can also add an icon beside a visible label. Use `Heroicon::Trash` for a solid icon that follows the control's size or `Heroicon::OutlinedTrash` for its outline.

Actions, groups and modals also accept [icon names](../../../ui/docs/10-icons.md) such as `'heroicon-trash'` and cases from your own string-backed enums, including in callbacks and expressions. An icon-only button displays its label for an unknown name. Call `icon(null)` to clear the icon.

An action draws its trigger as a button by default. `button()`, `link()`, `iconButton()` and `badge()` switch it to another kind without changing the operation. A link-styled action still renders a button; a button-styled URL still renders a link. An icon button requires an icon. `label()`, `icon()`, `url()`, `hidden()` and `disabled()` accept callbacks or expressions. An action's `schema()` defines modal content, not inline children. A button does not accept named slots.

Settings that also present the action's modal, such as `label()`, `color()` and `icon()`, belong to the action. Settings that only change how the trigger is drawn belong to the trigger object: pass `Button`, `Link`, `IconButton` or `Badge` from `Filament\Schemas\Components` to `trigger()`, or pass a callback that customizes the trigger the action ends up with:

```php
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Schemas\Components\IconButton;
use Filament\Schemas\Components\Trigger;
use Filament\Size;

Action::make('delete')
    ->icon(Heroicon::Trash)
    ->color('danger')
    ->trigger(IconButton::make()->size(Size::Small)->tooltip('Delete this post'));

Action::make('archive')
    ->link()
    ->trigger(static fn (Trigger $trigger): Trigger => $trigger->tooltip('Archive this post'));
```

An explicit trigger or shortcut wins over the default a slot, such as a field's hint, gives its actions, whatever order you call them in. Trigger callbacks run on whichever trigger wins, so they also customize that default. Inside an action group's dropdown, every action is drawn as a `DropdownItem`, and its callbacks receive that item.

Use `color()` on a button, link or icon button to choose a semantic color such as `'danger'`, a Tailwind palette such as `Filament\Color::Indigo`, or a [custom stylesheet color](../../../ui/docs/09-colors.md#defining-stylesheet-values-and-surfaces) such as `'navy'`. You can also pass a case from your own string-backed enum. Call `color(null)` to restore the default for that action. Keep the label meaningful without relying on color alone.

<DynamicSetting language="php" methods="label() icon() color() url() hidden() disabled()" expressions="browser" />

## Running a server action

A closure passed to `action()` is a writing method. Inside a form, it runs with pending field hooks and current draft state, without submitting or validating the surrounding form. Outside a form, it has no owner draft and does not rerender other components. Authorize the operation in your callback or application service. Visibility and confirmation are not permission checks.

```php
use Filament\Forms\Set;
use Filament\Actions\Action;

Action::make('reset-title')
    ->action(static function (Set $set): void {
        $set('title', 'Untitled');
    });
```

Place this example inside a form with a `title` field. The callback supports the same utility injection as other schema callbacks, including `Get`, `Set`, `Context`, the request, the bound subject and application services. The operation setters `action()`, `url()`, `submit()` and `close()` replace the previous operation; `action(null)` clears the operation. Modal configuration is independent: `modal()` or `requiresConfirmation()` wraps whichever operation is configured, in either call order. You may pass `Method::make(...)` for a reading method or `Method::write(...)` explicitly.

The button prevents repeated execution while a request is pending. A failed writing request inside a form uses the form's error display; a reading action or standalone button displays a safe error beside itself. To show notifications, set `successNotificationTitle()` or `failureNotificationTitle()`. To redirect after success, pass a trusted URL to `successRedirectUrl('/admin/teams')`. `failureRedirectUrl()` redirects after a failure, but not after invalid input, so the user can correct it.

<DynamicSetting language="php" methods="successNotificationTitle() failureNotificationTitle() successRedirectUrl() failureRedirectUrl()" expressions="browser" />

### Authorizing and controlling execution

Pass a Laravel Gate ability to `authorize()` to check the bound subject, or supply a boolean or callback returning a boolean or Laravel authorization response. Filament hides denied actions and checks again on requests, including preparation. Check any specific record selected by browser input in your handler, too.

```php
use Filament\Actions\Action;
use Illuminate\Http\Request;

Action::make('clearDraft')
    ->authorize('clear-draft')
    ->rateLimit(5)
    ->before(static function (Action $action, Request $request): void {
        if (! $request->session()->has('draft')) {
            $action->cancel();
        }
    })
    ->action(static function (Request $request): void {
        $request->session()->forget('draft');
    })
    ->successNotificationTitle('Draft cleared');
```

`rateLimit(5, decaySeconds: 60)` uses Laravel's rate limiter to allow five executions after validation per page path, action path and user (IP address for guests). The path includes the action's owners, so `billing.send` and `reports.send` have separate limits. All rows of a repeater share the limit for the same action. Pass `null` to remove the limit.

`before()` runs after validation and rate limiting. `after()` runs if the handler returns normally and can request `$result`. Both receive the same utilities as the handler. Both require a reading or writing `action()` handler. If you replace the handler with `url()`, `submit()` or `close()`, clear the hooks with `before(null)` and `after(null)`.

<DynamicSetting language="php" methods="authorize() rateLimit() databaseTransaction()" expressions="none" />

Call `$action->halt()` to stop and leave the dialog open, or `$action->cancel()` to stop and dismiss it. Neither publishes action draft changes or signals success. `databaseTransaction()` wraps the hooks and handler on Laravel's default connection. Exceptions, halting and cancelling roll back by default. To commit writes made before stopping, use `halt(shouldRollBackDatabaseTransaction: false)` or `cancel(shouldRollBackDatabaseTransaction: false)`. The transaction does not cover parent field hooks, explicit modal form persistence, session changes or other external side effects.

Use `validateParentForm()` on a writing action to require a valid parent draft. Filament validates before opening the action's modal and again when the action runs. A direct action validates once. Before validation, Filament runs pending field hooks and fills defaults for any fields they reveal. This never saves the parent or calls its `submitUsing()` handler. Errors appear on the parent form. Request `array $parentData` for the validated, transformed parent values, separately from the action's own `$data`.

For nested actions, `$context->getAncestorDrafts()` returns snapshots of earlier surface owners, outermost first, excluding the current owner. These are **unvalidated drafts**, not submitted data. Use `Get` for the immediate owner.

## Asking for confirmation

Call `requiresConfirmation()` to ask before running an action. Filament provides the dialog and its Cancel and Confirm buttons:

```php
use Filament\Actions\Action;

Action::make('leaveEditor')
    ->url('/admin/projects')
    ->requiresConfirmation();
```

Confirming follows the URL. Opening the default confirmation makes no request unless you enable `validateParentForm()` on a writing action. Cancelling makes no request. The dialog focuses Cancel first and returns focus on dismissal. While the operation runs, Filament blocks repeated submissions and dismissal. Failure leaves the dialog open with an error.

To ask only in certain circumstances, pass a condition such as `requiresConfirmation(Expression::state('status')->is('published'))`. `false` skips a simple confirmation without clearing its settings. It never skips an action schema, a read-only dialog or a modal with its own content or form. Always authorize the operation on the server.

## Collecting input before running an action

Use `schema()` on the action when the operation needs input. Filament creates the modal and form, validates the input and passes the transformed `$data` to `action()`. You don't need to create a `Modal` or `Form`. You can mix fields, read-only content and nested actions. There is no direct method that skips validation.

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Actions\Action;

Action::make('editTitle')
    ->fillForm(['title' => Expression::state('title')])
    ->schema([
        TextInput::make('title')
            ->required()
            ->maxLength(80),
    ])
    ->action(static function (array $data, Set $set): void {
        $set('title', $data['title']);
    });
```

Place this action inside a form with a `title` field. An array passed to `fillForm()` initializes the editor from the owner's current state using the same [binding rules](02-modals.md#initializing-from-the-current-owner-draft) as an explicit form.

To [preview fields](../05-infolists/01-overview.md#showing-entries-alongside-fields) alongside the inputs, pass a `Schema` with `fromState()` to `schema()`. Its entries read the editor's draft and don't add anything to the submitted `$data`.

In the action handler, `Get`, `Set`, `$formState` and the subject refer to the immediate owner, so applying this edit changes only the parent's title. Throw `ValidationException::withMessages()` to reject the edit. Filament discards rejected draft writes and subject replacements, but cannot undo database writes, other side effects or in-place changes to objects.

If your handler adds repeater items to the owner, check the owner's item limit **before** writing to the database. Filament checks that limit after the action transaction ends. If the change exceeds the limit, the user can retry the edit and repeat the write. Alternatively, save in an explicit form's `submitUsing()` and use `applyUsing()` only to update the draft.

To prepare values in PHP instead, pass a callback to `fillForm()`. Its result goes through normal form filling, including field transformations and conversion to browser values. `schema()` accepts an array, a `Schema` or a callback returning either:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Actions\Action;

Action::make('editTitle')
    ->fillForm(static fn (Get $get): array => ['title' => trim((string) $get('title'))])
    ->schema(static fn (Get $get): array => [
        TextInput::make('title')
            ->label($get('type') === 'book' ? 'Book title' : 'Title')
            ->required(),
    ])
    ->action(static function (array $data, Set $set): void {
        $set('title', $data['title']);
    });
```

Both callbacks can request the opening owner's `Get`, subject and mount `$arguments`. By default Filament prepares the schema when the modal opens. With `Modal::make()->lazy(false)`, PHP prepares it during rendering without opening arguments. Keep these callbacks read-only: they may run again on later requests. Treat arguments and draft values as untrusted and authorize access before loading data.

Use `arguments(['source' => 'teams'])` to provide browser defaults for direct execution or opening a modal. A submitter's arguments override matching mount arguments on submission. **The browser can change or omit every argument.** Validate `$arguments` separately from form input and never use their presence as proof that a particular button was clicked.

<DynamicSetting language="php" methods="arguments()" expressions="none" />

`schema()` and `fillForm()` replace their own settings independently. Pass `null` to clear each one. `fillForm()` requires an action schema and a writing handler. Without an operation, an action schema shows [read-only content](02-modals.md#showing-read-only-content). Do not combine it with a URL, reading method, footer command or a modal's own `schema()`, `fill()` or `applyUsing()`. Use the explicit API below for more complex layouts.

## Opening another action after success

Call `$action->replace()` with a sibling action's local key and optional opening arguments. This opens the next dialog without running its handler. For example, collect an email address and replace the editor with a read-only preview:

```php
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Modal;

ActionGroup::make('tools')
    ->actions([
        Action::make('invite')
            ->schema([
                TextInput::make('email')
                    ->email()
                    ->required(),
            ])
            ->action(static function (Action $action, array $data): void {
                $action->replace('review', ['email' => $data['email']]);
            }),
        Action::make('review')
            ->hiddenTrigger()
            ->modal(Modal::make()
                ->heading('Invitation preview')
                ->icon(Heroicon::Envelope))
            ->schema(static fn (array $arguments): array => [
                Text::make(is_string($arguments['email'] ?? null) ? 'Prepared for ' . $arguments['email'] : 'No recipient selected.'),
            ]),
    ]);
```

Unlike `hidden()`, `hiddenTrigger()` hides only the dialog's button. Call `hiddenTrigger(false)` to restore it. Keep the preview lazy so its schema can read `$arguments` when it opens. **These arguments pass through the browser**, even when they came from validated data. Authorize the next action independently and check any record identifiers before loading data.

You can request a replacement in the handler or its `before()` or `after()` hook. The last request applies only to that invocation. It doesn't change the result, skip hooks or interrupt a transaction. Failures, `halt()` and `cancel()` prevent replacement.

A replacement opens instead of following `successRedirectUrl()`. A submitter with `resetFormAfterSubmit()` resets the editor instead of opening the next dialog.

## Customizing repeater buttons

Each customization callback receives a fresh `Action` with the repeater operation already configured. A required action form validates that invocation only. Users can still change the draft in other ways, so enforce rules about the final collection when validating or persisting the surrounding form.

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

Repeater::make('members')
    ->addAction(static fn (Action $action): Action => $action
        ->label('Invite member')
        ->icon(Heroicon::Plus)
        ->modal(Modal::make()->heading('Add a member to this draft?')))
    ->moveUpAction(static fn (Action $action): Action => $action
        ->iconButton()
        ->icon(Heroicon::ArrowUp))
    ->schema([TextInput::make('name')]);
```

The available callbacks are `addAction()`, `addBetweenAction()`, `moveUpAction()`, `moveDownAction()`, `cloneAction()` and `deleteAction()`. All defaults use `Action`; item toolbar buttons use its `link()` presentation. You may mutate the supplied button and return nothing, return it fluently, or return another schema component. Replacing the component or its `action()` also replaces its default operation.

Calling a customization method again replaces its callback; passing `null` restores its default. Item callbacks run inside the item's state scope, while the add callback runs inside the repeater's scope. They support utility injection and item context. The repeater's capability settings still control which buttons appear, and its default operations recheck those settings and processing limits on the server.
