---
title: Model persistence
---

## Introduction

You may load and save Eloquent attributes from your fields and relationships using the `persistence()` method. The form's `subject()` supplies its model: a class creates a record, and an existing saved object updates that record. For plain PHP objects, use a [subject](subjects) with your own handlers.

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

The root persistence requires `authorizeUsing()`, which grants access by returning `true` or an allowed `Response`, and covers the record's owned relationships too. The `Operation` is `Read` when loading, and `Create`, `Update` or `Delete` for each record a submission changes.

Persistence fills and submits the form, so you can't combine it with the form's `fillUsing()` or `submitUsing()`.

## Resolving and authorizing records

Use `subject()` to resolve an existing root through a scoped Eloquent query. For example, in an authenticated application with a `posts` relationship:

<DynamicSetting language="php" methods="subject() authorizeUsing()" expressions="none" />

```php
use App\Models\Post;
use Filament\Forms\Components\Form;
use Filament\Persistence\ModelPersistence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

Form::make('post')
    ->subject(static fn (Request $request): Post => $request->user()->posts()->findOrFail($request->query('post')))
    ->persistence(ModelPersistence::make()
        ->authorizeUsing(static fn (Post $subject) => Gate::authorize('update', $subject)))
    ->protectAgainstConflicts();
```

Open this page with a query such as `/admin/posts?post=123`. A missing or denied record keeps its status. Callbacks receive the record as `$subject`, or `null` when creating.

Check ownership in `authorizeUsing()` too. With conflict protection enabled, Filament checks read and update access on the locked record without repeating your scoped query.

## Resolving concurrent edits

Use `protectAgainstConflicts()` on a form with `ModelPersistence` to check for conflicting edits, including in a modal. This is off by default. Pass `false` to turn it off again.

If your form saves through `submitUsing()` instead, see [protecting manual edits](subjects#protecting-manual-edits).

Protection applies when editing an existing record. You don't need a timestamp column or live updates.

When you save, Filament compares your draft with the values you opened and the values now in the database. If you edit the title and someone else edits the summary, Filament saves both changes.

If you both change the same field to different values, Filament saves nothing. Choose which values to keep, then save again. Filament checks the choices against the latest values and validates the combined changes before writing.

Filament only shows values you can still read. If the record disappears, you lose access or you switch accounts before saving, Filament removes the editor and prevents further saves.

Filament matches owned repeater items by record key, even after reordering. If someone edits an item you remove, or you make incompatible changes to the list, open the latest version in another tab and reapply the edits you want to keep.

### Refreshing untouched fields

Use a [refresh action](../actions/overview#refreshing-a-form) or enable [real-time updates](../schemas/realtime#refreshing-an-edit-form) on the protected form. Filament resolves the subject again and fills the form from its persistence mapping without submitting, validating or running pending field hooks.

Filament keeps edits, including cleared fields and changes made during the refresh. Only values the form adopts become the starting point for the next comparison.

### Distinguishing records that reuse a key

If your application reuses primary keys, use `generationUsing()` on the root or related persistence to identify each lifetime of a record. Return a string or integer that changes on recreation or restoration and stays the same on ordinary updates:

```php
use App\Models\Post;
use Filament\Persistence\ModelPersistence;

ModelPersistence::make()
    ->generationUsing(static fn (Post $subject): string => $subject->generation);
```

<DynamicSetting language="php" methods="generationUsing()" expressions="none" />

Without a generation, Filament treats a record with the same key as the same record.

## Mapping allowed attributes

Each field reads and writes the attribute with its name. Use `attribute()` when they differ, such as `TextInput::make('headline')->attribute('title')`. A section's `statePath()` doesn't change the attribute, and Filament writes only mapped fields.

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

## Linking existing records

Use a [relationship select](select#integrating-with-an-eloquent-relationship) to choose an author or several tags, or a [relationship checkbox list](checkbox-list#integrating-with-an-eloquent-relationship) to check a user's roles. Filament saves the foreign key or pivot rows in the same transaction as the parent. Removing a choice never deletes the related record.

## Saving linked records

To edit a customer's details on an order form, pass the name of the order's `BelongsTo` relationship to `relationship()` on a section or another layout. Authorize reading, creating and updating the customer separately, even when the user can edit the order:

```php
use Filament\Forms\Components\TextInput;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

$customers = ModelPersistence::make()
    ->authorizeUsing(static fn (Operation $operation, ?Model $subject, string $subjectType) => Gate::authorize(
        $operation === Operation::Read ? 'view' : $operation->value,
        $subject ?? $subjectType,
    ));

Section::make('Customer')
    ->relationship('customer', persistence: $customers)
    ->schema([
        TextInput::make('name'),
        TextInput::make('email')
            ->email(),
    ]);
```

Declare the relationship as a public method with no required arguments and a `BelongsTo` or `MorphTo` return type. Use the layout on a form with `persistence()` or in a resource's create or edit form.

Filament saves the order first, then updates its customer or creates one and saves the link on the order. Make `customer_id` nullable and use the same database connection for both models so a failed write or denied permission rolls back the whole save.

Filament ignores changes to a hidden, disabled or omitted section. If the order already has a link but the customer can't be found or is outside the current tenant, Filament ignores the section's changes and keeps the link. An authorization denial fails the request.

### Making a linked record optional

To link a customer only when the name is filled, pass `condition: Expression::state('customer.name')->isFilled()` to `relationship()`. A false condition or a `null` value for the entire section clears the link without creating or deleting a customer.

### Creating a polymorphic record

For a `MorphTo` relationship, make both `customer_id` and `customer_type` nullable. Pass `relatedModel: Organization::class` to create an organization, or choose the model from form state.

For example, place `Checkbox::make('is_company')->submitted(false)` alongside the section to choose the type without saving the checkbox on the order:

```php
use App\Models\Organization;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Persistence\ModelPersistence;
use Filament\Schemas\Components\Section;

function customerSection(ModelPersistence $customers): Section
{
    return Section::make('Customer')
        ->relationship(
            'customer',
            persistence: $customers,
            relatedModel: static fn (Get $get): string => $get('is_company') ? Organization::class : User::class,
        )
        ->schema([TextInput::make('name')]);
}
```

Filament always edits an existing customer using its stored type. Without `relatedModel`, or if the callback returns `null`, Filament leaves a missing customer unlinked.

## Saving owned relationships

You may load and save a has-many or morph-many relationship's records using a repeater's `relationship()` method. It uses the relationship with the repeater's name, or the name you pass:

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

For a has-one or morph-one relationship, call `relationship('metadata')` on a section. Its fields read and write the related record's attributes, and its state path defaults to the relationship's name. A form has no `relationship()` of its own: it starts a fresh state boundary, so put the relationship on a section inside it.

The relationship method must be public, take no arguments and declare a `HasOne`, `HasMany`, `MorphOne` or `MorphMany` return type. The form around it needs root persistence, or the relationship only gives callbacks the related records without saving them.

For a morph-one or morph-many relationship, Filament sets the related record's type and key columns, such as `addressable_type` and `addressable_id`, when it creates the record, and refuses a save that would move the record to another parent.

> [!WARNING]
> Submitting an empty repeater deletes all its records.

Permission to save the main record covers the relationship. Each item holds its record's key in `_record`, which is untrusted input, so Filament looks it up through the relationship.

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

The same object accepts `value()` and `saveUsing()` for the related records. You may also pass a callback to `persistence` to customize the default `ModelPersistence`, as in the [example below](#mutating-related-item-data-before-filling-the-field).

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

You may save the order of a repeater's records to an integer column using the repeater's `orderColumn()` method:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('comments')
    ->relationship()
    ->orderColumn('position')
    ->schema([TextInput::make('body')]);
```

Filament writes positions from `1` in the submitted order, and loads the records in that order. Without an order column, records load in the order of the relationship's query, then by primary key, and reordering isn't saved.

When saving a relationship, Filament checks `deletable()` against each removed item's stored data. With an `orderColumn()`, it also rejects changes to the relative order of saved items when `reorderable()` returns `false`.

### Editing pivot records

The repeater saves its items to the related model, not to the pivot table, so it can't use a `BelongsToMany` relationship. To edit each row of a pivot table as an item, use a `HasMany` relationship to a pivot model, such as an `orderProducts()` relationship on an `Order` model.

The pivot model needs its own primary key column, such as `id`, and `$incrementing` set to `true`, so Filament can tell which rows to create, update and delete:

```php
use Illuminate\Database\Eloquent\Relations\Pivot;

class OrderProduct extends Pivot
{
    public $incrementing = true;
}
```

Then use that relationship with the repeater:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('orderProducts')
    ->relationship()
    ->schema([
        TextInput::make('product_id')
            ->integer()
            ->required(),
        TextInput::make('quantity')
            ->integer()
            ->required(),
    ]);
```

### Mutating related item data before filling the field

You may mutate the data for a related item before it is filled into the field using the `mutateDataBeforeFillUsing()` method. It receives the item's data in `$data` and returns the modified array:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->mutateDataBeforeFillUsing(static function (array $data): array {
            $data['body'] = trim($data['body']);

            return $data;
        }))
    ->schema([
        // ...
    ]);
```

### Mutating related item data before creating

You may mutate the data for a new related item before it is created using the `mutateDataBeforeCreateUsing()` method. It receives the item's data in `$data` and returns the modified array:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->mutateDataBeforeCreateUsing(static function (array $data): array {
            $data['body'] = 'New: ' . $data['body'];

            return $data;
        }))
    ->schema([
        // ...
    ]);
```

Only mapped attributes are written, so use [`value()`](#mapping-allowed-attributes) for a server-controlled column, such as the current user's ID.

### Mutating related item data before saving

You may mutate the data for an existing related item before it is saved using the `mutateDataBeforeSaveUsing()` method. It receives the item's data in `$data` and returns the modified array:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Support\Str;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->mutateDataBeforeSaveUsing(static function (array $data): array {
            $data['body'] = Str::squish($data['body']);

            return $data;
        }))
    ->schema([
        // ...
    ]);
```

### Running code after creating a related item

You may run code after a new related item is created using the `afterCreate()` method. It receives the data that created the record in `$data` and the record in `$subject`:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->afterCreate(static function (array $data, Comment $subject): void {
            // ...
        }))
    ->schema([
        // ...
    ]);
```

`afterCreate()`, `afterUpdate()` and `afterDelete()` run inside the save transaction. If a hook or a later write fails, the entire save rolls back, including database writes the hooks made on the same connection. Use [`afterSave()`](#continuing-after-a-save) on the form's root persistence mapping for work that should only run after commit.

### Running code after updating a related item

You may run code after an existing related item is updated using the `afterUpdate()` method. It receives the data that updated the record in `$data` and the record in `$subject`:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->afterUpdate(static function (array $data, Comment $subject): void {
            // ...
        }))
    ->schema([
        // ...
    ]);
```

### Running code after deleting a related item

You may run code after a related item is deleted using the `afterDelete()` method. It receives the deleted record in `$subject`, whose attributes you can still read:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Support\Facades\DB;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->afterDelete(static function (Comment $subject): void {
            DB::table('deleted_comments')->insert(['comment_id' => $subject->getKey()]);
        }))
    ->schema([
        // ...
    ]);
```

### Modifying the related records query

You may limit which related records the repeater loads using the `modifyQueryUsing()` method. It receives the relationship query in `$query`:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Database\Eloquent\Relations\HasMany;

Repeater::make('approvedComments')
    ->relationship('comments', persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->modifyQueryUsing(static fn (HasMany $query) => $query->where('is_approved', true)))
    ->schema([
        // ...
    ]);
```

The repeater only loads, selects and deletes records matching the query. When Filament deletes a parent record, it ignores the repeater's filters for its children but still applies [tenant scoping](../panels/tenancy#scoping-models-to-the-current-tenant).

### Modifying related records after retrieval

You may filter or modify the related records after they are retrieved using the `modifyRecordsUsing()` method. It receives a `Collection` of records in `$records` and returns the records to fill the repeater with:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Database\Eloquent\Collection;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->modifyRecordsUsing(static fn (Collection $records): Collection => $records->sortByDesc('is_pinned')))
    ->schema([
        // ...
    ]);
```

Saving only deletes removed items whose records this callback returns, so two repeaters can split one relationship between them.

For a tenant-scoped model, the callback receives only the current tenant's matching records. Returning an ID outside that set results in a `404`.

### Keeping writes in one transaction

Filament saves the record and its relationships in one database transaction, so a failed write or denied authorization rolls back the others. Changes outside the database, such as emails, aren't rolled back.

### Resolving dynamic schemas when deleting records

When it deletes a repeater item, Filament works out the item's schema from its stored attributes and defaults, so it can delete the item's own relationships. Choose an item's schema from its stored values, not from values only a hook sets.

If Filament can't check a nested record's relationships without running a hidden schema callback, it refuses to delete the parent item. Use a fixed schema for the nested record if users need to delete the parent while that relationship is hidden.

## Saving a field's relationships with custom code

You may save a field's state with your own code using the `saveRelationshipsUsing()` method. Filament runs it in the save transaction, after the record, its attributes and its linked records save, and before `afterCreate()` or `afterUpdate()`. The callback can request the saved `$record` and the field's `$state`:

```php
use App\Models\Project;
use Filament\Forms\Components\TextInput;

TextInput::make('kickoff_task')
    ->loadStateFromRelationshipsUsing(static fn (Project $record): ?string => $record->tasks()->where('is_kickoff', true)->value('name'))
    ->saveRelationshipsUsing(static function (Project $record, ?string $state): void {
        $record->tasks()->updateOrCreate(['is_kickoff' => true], ['name' => $state]);
    });
```

`loadStateFromRelationshipsUsing()` fills the field from the record instead of an attribute, and the field is then saved only through `saveRelationshipsUsing()`. Without it, Filament also writes the field's attribute before running the callback. The callback doesn't run when the field isn't submitted, or when a [concurrent edit](#refreshing-untouched-fields) keeps the record's value.

Check ownership in your own queries, since the callbacks receive the state from the browser after validation. These hooks can't be used inside a repeater or builder stored as an attribute.

## Continuing after a save

After a save, an ordinary form fills from the saved record. A [direct submission](../panels/pages#submitting-a-form-directly) redirects instead.

You may run code once the transaction commits using the `afterSave()` method:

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
> If loading the saved record or `afterSave()` fails, the write has already committed. Don't retry it. An ordinary form reports a successful save without reloading, while a direct submission may return an error instead of redirecting.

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

`$data` holds every submitted value, so write only the attributes you allow. `saveUsing()` also replaces the `value()` assignments, so apply server-controlled values yourself.

With conflict protection enabled, `saveUsing()` receives the merged values after the usual submission transformations. Update the supplied record on the same connection and return it. If a transformation loses information, such as rounding a price for display, keep the original value from the record when the displayed value hasn't changed.

If you make additional writes, check for conflicts atomically with each write yourself, even in the same transaction.

### Replacing the insert of a new record

You may replace only the insert of a new record using the `createUsing()` method. It receives the unsaved `$subject`, which already holds the mapped attributes and `value()` assignments, and returns the created record, such as to find an existing record before inserting. On a tenant panel, the model's tenant ownership still associates the record when it's created:

<DynamicSetting language="php" methods="createUsing()" expressions="none" />

```php
use App\Models\Post;
use Filament\Persistence\ModelPersistence;

ModelPersistence::make()
    ->createUsing(static fn (Post $subject): Post => Post::query()->firstOrCreate(
        ['title' => $subject->title],
        $subject->getAttributes(),
    ));
```

Updates still use the native write, and `saveUsing()` takes precedence over `createUsing()`. Related records can't use `createUsing()`.

## Deleting a root record

Persistence never deletes the form's own record. Delete it from an [action](../actions/overview) that looks up and authorizes the record itself.
