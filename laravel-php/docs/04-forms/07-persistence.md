---
title: Persistence
---

## Introduction

Use `Form::persistence()` to load and save Eloquent attributes inferred from your fields and owned relationships configured on your components. Without `recordUsing()` the form creates its own root; with it the form updates the resolved record. Each form owns an independent root, including sibling forms for the same model.

```php
use App\Models\Post;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Persistence;
use Filament\Persistence\Operation;
use Illuminate\Support\Facades\Gate;

Form::make('post')
    ->persistence(Persistence::make(Post::class)
        ->authorizeUsing(static fn (Operation $operation, ?Post $record) => Gate::authorize(
            match ($operation) {
                Operation::Read => 'view',
                Operation::Create => 'create',
                Operation::Update => 'update',
                Operation::Delete => 'delete',
            },
            $record ?? Post::class,
        )))
    ->schema([TextInput::make('title')->required()]);
```

Protect the panel with your authentication middleware. The root persistence requires `authorizeUsing()`, returning `true` or an allowed native Laravel authorization `Response` to grant access. Every other result, including `null` or a missing return, denies access. Read permission does not grant write permission. The example explicitly uses Laravel policies; Filament does not discover or invoke them automatically. Native authorization exceptions and denied responses retain their status. Type the record as nullable when handling creation.

Root read permission covers loading the configured owned relationship tree. Root create or update permission covers saving that tree, including creating, updating and deleting related records. A denied root write stops all relationship writes and custom savers. Relationship-specific authorization is optional and can only add restrictions; it never replaces the root check.

Persistence replaces the form's `binding()`, `fillUsing()` and `submitUsing()` configuration. Combining them is a configuration error. Data-only forms and [passive binding](06-model-binding.md) remain available for manual or service-backed writes.

## Resolving and authorizing records

Use `recordUsing()` to resolve an existing root through a scoped Eloquent query. For example, in an authenticated application with a `posts` relationship:

<DynamicSetting language="php" methods="recordUsing() authorizeUsing()" expressions="none" />

```php
use App\Models\Post;
use Filament\Persistence;
use Illuminate\Http\Request;

Persistence::make(Post::class)
    ->recordUsing(static fn (Request $request): Post => $request->user()->posts()->findOrFail($request->route('post')));
```

Add authorization and the form schema from the introductory example. Resolution and read authorization run on each request that uses this form, before exposing records to dependent callbacks. A missing or denied record retains its native error status; it never becomes a create.

Callbacks receive the native `$record`, or `null` during creation. A related mapping receives its immediate owning `$parentRecord`, including a newly saved parent. You can also use `Context::getRecord()` and `getParentRecord()`. Browser state remains separate, untrusted input.

## Mapping allowed attributes

Fields infer their Eloquent attribute from their name. Set `TextInput::make('headline')->attribute('title')` when the form's state name differs from the model attribute. A layout's `statePath()` nests the form data; it does not select another model or change the inferred attribute name. Configure a relationship explicitly to change the model scope. Attribute names must be native identifiers; dotted JSON attribute mappings are not provided.

Use `submitted(false)` to load a field without writing it, including helper fields that have no model attribute. The field still validates. Hidden and disabled submission rules continue to apply. Missing submitted paths leave existing attributes unchanged. A primary-key field must use `submitted(false)`; an attempted primary-key write is rejected at submission. Eloquent casts, mutators and model events apply normally.

Use `value('user_id', $callback)` for a server-owned attribute that need not appear in form state. It runs after mapped assignments, overriding input for the same attribute. An expression reading editable state does not make that state trusted.

<DynamicSetting language="php" methods="value()" expressions="server" />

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
    ->schema([TextInput::make('body')->required()]);
```

Declare relationships as public, non-static model methods with no required parameters and a single declared `HasOne` or `HasMany` return type, or a subclass of either. Untyped methods and union return types are not supported. Filament rejects inherited Eloquent operations and magic method dispatch before invoking the configured method.

Place this component inside a form with root persistence and authorization. Descendant callbacks receive the related `$record`, or `null` for a new item, and its immediate `$parentRecord`. Existing records always resolve through the owning relationship. Optional related read checks run before callbacks receive the record. You cannot combine `relationship()` and `binding()` on the same component.

You can also use a relationship inside a manually bound form to supply related record context to callbacks. Without root persistence it does not automatically fill or save the form, and Filament has no root authorization callback to run. Authorize the root in your binding's resolver and authorize writes in your manual submit handler. Optional child checks still run; without them, the application-authorized root exposes its declared owned relationships to callbacks.

For a singular relationship, use a layout such as `Section::make('Metadata')->relationship('metadata')->schema([...])`. Its state path defaults to the relationship name. An explicit `statePath('details')` overrides that default whether you set it before or after `relationship()`; an explicitly empty path is invalid. Its child fields infer attributes of the related model. A relationship declaration does not save anything unless the containing form opts into persistence. Laravel Rust and Laravel Go retain explicit native relationship configuration rather than inferring a relationship from a string field name.

Pass a `Persistence` object as the second argument when a relationship needs extra authorization, server-owned values or a custom `saveUsing()` callback. You do not need to add `authorizeUsing()` merely to customize its save. For example, add native Laravel policy checks explicitly:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence;
use Filament\Persistence\Operation;
use Illuminate\Support\Facades\Gate;

Repeater::make('comments')
    ->relationship(persistence: Persistence::make(Comment::class)
        ->authorizeUsing(static fn (Operation $operation, ?Comment $record) => Gate::authorize(
            match ($operation) {
                Operation::Read => 'view',
                Operation::Create => 'create',
                Operation::Update => 'update',
                Operation::Delete => 'delete',
            },
            $record ?? Comment::class,
        )));
```

Child configuration cannot supply `recordUsing()` or `afterSave()`: the owning relationship selects its records and the form owns the transaction continuation. Reusing a child configuration as a standalone form still requires explicit root authorization.

Use `relationshipCondition()` to control whether that singular record should exist when the layout's data is submitted. It defaults to `true`, which creates or updates the record. A false result skips creation or deletes an existing owned record through its normal delete authorization. For example, you can make metadata optional:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;
use Filament\Schema\Components\Section;

Section::make('Metadata')
    ->relationship('metadata')
    ->relationshipCondition(Expression::state('metadata.summary')->isFilled())
    ->schema([TextInput::make('summary')]);
```

<DynamicSetting language="php" methods="relationshipCondition()" expressions="server" />

It runs only when the singular path reaches persistence and reads the full, untransformed source state retained from validation. Like other layout settings, state paths are relative to the layout's containing scope. Relationship components must have distinct state paths within each persistence scope, even when they have different component keys. A condition callback sees the related record and its owning record **before** that owner is written; `$parentRecord` is `null` when creating a new root, so type it as nullable. Related write authorization still receives the saved parent.

The condition does not prevent loading, change visibility, bypass validation or grant permission. Make child validation conditional too when empty data should delete the record. If hidden, disabled or excluded child fields leave no submitted relationship path, the relationship stays unchanged and the condition does not run. This setting is not provided on collection Repeaters. Expressions follow the normal [state-path rules](../03-schemas/02-expressions.md#building-expressions): server-hidden drivers read as `null`. Use a callback to read a server-only helper instead.

The submitted shape controls the write:

- An absent relationship path leaves it unchanged.
- An object at a singular path creates or updates the owned row. Explicit `null` deletes it after authorization.
- A collection is a list of objects. An absent or `null` `_record` creates a row. An existing selector must resolve through this parent's relationship. Duplicate or out-of-scope selectors fail.
- Existing collection rows omitted from the list are individually authorized and deleted. An empty list deletes all existing rows after authorization.

A relationship Repeater enables [record identity](04-repeater.md#editing-related-records) automatically and disables duplication. Browser item keys never identify database records. Use `submitted(false)` to display a relationship collection without saving it.

A Repeater without a relationship is stored as one native attribute, such as a JSON-cast array. You cannot nest a relationship inside that collection. Use a relationship Repeater when its descendants need an owned record scope.

Writes and recursive configured deletions run in one native transaction on one connection. A descendant denial or failed write rolls back earlier changes. Models and resolved records must use their native configured connection; per-query overrides to another connection are rejected. External side effects and database cascades outside the configured relationships remain your application's responsibility. Belongs-to, many-to-many, automatic Select integration and saving a reorder position are not provided.

For an omitted row, recursive deletion resolves its dynamic schemas from stored attributes and field defaults, applying the normal field fill callbacks and browser conversions. Keep relationship declarations independent of temporary values set only by browser edits or hooks: those values cannot be reconstructed after the item is removed.

Additional rows introduced by a trusted collection transform rebuild only their item schema. Hidden and disabled fields still require their respective submission opt-ins, but do not inherit those opt-ins from a containing Repeater outside the rebuilt schema. Configure the opt-ins on the affected fields when your transform creates such rows.

## Continuing after a save

Filament rebinds the saved root and refills the form after success. `afterSave()` runs with that root after the outermost native commit. A surrounding rollback discards the callback. Use it for a server-session continuation so the next request resolves a new record instead of creating another. Rebinding alone is request-local.

<DynamicSetting language="php" methods="afterSave()" expressions="none" />

An exception from `afterSave()` cannot undo committed data and follows native Laravel after-commit handling. Put work that must roll back with the mapped writes inside the transaction instead.

## Replacing the native write

Use `saveUsing()` to replace one mapping's native attribute write. Its callback receives `$data` and the usual contextual arguments, and must return the saved Eloquent model of the mapped class. Authorization, the transaction and child writes still run. A related result must belong to its owning relationship.

<DynamicSetting language="php" methods="saveUsing()" expressions="none" />

The callback receives submitted data, not an attribute-filtered array. It replaces both mapped assignment and `value()` assignment, so apply your own explicit allow-list and server-owned values. Keep database work on the mapped connection; external effects cannot be rolled back.

## Deleting a root record

Persistence does not delete roots. Implement root deletion as an explicit application action with its own scoped lookup, authorization, transaction and relationship policy. Omitting a form or clearing its state never deletes its root.
