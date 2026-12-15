---
title: Model persistence
---

## Introduction

Use `persistence()` to load and save Eloquent attributes from your fields and owned relationships. The form's `subject()` supplies its model: a class creates a record, and an existing saved object updates that record. Each form saves independently, even when two forms use the same model. Use a [subject](subjects) with manual handlers for plain PHP objects.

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

The root persistence requires `authorizeUsing()`. It grants access by returning `true` or an allowed Laravel authorization `Response`, and denies it otherwise. Filament doesn't call your policies itself. The `Operation` is `Read` when loading, and `Create`, `Update` or `Delete` for each record a submission changes. Root permission covers the record's owned relationships too.

Persistence fills and submits the form, so you can't combine it with the form's `fillUsing()` or `submitUsing()`.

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

Open this page with a query such as `/admin/posts?post=123`. The lookup and read authorization run on each request, and a missing or denied record keeps its status instead of becoming a creation form. Callbacks receive the record as `$subject`, or `null` when creating.

## Mapping allowed attributes

Each field reads and writes the attribute with its name. Use `attribute()` when they differ, such as `TextInput::make('headline')->attribute('title')`. A section's `statePath()` nests the form's state without changing the attribute. Filament writes only mapped fields, never the whole submitted array.

When a schema callback adds a field, the field starts with the record's stored value, or its default for a new record. Use `submitted(false)` to load a field without writing it.

You may set an attribute from the server, without a field, using the `value()` method. It overrides any submitted value for the same attribute:

```php
use App\Models\User;
use Filament\Persistence\ModelPersistence;
use Illuminate\Container\Attributes\CurrentUser;

ModelPersistence::make()
    ->value('user_id', static fn (#[CurrentUser] User $user): int => $user->getKey());
```

<DynamicSetting language="php" methods="value()" expressions="server" />

## Saving owned relationships

You may load and save a has-many relationship's records using a repeater's `relationship()` method. It uses the relationship with the repeater's name, or the name you pass:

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

For a has-one relationship, call `relationship('metadata')` on a section. Its fields read and write the related record's attributes, and its state path defaults to the relationship's name.

The relationship method must be public, take no arguments and declare a `HasOne` or `HasMany` return type. The form around it needs root persistence, or the relationship only gives callbacks the related records without saving them.

> [!WARNING]
> Submitting an empty repeater deletes all its records.

### Authorizing related records

You may add authorization for the related records by passing a `ModelPersistence` to `relationship()`. It can only restrict what the root's authorization allows:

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

The same object accepts `value()` and `saveUsing()` for the related records.

### Making a singular relationship optional

You may pass a `condition` to a section's `relationship()` to choose whether its record should exist. When it's false, Filament doesn't create the record, or deletes the existing one:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Metadata')
    ->relationship('metadata', condition: Expression::state('metadata.summary')->isFilled())
    ->schema([TextInput::make('summary')]);
```

The condition accepts a boolean, a callback or an expression, which only the server evaluates. Repeaters don't accept a condition.

### Removing related records

The submitted values decide which related records Filament saves or deletes:

- A related record whose path isn't submitted stays unchanged.
- A section's `null` value deletes its record.
- Repeater items that are left out of the submitted list delete their records.

Each deletion is authorized first. Use `submitted(false)` on a repeater to show its records without saving them.

### Saving related row order

You may save the order of a repeater's records to an integer column using the repeater's [`orderColumn()`](repeater#reordering-items-in-a-relationship) method:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('comments')
    ->relationship()
    ->orderColumn('position')
    ->schema([TextInput::make('body')]);
```

Filament writes positions from `1` in the submitted order, and loads the records in that order. Without an order column, the relationship's own ordering applies and reordering isn't saved.

### Keeping writes in one transaction

Filament saves the record and its relationships in one database transaction, so a failed write or denied authorization rolls back the others. Changes outside the database, such as emails, aren't rolled back.

### Resolving dynamic schemas when deleting records

When it deletes a repeater item, Filament works out the item's schema from its stored attributes and defaults, so it can delete the item's own relationships. Choose an item's schema from its stored values, not from values only a hook sets.

## Continuing after a save

After a save, the form fills from the saved record. You may run code once the transaction commits using the `afterSave()` method:

<DynamicSetting language="php" methods="afterSave()" expressions="none" />

```php
use App\Models\Post;
use Filament\Persistence\ModelPersistence;

ModelPersistence::make()
    ->afterSave(static function (Post $subject): void {
        // ...
    });
```

The saved record lasts for the current request only. To keep editing a new record, open a URL that identifies it, such as `/admin/posts?post=123`.

> [!WARNING]
> If loading the saved record or `afterSave()` fails, the write has already committed. Filament reports the exception and tells the browser the save succeeded, so don't retry it.

## Replacing the native write

You may replace how Filament writes a record's attributes using the `saveUsing()` method. It receives the submitted `$data` and returns the saved model. Authorization, the transaction and relationship writes still run:

<DynamicSetting language="php" methods="saveUsing()" expressions="none" />

```php
use App\Models\Post;
use Filament\Persistence\ModelPersistence;

ModelPersistence::make()
    ->saveUsing(static function (?Post $subject, array $data): Post {
        $post = $subject ?? new Post;
        $post->title = $data['title'];
        $post->saveOrFail();

        return $post;
    });
```

`$data` holds every submitted value, so write only the attributes you allow.

## Deleting a root record

Persistence never deletes the form's own record. Delete it from an [action](../actions/overview) that looks up and authorizes the record itself.
