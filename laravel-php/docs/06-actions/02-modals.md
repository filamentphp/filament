---
title: Modals
---

## Introduction

An action can open a modal to ask for confirmation, show content or edit a draft. Pass a `Modal` to `modal()` to customize it:

```php
use Filament\Schemas\Components\Action;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Modal;

Action::make('view-terms')
    ->modal(Modal::make()->heading('Terms'))
    ->schema([Text::make('Invoices are due within 30 days.')]);
```

## Customizing a modal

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

## Adding content to a confirmation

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

In the body of a form, `submit()` submits the enclosing form. In a modal footer, `submit()` runs the opening operation for a confirmation or submits the primary form configured by `Action::schema()` or `Modal::applyUsing()` for an editor. It never guesses which of several forms to submit. Custom React views can use the shared frontend's [Confirmation or Modal components](../../../ui/docs/06-actions-and-modals.md#using-modals-in-custom-views).

## Editing an isolated draft in a modal

For a single set of inputs, start with [the action's schema](01-overview.md#collecting-input-before-running-an-action). Use `Modal::schema()` instead when you need multiple forms or a form with its own persistence. Place fields inside a `Form`. To pass a form's validated data back to the owner, use `Modal::applyUsing()` instead of setting an operation on the opening action. This example captures the owner's unsaved title when PHP resolves the content:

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

Without `ModelPersistence`, the normalized browser draft becomes its clean baseline without running `fillUsing()` again. With `ModelPersistence`, Filament reloads the saved record and its relationships, including the identifiers of newly created rows. To continue editing, [resolve the same root record on subsequent requests](../04-forms/08-persistence.md#continuing-after-a-save).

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

Reserve the `modalFooter` key in forms with footer actions. The example above uses `form.modalFooter.trimTitle` on the server. To open a footer dialog from the browser, use its [footer key](../../../ui/docs/06-actions-and-modals.md#opening-an-action-by-its-key), such as `footer.rename`.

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

An open surface has its own lifetime; a slot places content in a component. [Any keyed component can own a surface](../03-schemas/04-custom-components.md#owning-separately-mounted-content). You can present its content as a modal or slideover. Opening one does not change the URL or browser history.
