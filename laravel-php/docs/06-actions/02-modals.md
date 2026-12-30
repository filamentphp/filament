---
title: Modals
---

## Introduction

An action can open a modal to ask for confirmation, display content or edit a draft. Pass a `Modal` to `modal()` to customize it:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

Action::make('leaveEditor')
    ->color('danger')
    ->url('/admin/projects')
    ->modal(Modal::make()
        ->heading('Leave the editor?')
        ->description('Your unsaved changes will be lost.')
        ->submitActionLabel('Leave')
        ->cancelActionLabel('Keep editing'));
```

To edit data in a modal, give a [writing action](overview#collecting-input-before-running-an-action) a `schema()`. For multiple forms or persistence, [define the forms on the modal](#editing-an-isolated-draft-in-a-modal) instead.

## Rendering a wizard in a modal

Use [`steps()`](../schemas/wizards#rendering-a-wizard-in-a-modal) instead of `schema()` to split the action form into steps and show the submit action only on the last one.

## Customizing a modal

Pass a callback to `modal()` to change the current modal without replacing its other settings. The callback runs when you configure the action:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

$action = Action::make('leaveEditor')
    ->url('/admin/projects')
    ->requiresConfirmation();

$action->modal(static function (Modal $modal): void {
    $modal->heading('Leave the editor?');
});
$action->modal(static fn (Modal $modal) => $modal->submitActionLabel('Leave'));
```

Passing a new modal replaces the previous one. Use `modal(null)` to clear the customization without removing the action's confirmation condition or form.

The browser receives the heading, description and labels even when the modal is closed. Don't include sensitive information in them.

<DynamicSetting language="php" methods="requiresConfirmation() heading() description() submitActionLabel() cancelActionLabel()" expressions="browser" />

### Changing the modal layout

Confirmations default to `md` and other modals to `4xl`. Confirmations and `xs` or `sm` modals center the heading and footer actions by default.

Use `width()` and `alignment()` to change the width and alignment. You may add an icon or text above the heading using `icon()` or `eyebrow()`.

For long content, use `stickyHeader()` and `stickyFooter()` to keep the header and footer visible while scrolling.

```php
use Filament\Alignment;
use Filament\Schemas\Components\Modal;
use Filament\Width;

Modal::make()
    ->width(Width::FiveExtraLarge)
    ->alignment(Alignment::Start)
    ->stickyHeader()
    ->stickyFooter();
```

<DynamicSetting language="php" methods="width() alignment() icon() eyebrow() stickyHeader() stickyFooter()" expressions="browser" />

### Closing the modal

Use `closeButton(false)`, `closeByClickingAway(false)` or `closeByEscaping(false)` to disable a dismissal method. Always provide a keyboard-accessible way to close the modal.

By default, the modal focuses the first input or the cancel action in a confirmation. Use `autofocus(false)` to focus the dialog instead.

<DynamicSetting language="php" methods="closeButton() closeByClickingAway() closeByEscaping() autofocus()" expressions="browser" />

### Opening an action from a URL

Use `openFromUrl()` on the action to open its modal by its name or full key, such as `?action=invite` or `?action=tools.invite`. To open a table row's action, pass its name and the record's key, such as `?tableAction=edit&tableActionRecord=42`. The link only opens the modal, and Filament checks access to the record and action first. Never put sensitive values in the URL.

The built-in create, edit and view actions open from a URL by default. Use `openFromUrl(false)` to turn this off.

## Adding content to a confirmation

Use `schema()` on the modal to display read-only content before running the action. Filament loads the content when the modal opens unless you [preload it](#preloading-modal-content):

```php
use Filament\Alignment;
use Filament\Forms\Set;
use Filament\Actions\Action;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Modal;

Action::make('reset-title')
    ->action(static function (Set $set): void {
        $set('title', 'Untitled');
    })
    ->modal(Modal::make()
        ->heading('Reset the title?')
        ->alignment(Alignment::Center)
        ->lazy(false)
        ->schema([Text::make('Your other unsaved fields will remain unchanged.')])
        ->footerActions([
            Action::make('reset-title')->submit(),
            Action::make('keep-title')->close(),
        ]));
```

In a confirmation footer, `submit()` runs the original action. In an editor, it submits the primary form.

## Editing an isolated draft in a modal

Use `schema()` on the modal to add one or more independent forms. Give each form a unique key and place its fields inside it.

To copy a form's validated data back to the surrounding draft, use `applyUsing()` with the form's key instead of setting an operation on the opening action:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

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
                    ->submitAction(false),
            ];
        })
        ->applyUsing(form: 'editor', callback: static function (array $data, Set $set): void {
            $set('title', $data['title']);
        }));
```

Place this action inside a form with a `title` field. The `editor` form has its own state and subject. Its callbacks can't read the surrounding form's fields directly.

Keep schema and fill callbacks read-only, since they may run again on later requests. Authorize access before loading records and validate opening arguments from the browser.

### Applying a form's data

Filament validates the selected form and runs its `submitUsing()` callback or [model persistence](../forms/persistence) before calling `applyUsing()`. The callback updates only the immediate parent draft, without submitting it.

Request `$data`, `$result` and `$arguments` for the validated data, submission result and opening arguments. Return only results that are safe to send to the browser.

To reject a draft with [field errors](../forms/overview#returning-validation-errors-from-the-submit-handler), throw `ValidationException::withMessages()` before saving it.

**Saving the form and applying its data are separate operations.** If applying the data fails after a successful save, reload the page instead of repeating the write.

### Keeping the modal open

Use `closeAfterSubmit(false)` to keep the modal open after submission. If you select a primary form using `applyUsing()`, submitting another form always leaves the modal open.

With model persistence, Filament reloads the saved record and its relationships. Otherwise, it keeps the submitted draft without running `fillUsing()` again.

Closing the modal discards its draft, and changing the modal's `key()` replaces open instances.

### Asking before discarding edits

Use `unsavedChangesAlert()` to ask before closing the modal or leaving the page discards its edits:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

Action::make('edit-title')
    ->modal(Modal::make()
        ->unsavedChangesAlert());
```

Without it, an open modal asks only before the user leaves the page, and only when [the panel enables unsaved changes alerts](../panels/overview#warning-about-unsaved-changes). Use `unsavedChangesAlert(false)` to never ask for this modal.

### Initializing from the current owner draft

Use `fill()` on the modal to copy values from the surrounding draft when the modal opens. Specify the form's full local key and map its field paths to expressions or literal values:

```php
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Set;
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

Action::make('edit-title')
    ->modal(Modal::make()
        ->heading('Edit title')
        ->lazy(false)
        ->fill(['editor' => ['title' => Expression::state('title')]])
        ->schema([
            Form::make('editor')
                ->submitAction(false)
                ->schema([TextInput::make('title')->required()]),
        ])
        ->applyUsing(form: 'editor', callback: static function (array $data, Set $set): void {
            $set('title', $data['title']);
        }));
```

Expressions read the surrounding draft once, relative to the action's container. Pass values in the format the fields use in the browser. Filament doesn't rerun server-side fill transformations.

Target existing, editable fields only. Bindings can't create repeater items, replace collections or change item keys. A binding that hides or disables a target prevents the modal from opening.

## Customizing the footer

The default footer shows Confirm and Cancel for a confirmation, Submit and Cancel for a primary form, or Close for read-only content. Use `submitActionLabel()` and `cancelActionLabel()` to change the labels.

Define the primary action first. Filament reverses the row when you align it to the end, so the primary action stays at the outer edge.

Use `cancelAction()` and `submitAction()` to customize the buttons, or pass `false` to remove one. `extraFooterActions()` inserts actions between them. This example also requires a form named `previewForm`:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

Modal::make()
    ->cancelAction(static fn (Action $action): Action => $action->link())
    ->extraFooterActions([
        Action::make('preview')
            ->submit('previewForm'),
    ])
    ->submitAction(static fn (Action $action): Action => $action->color('success'));
```

Each callback receives a fresh action. Setting `label()` on the action overrides the modal's label. The default footer reserves the `submit` key, even if you remove the submit button.

### Resetting the form after submission

Use `resetFormAfterSubmit()` on a submit action to restore the form's initial values after a successful submission. You may specify fields to retain, such as the selected role:

```php
use Filament\Actions\Action;

Action::make('another')
    ->label('Invite and add another')
    ->submit()
    ->arguments(['another' => true])
    ->resetFormAfterSubmit(retain: ['role']);
```

When the form opens for creation, resetting it lets you create another record. When it opens to edit an existing record with [conflict protection](../forms/persistence#resolving-concurrent-edits), Filament keeps the saved values instead of restoring the opening values.

The submit action's `arguments()` override matching opening arguments for that submission. Treat them as untrusted input, separate from validated form data.

### Replacing the footer

Use `footerActions()` to replace the entire footer, including any extra actions. The default action callbacks no longer run:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

Modal::make()
    ->footerActions([
        Action::make('submit')
            ->label('Use title')
            ->requiresConfirmation()
            ->submit('editor'),
        Action::make('discard-title-changes')
            ->close(),
    ]);
```

`submit('editor')` targets the form named `editor` in this modal. Cancelling the confirmation leaves the draft open. `close()` dismisses only the current modal.

If you remove the form's Save button with `submitAction(false)`, give the replacement submit action the key `submit` so pressing Enter submits that form.

### Working with the parent draft

Actions and groups in the footer can edit the primary form's draft without submitting it. Use `validateParentForm()` if the action requires valid input:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;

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

Use `parentForm('details.editor')` to select another form by its full local key, including any layout prefix. Use `parentForm(false)` to run independently or `parentForm()` to restore the default.

For a group, select the form on the group itself. Without a primary form, footer actions are independent unless you select one. Reserve the `modalFooter` key in forms with footer actions.

### Cancelling parent actions

Use `cancelParentActions()` on a nested action to close all parent modals after it succeeds. **This discards their drafts without asking for confirmation**, even when unsaved changes alerts are enabled.

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;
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

To stop at a particular parent, pass its local action key instead. Filament closes parents up to and including the nearest match. If the key doesn't match, all parents stay open.

Use `cancelParentActionsOnClose()` to cancel parents only when the user dismisses the nested modal. Set these options on the action that performs the work, rather than a submit, close or URL button.

## Showing read-only content

Use `schema()` on an action without an operation to open a read-only modal with a Close button:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Modal;

$action = Action::make('view-terms')
    ->modal(Modal::make()->heading('Terms'))
    ->schema([Text::make('Invoices are due within 30 days.')]);

$action->modal(static fn (Modal $modal) => $modal->lazy(false));
```

### Preloading modal content

Use `lazy(false)` to load the content with the page instead of requesting it when the modal opens. The browser can read preloaded content even while the modal is closed.

Keep lazy loading enabled if you need fresh data or opening arguments. Preloading doesn't skip parent validation, live updates or submission requests.

## Presenting a slideover

Use `slideOver()` to slide the modal in from the right in left-to-right layouts or the left in right-to-left layouts. Its header and footer stay in view while the content scrolls, unless you pass `false` to `stickyHeader()` or `stickyFooter()`. Use `slideOverPosition(SlideOverPosition::Start)` to open it from the opposite side:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Modal;
use Filament\SlideOverPosition;

Action::make('delivery-details')
    ->label('View delivery details')
    ->modal(Modal::make()
        ->slideOver()
        ->slideOverPosition(SlideOverPosition::Start)
        ->heading('Delivery details'))
    ->schema([Text::make('Delivery takes 3–5 working days.')]);
```

<DynamicSetting language="php" methods="slideOver() slideOverPosition()" expressions="browser" />

You may also [open a modal or slideover from a custom component](../schemas/custom-components#owning-separately-mounted-content).
