---
title: Actions
---

## Adding actions to a schema

Use `Action` to name something the user can do. The name is its local schema key. Filament turns `viewProjects` into “View projects” unless you override `label()`. Give each action at the same address a unique key, even when its label changes.

Choose how to present the action independently of what it does. These alternatives navigate to the same URL:

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Action;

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

Actions, groups and modals also accept [icon names](../../../ui/docs/07-icons.md) such as `'heroicon-trash'` and cases from your own string-backed enums, including in callbacks and expressions. An icon-only button displays its label for an unknown name. Call `icon(null)` to clear the icon.

Buttons use the regular button appearance by default. Calling `button()`, `link()` or `iconButton()` replaces the previous presentation without changing the operation. A link-styled action still renders a button; a button-styled URL still renders a link. Icon presentation requires an icon. `label()`, `icon()`, `url()`, `hidden()` and `disabled()` accept callbacks or expressions. An action's `schema()` defines modal content, not inline children. A button does not accept named slots.

Use `color()` on a button, link or icon button to choose a semantic color such as `'danger'`, a Tailwind palette such as `Filament\Color::Indigo`, or a [custom stylesheet color](../../../ui/docs/06-colors.md#defining-stylesheet-values-and-surfaces) such as `'navy'`. You can also pass a case from your own string-backed enum. Call `color(null)` to restore the default for that action. Keep the label meaningful without relying on color alone.

<DynamicSetting language="php" methods="label() icon() color() url() hidden() disabled()" expressions="browser" />

## Grouping and styling actions

Use a keyed `ActionGroup` for a dropdown, or call `buttonGroup()` to display the actions together. Its `schema()` can contain only actions and other action groups. The group key becomes part of each child's address, not its state path.

```php
use Filament\Heroicon;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\ActionGroup;

ActionGroup::make('tools')
    ->label('Team tools')
    ->buttonGroup()
    ->schema([
        Action::make('help')
            ->outlined()
            ->size('sm')
            ->icon(Heroicon::ArrowRight)
            ->iconPosition('after')
            ->labeledFrom('md')
            ->badge('New')
            ->tooltip('View team help')
            ->url('/help')
            ->openUrlInNewTab(),
        Action::make('home')
            ->url('/'),
    ]);
```

`size()` and `labeledFrom()` accept `sm`, `md` or `lg`. Keep a meaningful label when showing just an icon below a breakpoint. Use `keyBindings(['ctrl+i'])` for shortcuts and `extraAttributes(['data-testid' => 'invite'])` for additional attributes. The frontend filters attributes; don't rely on arbitrary HTML being applied. Groups also accept `label()`, `icon()`, `color()`, `hidden()` and `disabled()`.

<DynamicSetting language="php" methods="outlined() badge() tooltip()" expressions="browser" />

Use `postToUrl()` for same-origin POST navigation instead of a GET link. Provide a `csrf-token` meta tag in your root view for Laravel's CSRF check. Authorize the destination route independently.

## Running a server action

A closure passed to `action()` is a writing method. Inside a form, it runs with pending field hooks and current draft state, without submitting or validating the surrounding form. Outside a form, it has no owner draft and does not rerender other components. Authorize the operation in your callback or application service. Visibility and confirmation are not permission checks.

```php
use Filament\Forms\Set;
use Filament\Schemas\Components\Action;

Action::make('reset-title')
    ->action(static function (Set $set): void {
        $set('title', 'Untitled');
    });
```

Place this example inside a form with a `title` field. The callback supports the same utility injection as other schema callbacks, including `Get`, `Set`, `Context`, the request, the bound subject and application services. The operation setters `action()`, `url()`, `submit()` and `close()` replace the previous operation; `action(null)` clears the operation. Modal configuration is independent: `modal()` or `requiresConfirmation()` wraps whichever operation is configured, in either call order. You may pass `Method::make(...)` for a reading method or `Method::write(...)` explicitly.

The button prevents repeated execution while a request is pending. A failed writing request inside a form uses the form's error display; a reading action or standalone button displays a safe error beside itself. To show notifications, set `successNotificationTitle()` or `failureNotificationTitle()`. To redirect after success, pass a trusted URL to `successRedirectUrl('/admin/teams')`.

<DynamicSetting language="php" methods="successNotificationTitle() failureNotificationTitle() successRedirectUrl()" expressions="browser" />

### Authorizing and controlling execution

Pass a Laravel Gate ability to `authorize()` to check the bound subject, or supply a boolean or callback returning a boolean or Laravel authorization response. Filament hides denied actions and checks again on requests, including preparation. Check any specific record selected by browser input in your handler, too.

```php
use Filament\Schemas\Components\Action;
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
use Filament\Schemas\Components\Action;

Action::make('leaveEditor')
    ->url('/admin/projects')
    ->requiresConfirmation();
```

Confirming follows the URL. Opening the default confirmation makes no request unless you enable `validateParentForm()` on a writing action. Cancelling makes no request. The dialog focuses Cancel first and returns focus on dismissal. While the operation runs, Filament blocks repeated submissions and dismissal. Failure leaves the dialog open with an error.

To ask only in certain circumstances, pass a condition such as `requiresConfirmation(Expression::state('status')->is('published'))`. `false` skips a simple confirmation without clearing its settings. It never skips an action schema, a read-only dialog or a modal with its own content or form. Always authorize the operation on the server.

### Customizing a modal

Keep the operation and its input on `Action`. Pass a `Modal` to change the dialog's appearance or buttons. Configuring a modal already opens it before the operation, so you only need `requiresConfirmation()` alongside it for a condition:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

Action::make('leaveEditor')
    ->color('danger')
    ->url('/admin/projects')
    ->modal(Modal::make()
        ->heading('Leave the editor?')
        ->description('Your unsaved changes will be lost.')
        ->submitActionLabel('Leave')
        ->cancelActionLabel('Keep editing'));
```

To customize an existing action, pass a callback instead. Each call builds on the previous one. Here the second callback changes the submit label without losing the heading:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

$action = Action::make('leaveEditor')
    ->url('/admin/projects')
    ->requiresConfirmation();

$action->modal(static function (Modal $modal): void {
    $modal->heading('Leave the editor?');
});
$action->modal(static fn (Modal $modal) => $modal->submitActionLabel('Leave'));
```

Each callback runs immediately with a copy of the current modal or a default one. Modify it without returning anything, return it fluently, or return a new `Modal` to replace it. Passing a `Modal` directly also replaces the previous one. `modal(null)` clears the customization. The action keeps its operation, confirmation condition, schema and initial values, so in this example it would show the default confirmation again.

For text that depends on the opening action's draft, pass a callback or expression to `heading()`, `description()` or a label method. PHP evaluates these callbacks when rendering the schema. Expressions follow edits in the browser. The browser receives the text even while the dialog is closed, so don't use a closed dialog to conceal protected information.

<DynamicSetting language="php" methods="requiresConfirmation() heading() description() submitActionLabel() cancelActionLabel()" expressions="browser" />

The default Confirm or Apply button inherits the action's color. If you [replace the footer](#customizing-the-footer), set the color on each footer action separately.

On `Modal`, use `width()` (`sm`, `md`, `lg`, `xl`, `2xl`, `4xl` or `full`), `alignment()` (`Alignment::Start`, `Alignment::Center` or `Alignment::End`), `icon()` and `eyebrow()` to customize the presentation. `slideOverPosition('start')` changes the edge of a slideover. Use `stickyHeader()` or `stickyFooter()` for long content. `closeButton()`, `closeByClickingAway(false)`, `closeByEscaping(false)` and `autofocus(false)` control dismissal and initial focus. Always provide a keyboard-accessible way to dismiss the dialog.

<DynamicSetting language="php" methods="alignment() icon() eyebrow() stickyHeader() stickyFooter() closeButton() closeByClickingAway() closeByEscaping() autofocus()" expressions="browser" />

Call `openFromUrl()` on the opening action to allow a query such as `?action=tools.invite` to open its dialog by absolute key. This does not run the action. Never put draft values or sensitive data in the URL.

### Adding content to a confirmation

Use `Modal::schema()` to add read-only content before running the original operation. A modal with a body normally loads it when opened. Use `lazy(false)` to [preload the content](#preloading-modal-content) instead. A modal without a body opens without a preparation request unless you set `lazy(true)`.

```php
use Filament\Alignment;
use Filament\Forms\Set;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Modal;

Action::make('reset-title')
    ->action(static function (Set $set): void {
        $set('title', 'Untitled');
    })
    ->modal(Modal::make()
        ->heading('Reset the title?')
        ->alignment(Alignment::Center)
        ->lazy(false)
        ->schema([Text::make('Your other unsaved fields will remain unchanged.')])
        ->footer([
            Action::make('keep-title')->close(),
            Action::make('reset-title')->submit(),
        ]));
```

In the body of a form, `submit()` submits the enclosing form. In a modal footer, `submit()` runs the opening operation for a confirmation or submits the primary form configured by `Action::schema()` or `Modal::applyUsing()` for an editor. It never guesses which of several forms to submit. Custom React views can use the shared frontend's [Confirmation or Modal components](../../../ui/docs/05-forms.md#using-dialogs-in-custom-views).

## Collecting input before running an action

Use `schema()` on the action when the operation needs input. Filament creates the modal and form, validates the input and passes the transformed `$data` to `action()`. You don't need to create a `Modal` or `Form`. You can mix fields, read-only content and nested actions. There is no direct method that skips validation.

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Schemas\Components\Action;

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

Place this action inside a form with a `title` field. An array passed to `fillForm()` initializes the editor from the owner's current state using the same [binding rules](#initializing-from-the-current-owner-draft) as an explicit form.

To [preview fields](../05-infolists/01-overview.md#showing-entries-alongside-fields) alongside the inputs, pass a `Schema` with `fromState()` to `schema()`. Its entries read the editor's draft and don't add anything to the submitted `$data`.

In the action handler, `Get`, `Set`, `$formState` and the subject refer to the immediate owner, so applying this edit changes only the parent's title. Throw `ValidationException::withMessages()` to reject the edit. Filament discards rejected draft writes and subject replacements, but cannot undo database writes, other side effects or in-place changes to objects.

If your handler adds repeater items to the owner, check the owner's item limit **before** writing to the database. Filament checks that limit after the action transaction ends. If the change exceeds the limit, the user can retry the edit and repeat the write. Alternatively, save in an explicit form's `submitUsing()` and use `applyUsing()` only to update the draft.

To prepare values in PHP instead, pass a callback to `fillForm()`. Its result goes through normal form filling, including field transformations and conversion to browser values. `schema()` accepts an array, a `Schema` or a callback returning either:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Schemas\Components\Action;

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

Use `arguments(['source' => 'teams'])` to provide browser defaults for direct execution or opening a modal. A submitter's arguments override matching mount arguments on Apply. **The browser can change or omit every argument.** Validate `$arguments` separately from form input and never use their presence as proof that a particular button was clicked.

<DynamicSetting language="php" methods="arguments()" expressions="none" />

`schema()` and `fillForm()` replace their own settings independently. Pass `null` to clear each one. `fillForm()` requires an action schema and a writing handler. Without an operation, an action schema shows [read-only content](#showing-read-only-content). Do not combine it with a URL, reading method, footer command or a modal's own `schema()`, `fill()` or `applyUsing()`. Use the explicit API below for more complex layouts.

## Opening another action after success

Call `$action->replace()` with a sibling action's local key and optional opening arguments. This opens the next dialog without running its handler. For example, collect an email address and replace the editor with a read-only preview:

```php
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\ActionGroup;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Modal;

ActionGroup::make('tools')
    ->schema([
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

## Editing an isolated draft in a modal

For a single set of inputs, start with [the action's schema](#collecting-input-before-running-an-action). Use `Modal::schema()` instead when you need multiple forms or a form with its own persistence. Place fields inside a `Form`. To pass a form's validated data back to the owner, use `Modal::applyUsing()` instead of setting an operation on the opening action. This example captures the owner's unsaved title when PHP resolves the content:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

Action::make('edit-title')
    ->modal(Modal::make()
        ->heading('Edit title')
        ->schema(static function (Get $get): array {
            $title = $get('title');

            return [
                Form::make('editor')
                    ->fillUsing(static fn (): array => ['title' => $title])
                    ->schema([
                        TextInput::make('title')
                            ->required()
                            ->maxLength(80),
                    ])
                    ->submitActionLabel(null),
            ];
        })
        ->applyUsing(form: 'editor', callback: static function (array $data, Set $set): void {
            $set('title', $data['title']);
        }));
```

Place this button inside a form with a `title` field. Opening prepares the schema in a read-only owner context using current parent draft state, without flushing pending parent hooks. The schema callback receives captured mount `$arguments`. Capture any owner values or subject needed by the explicit form here: its fill and submit callbacks run in its own context, not the owner's. `fillUsing()` receives the mount arguments. In the [form's `submitUsing()` callback](../04-forms/01-overview.md#submitting-a-form), submission arguments override matching mount arguments, including when submitting a secondary form. Fields use their normal fill transformations and browser conversions. Keep schema and fill callbacks read-only; they can run again when requests reconstruct the surface. Authorize access before returning protected data, and treat all browser arguments as untrusted.

`applyUsing()` targets the exact local key of an explicit form. Apply runs that form's pending hooks and validation, then its optional `submitUsing()` or persistence in the form's own context. Finally, the handoff callback receives validated `$data`, the form's `$result` and mount `$arguments`. Its `Get`, `Set` and subject refer to the immediate owner. Applying neither submits nor validates the surrounding form. A nested surface updates only its immediate owner's draft; reaching the original form requires another explicit handoff.

Returning `false` is a valid application result, not a rejection. Throw Laravel's `ValidationException::withMessages()` to reject a draft with field errors. If the form has no `submitUsing()` or persistence, you can reject the handoff this way and let the user correct the draft and try again.

There is no automatic transaction spanning a form's write and the owner handoff. Once `submitUsing()` returns normally or persistence succeeds, Filament treats the form as saved, even if `applyUsing()` then fails validation, halts, cancels or throws. Filament reports the save on the submitted form without refreshing it and blocks another submission. Reload the page instead of repeating the write. Check any conditions that should prevent the write **before** saving. Authorize each server operation and enforce record versions or another conflict policy when concurrent editing matters.

Successful submission closes the surface by default. If you select a primary form with `applyUsing()`, only that form closes the surface. Submitting another form leaves the editor open. Use `closeAfterSubmit(false)` to keep the surface open after any submission.

Without `ModelPersistence`, the normalized browser draft becomes its clean baseline without running `fillUsing()` again. With `ModelPersistence`, Filament reloads the saved record and its relationships, including the identifiers of newly created rows. To continue editing, [resolve the same root record on subsequent requests](../04-forms/07-persistence.md#continuing-after-a-save).

Validation and transport failures keep the draft open. Return a JSON-serializable result from your action or handoff. If the callback succeeds but Filament cannot render or encode the response, it also reports the save without refreshing the form.

Preparation has loading, error and retry states. Closed lazy surfaces have neither form DOM nor serialized content; their configured presentation text is still exposed to the browser.

Cancel, Escape and outside dismissal discard the draft; reopening creates a fresh instance. Use `unsavedChangesAlert()` to ask before discarding dirty form drafts, including nested drafts. Queued or running descendant writes block dismissal. Removing the owner or navigating away can abort browser work, but cannot roll back server side effects. Late responses cannot update a replacement instance. Ordinary owner rerenders preserve the open draft; changing the modal's explicit `key('version')` invalidates old instances.

### Customizing the footer

The default footer reserves the `submit` key for the primary action, even if you remove it. Give extra actions distinct keys so pressing Enter never triggers an alternative submission.

The default footer contains Cancel and Confirm for a confirmation, Cancel and Apply with an action form or `applyUsing()`, otherwise Close. On `Modal`, `submitActionLabel()` and `cancelActionLabel()` customize these labels in the opening component's state scope. Pass `null` to restore the default.

Use `modifyCancelActionUsing()` and `modifySubmitActionUsing()` to customize the default actions. `extraFooterActions()` inserts actions after Cancel or Close and before any submit action:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

Modal::make()
    ->modifyCancelActionUsing(static fn (Action $action): Action => $action->link())
    ->extraFooterActions([
        Action::make('preview')
            ->submit('previewForm'),
    ])
    ->modifySubmitActionUsing(static fn (Action $action): Action => $action->color('success'));
```

Use this example with a primary form and a separate `previewForm` in the same modal. Each callback receives a fresh `Action`. Modify it without returning anything, return it fluently, return a replacement `Action` or return `false` to remove it. The keys stay `cancel` and `submit`. Calling `label()` on the action overrides the modal's label. A replacement action supplies its own operation. Pass `null` to either customization method to restore the default. These callbacks can run during schema validation and again when mounting, so keep them free of side effects. A modal without a submit action skips its callback.

To keep an editor open for another submission, call `resetFormAfterSubmit()` on a submit action. After success the browser restores the form's opening state. Pass the state paths to retain, or `null` to disable the reset. For example, keep the selected role for the next invitation:

```php
use Filament\Schemas\Components\Action;

Action::make('another')
    ->label('Invite and add another')
    ->submit()
    ->arguments(['another' => true])
    ->resetFormAfterSubmit(retain: ['role']);
```

To replace the whole footer, pass an array or `Schema` to `footer()`. This skips the default action callbacks and ignores extra footer actions, regardless of call order:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

Modal::make()
    ->footer([
        Action::make('submit')
            ->label('Use title')
            ->requiresConfirmation()
            ->submit('editor'),
        Action::make('discard-title-changes')
            ->close(),
    ]);
```

`requiresConfirmation()` opens a second modal before submitting `editor`. Cancelling the confirmation returns to the untouched draft. Confirming submits the editor and, by default, success closes both modals. A footer action with its own `action()` runs without submitting the editor: success closes its confirmation and leaves the editor open.

Add this footer to a modal containing the explicit `editor` form above. `submit('editor')` targets that exact local form key, not an ancestor or another open surface; `close()` dismisses only the current surface and follows its discard guard.

If you hide the form's built-in Save button with `Form::submitActionLabel(null)`, name a submitting action directly in your replacement footer `submit` to run it when the user presses Enter in that form. Filament doesn't infer an Enter target from other action names. A custom footer owns its own labels, so the modal's `submitActionLabel()` and `cancelActionLabel()` no longer apply to it. Use `applyUsing()` for a validated owner handoff; a button's `action()` does not implicitly receive the nested form's data.

### Working with the parent draft

An action or group placed directly in the footer uses the modal's primary form. That's the form created by `schema()` on a writing action, or the form you select with `applyUsing()`. You can use `Get` and `Set` on that draft without submitting the editor:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

Action::make('editTitle')
    ->schema([TextInput::make('title')->required()])
    ->modal(Modal::make()->extraFooterActions([
        Action::make('trimTitle')
            ->action(static function (Get $get, Set $set): void {
                $set('title', trim((string) $get('title')));
            }),
    ]))
    ->action(static function (array $data, Set $set): void {
        $set('title', $data['title']);
    });
```

Place this editor inside a form with a `title` field. Trimming changes only the editor draft. Applying copies the title back to the surrounding form. A footer action can also open its own `schema()`; its `$data` then holds the child submission, while `Get` and `Set` still address the editor.

Use `parentForm('details.editor')` to select a local form by its absolute key, or `parentForm(false)` to run independently of the draft. `parentForm()` restores automatic selection. Choose the form on the group for a whole menu. Without a primary form, footer actions run independently unless you name one. Actions inside a custom layout follow that layout's scope. `submit()` and `close()` keep their own targets.

Reserve the `modalFooter` key in forms with footer actions. The example above uses `form.modalFooter.trimTitle` on the server. To open a footer dialog from the browser, use its [footer key](../../../ui/docs/05-forms.md#managing-footers-and-lifetime), such as `footer.rename`.

Draft access does not validate the parent. Add `validateParentForm()` only when the child needs a valid parent. This adds a request before opening even a preloaded confirmation. Leave it off for actions such as discarding an incomplete draft.

### Cancelling parent actions

Call `cancelParentActions()` on a nested action to close all ancestor action modals after success. **This discards their drafts without asking for confirmation**, even with `unsavedChangesAlert()`. It does not undo completed server work. To stop at a particular editor, use its local action key, for example `cancelParentActions('editTitle')`.

For example, add a Delete button to an editor for a draft stored in the session. Cancelling the confirmation leaves the editor untouched. Deleting the draft closes both dialogs without running the editor's save handler:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;
use Illuminate\Http\Request;

Modal::make()
    ->extraFooterActions([
        Action::make('delete')
            ->color('danger')
            ->requiresConfirmation()
            ->action(static function (Request $request): void {
                $request->session()->forget('draft');
            })
            ->cancelParentActions(),
    ]);
```

Put `cancelParentActions()` on the action that performs the work. You cannot combine it with `submit()`, `close()` or `url()`. A submit button delegates to another operation, which may still fail validation.

Use `cancelParentActionsOnClose()` separately to cancel ancestors only when the user explicitly dismisses the nested modal, for example with Cancel or Escape. Closing after success does not trigger this setting.

Both methods accept `true` (the default) for all ancestors, `false` to disable the setting or a non-empty local action key. Filament cancels ancestors up to and including the nearest matching action. If no action matches, all ancestors stay open.

### Showing read-only content

With no operation, `schema()` opens a read-only modal without a submit action:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Modal;

$action = Action::make('view-terms')
    ->modal(Modal::make()->heading('Terms'))
    ->schema([Text::make('Invoices are due within 30 days.')]);

$action->modal(static fn (Modal $modal) => $modal->lazy(false));
```

### Preloading modal content

Use `lazy(false)` when you already know what to show, including the fields in an editor. You can set it directly on `Modal::make()` or pass a callback to `modal()` as above to keep the existing heading and other settings.

PHP prepares the content when it renders the owner, without opening arguments. The browser receives the content immediately but renders it only when the user opens the modal. This saves the preparation request. `validateParentForm()`, live fields, searches and submissions still make their usual requests.

Keep the default lazy loading when opening arguments select a record or determine the schema, or when you need fresh server data. Preloading increases the page size, especially for actions repeated on every row. The browser can read preloaded data even while the modal is closed.

### Initializing from the current owner draft

Use `fill()` on a surface to copy selected current owner values into an isolated form when it opens. This works with lazy or serialized content. Expressions read one captured snapshot of the owner's browser values; changes after opening do not refill an editor, including while lazy preparation or retry is pending.

```php
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

Action::make('edit-title')
    ->modal(Modal::make()
        ->heading('Edit title')
        ->lazy(false)
        ->fill(['editor' => ['title' => Expression::state('title')]])
        ->schema([
            Form::make('editor')
                ->submitActionLabel(null)
                ->schema([TextInput::make('title')->required()]),
        ])
        ->applyUsing(form: 'editor', callback: static function (array $data, Set $set): void {
            $set('title', $data['title']);
        }));
```

The outer keys address exact local form component keys, including any keyed layout prefix. Inner keys are destination field state paths. Values accept expressions or literal JSON, including explicit `null`. Unmapped fields retain the ordinary PHP-prepared baseline. Expressions resolve relative to the owning component's state container, so a repeater item can copy its own fields without constructing absolute paths.

Bindings overlay **browser representations** after normal PHP preparation. They do not rerun PHP fill callbacks, representation conversions, hooks or schema callbacks. Unmapped fields still use the normal browser conversion when an overlay changes their effective input type; explicitly supplied values are already in the destination representation and are not converted again. Bindings can target existing editable leaf fields, including prepared collection descendants, but cannot create rows, replace collections, change item identities or populate protected fields. A binding that makes a destination hidden or disabled rejects opening instead of silently changing a protected value. Use lazy preparation and `Form::fillUsing()` when initialization needs PHP transformations or argument-dependent schema. These bindings initialize untrusted input, not authorization; submission still validates and restores protected data on the server. Opening and local editing can be request-free; Apply, submit, live fields and remote searches retain their ordinary requests.

### Presenting a slideover

Call `slideOver()` on the modal to present it on the right in left-to-right layouts and on the left in right-to-left layouts:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Modal;

Action::make('delivery-details')
    ->label('View delivery details')
    ->modal(Modal::make()->slideOver()->heading('Delivery details'))
    ->schema([Text::make('Delivery takes 3–5 working days.')]);
```

A slideover works with the same confirmations, action forms and nested actions as a centered modal. It covers the available width on narrow screens, contains focus and blocks the page behind it. Pass `false` to restore the centered presentation, or a callback or expression to select it dynamically.

<DynamicSetting language="php" methods="slideOver()" expressions="browser" />

An open surface has its own lifetime; a slot places content in a component. [Any keyed component can own a surface](01-overview.md#owning-separately-mounted-content). You can present its content as a modal or slideover. Opening one does not change the URL or browser history.

## Customizing repeater buttons

Each customization callback receives a fresh `Action` with the repeater operation already configured. A required action form validates that invocation only. Users can still change the draft in other ways, so enforce rules about the final collection when validating or persisting the surrounding form.

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Schemas\Components\Action;
use Filament\Schemas\Modal;

Repeater::make('members')
    ->modifyAddActionUsing(static fn (Action $action): Action => $action
        ->label('Invite member')
        ->icon(Heroicon::Plus)
        ->modal(Modal::make()->heading('Add a member to this draft?')))
    ->modifyMoveUpActionUsing(static fn (Action $action): Action => $action
        ->iconButton()
        ->icon(Heroicon::ArrowUp))
    ->schema([TextInput::make('name')]);
```

The available callbacks are `modifyAddActionUsing()`, `modifyAddBetweenActionUsing()`, `modifyMoveUpActionUsing()`, `modifyMoveDownActionUsing()`, `modifyDuplicateActionUsing()` and `modifyDeleteActionUsing()`. All defaults use `Action`; item toolbar buttons use its `link()` presentation. You may mutate the supplied button and return nothing, return it fluently, or return another schema component. Replacing the component or its `action()` also replaces its default operation.

Calling a customization method again replaces its callback; passing `null` restores its default. Item callbacks run inside the item's state scope, while the add callback runs inside the repeater's scope. They support utility injection and item context. The repeater's capability settings still control which buttons appear, and its default operations recheck those settings and processing limits on the server.
