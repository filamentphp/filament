---
title: Model persistence
---

## Introduction

Use `persistence()` to load and save Eloquent attributes from your fields and owned relationships. The form's `subject()` supplies its model: a class creates a record, and an existing saved object updates that record. Each form saves independently, even when two forms use the same model. Use a [subject](06-subjects.md) with manual handlers for plain PHP objects.

```php
use App\Models\Post;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Illuminate\Support\Facades\Gate;

Form::make('post')
    ->subject(Post::class)
    ->persistence(
        ModelPersistence::make()
            ->authorizeUsing(static fn (Operation $operation, ?Post $subject) => Gate::authorize(
                match ($operation) {
                    Operation::Read => 'view',
                    Operation::Create => 'create',
                    Operation::Update => 'update',
                    Operation::Delete => 'delete',
                },
                $subject ?? Post::class,
            )),
    )
    ->schema([
        TextInput::make('title')
            ->required(),
    ]);
```

Protect the panel with your authentication middleware. The root persistence requires `authorizeUsing()`, returning `true` or an allowed native Laravel authorization `Response` to grant access. Every other result, including `null` or a missing return, denies access. Read permission does not grant write permission. The example explicitly uses Laravel policies; Filament does not discover or invoke them automatically. Native authorization exceptions and denied responses retain their status. Type the record as nullable when handling creation.

`Operation` describes persistence work, not a form's UI mode or a Laravel policy ability. `Read` applies when loading an edit form too; map it to the native ability your application requires, such as `view` in the example. `Create`, `Update` and `Delete` describe changes to each record, so one submission can require all three for different related records.

Use a manual form or registered component method for workflows such as publishing, with their own authorization checks. A writing component method changes form state without saving records. Custom `saveUsing()` callbacks still require persistence authorization.

Root read permission covers loading the configured owned relationship tree. Root create or update permission covers saving that tree, including creating, updating and deleting related records. A denied root write stops all relationship writes and custom savers. Relationship-specific authorization is optional and can only add restrictions; it never replaces the root check.

Persistence uses the form's subject and handles filling and submission. You cannot combine it with form-level `fillUsing()` or `submitUsing()`; use `saveUsing()` to customize the write instead. Use a [subject](06-subjects.md) without persistence for manual or service-backed writes.

## Resolving and authorizing records

Use `subject()` to resolve an existing root through a scoped Eloquent query. For example, in an authenticated application with a `posts` relationship:

<DynamicSetting language="php" methods="subject() authorizeUsing()" expressions="none" />

```php
use App\Models\Post;
use Filament\Forms\Components\Form;
use Illuminate\Http\Request;

Form::make('post')
    ->subject(static fn (Request $request): Post => $request->user()->posts()->findOrFail($request->query('post')));
```

Open this page with a query such as `/admin/posts?post=123`, and add authorization and the form schema from the introductory example. Filament preserves the query for method requests. Resolution and read authorization run on each request that uses this form, before exposing records to dependent callbacks. A missing or denied record retains its native error status; it never becomes a creation form.

You can also pass a saved Eloquent object directly. A callback may return a model class to select creation dynamically, or a saved object for editing. It must not return `null` for a missing edit target. Unsaved objects and non-Eloquent classes are rejected. Reusing one persistence configuration on forms with different bound models does not share their record context.

Callbacks receive the native `$subject`, or `null` during creation. A related mapping receives its immediate owning `$parentSubject`, including a newly saved parent. You can also use `Context::getSubject()` and `getParentSubject()`. Browser state remains separate, untrusted input.

## Mapping allowed attributes

Fields infer their Eloquent attribute from their name. Set `TextInput::make('headline')->attribute('title')` when the form's state name differs from the model attribute. A layout's `statePath()` nests the form data; it does not select another model or change the inferred attribute name. Configure a relationship explicitly to change the model scope. Attribute names must be native identifiers; dotted JSON attribute mappings are not provided.

If the browser omits an editable input, Filament fills it from the authorized record. This also applies when a schema callback adds the input. For example, if the user selects **Rename** and saves before the title input appears, Filament uses the saved title. A stored `null` also takes precedence over `default()`. New records and missing attributes use the field's default.

The same rule applies to owned records. After a reorder, each repeater item takes its values from the record identified by its `_record` selector. Filament keeps browser edits, including an explicit `null`, unless a hook or writing method sets a new value. It applies the field's `fillUsing()` to loaded values and defaults, never to those edits or writes.

Use `submitted(false)` to load a field without writing it, including helper fields that have no model attribute. The field still validates. Hidden and disabled submission rules continue to apply. Attributes excluded from the validated submission stay unchanged on update. A primary-key field must use `submitted(false)`; an attempted primary-key write is rejected at submission. Eloquent casts, mutators and model events apply normally.

Use `value('user_id', $callback)` for a server-owned attribute that need not appear in form state. It runs after mapped assignments, overriding input for the same attribute. An expression reading editable state does not make that state trusted.

<DynamicSetting language="php" methods="value()" expressions="server" />

Calling `value()` again for the same column replaces its previous value or callback; replaced callbacks do not run. Values for other columns remain configured.

Field fills, defaults, validation, hidden/disabled protection and submission transformations run before persistence. Filament never mass-assigns the form's array to a model.

Writes use the schema resolved for validation, including each related item's dynamic children. Removing helper fields from submitted data or saving the parent does not select a different child write schema.

A relationship collection's submit callback may also add rows. Existing rows retain their schemas by record selector; original new rows match in their original order, independently of existing rows. Keep that order when their dynamic schemas differ. Additional rows created by the callback resolve their schemas from the callback's data and field defaults, with the same owner and authorization checks.

## Saving owned relationships

Set `relationship()` on a Repeater for an owned has-many relationship, or on a layout for an owned has-one relationship. Filament infers the related model and uses Eloquent to load and save it. A Repeater infers the relationship name from its field name; pass a name when they differ. For a `Post` with an owned `comments()` relationship:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('comments')
    ->relationship()
    ->schema([
        TextInput::make('body')
            ->required(),
    ]);
```

> [!WARNING]
> Submitting an empty collection deletes all its existing records after authorization. If a dynamic schema adds the Repeater during submission and the browser didn't send the collection, Filament leaves the existing records unchanged. A live update that reveals the Repeater loads the authorized records for editing.
>
> Give a visible helper Repeater a separate state path if it can appear before the relationship Repeater. Even with `submitted(false)`, the browser sends the helper's current list. An empty list at the shared path clears the relationship.

When a hook reveals the Repeater, set an item or one of its fields to keep the other items and their order. For example, `$set('comments.draft.body', 'New comment')` updates the `draft` item or appends it if the key is new. Setting `comments` replaces the whole list, and `$set('comments', [])` clears it.

If a hook switches an item to a different record and then edits a field in a nested Repeater, the edit applies to the new record's loaded rows. Setting the nested Repeater itself replaces those rows.

Declare relationships as public, non-static model methods with no required parameters and a single `HasOne` or `HasMany` return type, or a subclass of either. Untyped methods, union return types, inherited Eloquent operations and magic methods are not supported.

Place this component inside a form with root persistence and authorization. The repeater itself uses the surrounding schema's subject. Each item receives the related `$subject`, or `null` for a new item, and its immediate `$parentSubject`. Binding another subject on a schema changes what its children see without changing the owner used to load, authorize and save related records. Optional related read checks run before callbacks receive the record. You cannot combine `relationship()` and `subject()` on the same component.

You can also use a relationship inside a manually bound form to supply related record context to callbacks. Without root persistence it does not automatically fill or save the form, and Filament has no root authorization callback to run. Authorize the root in your subject's resolver and authorize writes in your manual submit handler. Optional child checks still run; without them, the application-authorized root exposes its declared owned relationships to callbacks.

For a singular relationship, use a layout such as a Section with `relationship('metadata')`. Its state path defaults to the relationship name. An explicit `statePath('details')` overrides that default; an explicitly empty path is invalid. Its child fields infer attributes of the related model. A relationship declaration does not save anything unless the containing form opts into persistence.

### Authorizing related records

Pass a `ModelPersistence` object as the second argument when a relationship needs extra authorization, server-owned values or a custom `saveUsing()` callback. You do not need to add `authorizeUsing()` merely to customize its save. For example, add native Laravel policy checks explicitly:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Illuminate\Support\Facades\Gate;

Repeater::make('comments')
    ->relationship(
        persistence: ModelPersistence::make()
            ->authorizeUsing(static fn (Operation $operation, ?Comment $subject) => Gate::authorize(
                match ($operation) {
                    Operation::Read => 'view',
                    Operation::Create => 'create',
                    Operation::Update => 'update',
                    Operation::Delete => 'delete',
                },
                $subject ?? Comment::class,
            )),
    );
```

The owning relationship supplies the related model and records. Related persistence cannot configure `afterSave()`; put it on the form's persistence instead. Reusing a related configuration on a standalone form still requires a subject and root authorization.

### Making a singular relationship optional

Pass `condition` to a singular layout's `relationship()` to control whether that record should exist when the layout's data is submitted. It defaults to `true`, which creates or updates the record. A false result skips creation or deletes an existing owned record through its normal delete authorization. For example, you can make metadata optional:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Metadata')
    ->relationship('metadata', condition: Expression::state('metadata.summary')->isFilled())
    ->schema([TextInput::make('summary')]);
```

The `condition` argument accepts a boolean, a contextual callback or a server-evaluated expression. Each `relationship()` call replaces the name, condition and related persistence configuration. Omitted arguments reset to their defaults, so pass any configuration you want to retain again.

It runs only when the singular path reaches persistence and reads the full, untransformed source state retained from validation. Like other layout settings, state paths are relative to the layout's containing scope. Relationship components must have distinct state paths within each persistence scope, even when they have different component keys. A condition callback sees the related record and its owning record **before** that owner is written; `$parentSubject` is `null` when creating a new root, so type it as nullable. Related write authorization still receives the saved parent.

The condition does not prevent loading, change visibility, bypass validation or grant permission. Make child validation conditional too when empty data should delete the record. If hidden, disabled or excluded child fields leave no submitted relationship path, the relationship stays unchanged and the condition does not run. Relationship collections reject non-default conditions; use their submitted items to determine which records to keep or delete. Expressions follow the normal [state-path rules](../03-schemas/02-expressions.md#building-expressions): server-hidden drivers read as `null`. Use a callback to read a server-only helper instead.

### Removing related records

The submitted data determines which records are saved or deleted:

- A relationship path absent from the validated submission stays unchanged.
- Filament skips a relationship collection missing from the browser's state on both create and edit, even inside another item. It doesn't run the collection's `submitUsing()` callback. To submit an empty collection, send an empty list. Filament rejects `null`, strings and objects as collection values.
- An object at a singular path creates or updates the owned row. Explicit `null` deletes it after authorization.
- A collection is a list of objects. An absent or `null` `_record` creates a row. An existing selector must resolve through this parent's relationship. Duplicate or out-of-scope selectors fail.
- Existing collection rows omitted from the list are individually authorized and deleted. An empty list deletes all existing rows after authorization.

A relationship Repeater enables [record identity](04-repeater.md#editing-related-records) automatically and disables duplication. Browser item keys never identify database records. Use `submitted(false)` to display a relationship collection without saving it.

### Saving related row order

To retain row order after saving and reloading, configure an integer order column on the related persistence policy:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(
        persistence: ModelPersistence::make()
            ->orderColumn('position'),
    )
    ->schema([TextInput::make('body')]);
```

Add the integer `position` column to your related table. Filament writes positions starting at 1 in submitted order, after any collection submission transform, and loads by position with the primary key as a tie-breaker. You do not need a position field; submitted attributes and `value()` cannot override the assigned position.

A custom `saveUsing()` still receives the normal submitted data, then Filament writes its result's position inside the same transaction. Give the column a default or make it nullable if your custom saver creates rows without setting it. Do not use an immediately checked unique constraint on positions: rows can temporarily share a position during a reorder.

Roots and singular relationships cannot configure an order column. Pass `null` to `orderColumn()` to clear it. Without an order column, Filament retains the relationship's ordering and appends the primary key as a tie-breaker. Reordering is not persisted.

A Repeater without a relationship is stored as one native attribute, such as a JSON-cast array. You cannot nest a relationship inside that collection. Use a relationship Repeater when its descendants need an owned record scope.

### Keeping writes in one transaction

Writes and recursive configured deletions run in one native transaction on one connection. A descendant denial or failed write rolls back earlier changes, including row positions. Models and resolved records must use their native configured connection; per-query overrides to another connection are rejected. External side effects and database cascades outside the configured relationships remain your application's responsibility. Belongs-to, many-to-many and automatic Select integration are not provided.

### Resolving dynamic schemas when deleting records

For an omitted row, recursive deletion resolves its dynamic schemas from stored attributes and field defaults, applying the normal field fill callbacks and browser conversions. Keep relationship declarations independent of temporary values set only by browser edits or hooks: those values cannot be reconstructed after the item is removed.

Callbacks for reconstructed items still receive a key and zero-based index. Filament supplies a synthetic key when no browser item exists. Neither identifies a record: choose deletion schemas from stored values and defaults, never item keys or positions.

Hidden layouts and named slots do not skip this deletion discovery or their descendants' authorization checks.

During normal loading, Filament skips dynamic schemas inside a layout or repeater hidden by a fixed setting or server callback, except for [repeaters that opt into hidden submission](../03-schemas/01-overview.md#hiding-components). It still loads related rows and protected values for fixed children. A browser expression can reveal the content again, so Filament still resolves schemas hidden by expressions. Authorize subject lookups independently of visibility.

Additional rows introduced by a trusted collection transform rebuild only their item schema. Hidden and disabled fields still require their respective submission opt-ins, but do not inherit those opt-ins from a containing Repeater outside the rebuilt schema. Configure the opt-ins on the affected fields when your transform creates such rows.

## Continuing after a save

Filament replaces the subject of the saved root and refills the form after success. `afterSave()` runs with that root after the outermost native commit. A surrounding rollback discards the callback. Replacing the subject alone does not select the record for the next request.

<DynamicSetting language="php" methods="afterSave()" expressions="none" />

To keep editing a newly created record, open an edit URL that identifies it. On each request, use `subject()` to look up the record within the user's allowed records and authorize it again. If you use `afterSave()` to store the ID in the session instead, remember that tabs share a session. A single selection per user is only suitable when all tabs should edit the same record.

> [!WARNING]
> A failed reload doesn't undo a committed write. For example, a user might be allowed to create a record but not read it. Filament reports the reload exception to Laravel and tells the browser the save succeeded without returning the record. Don't retry the insert.

If an after-commit callback throws during submission, Filament reports the exception to Laravel and tells the browser the save succeeded without reloading the form. This includes `afterSave()` and Eloquent observers that implement `ShouldHandleEventsAfterCommit`. Even a `ValidationException` at this point cannot undo the write.

If your application wraps the submission in a transaction, these callbacks run when you commit that transaction and exceptions propagate to your code. Put work that must roll back with the mapped writes inside the transaction instead.

## Replacing the native write

Use `saveUsing()` to replace one mapping's native attribute write. Its callback receives `$data` and the usual contextual arguments, and must return the saved Eloquent model of the mapped class. Authorization, the transaction and child writes still run. A related result must belong to its owning relationship.

<DynamicSetting language="php" methods="saveUsing()" expressions="none" />

The callback receives submitted data, not an attribute-filtered array. It replaces both mapped assignment and `value()` assignment, so apply your own explicit allow-list and server-owned values. Keep database work on the mapped connection; external effects cannot be rolled back.

## Deleting a root record

`ModelPersistence` does not delete root records. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and relationship policy. Omitting a form or clearing its state never deletes its root.
