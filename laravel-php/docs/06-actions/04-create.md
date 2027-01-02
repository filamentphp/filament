---
title: Create action
---

## Creating a record

Add `CreateAction` to a [resource](../resources/overview) page header or table. The action uses the resource's model, form and create permissions. It links to the create page if you've registered one, or opens a modal otherwise.

```php
use App\Models\Project;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

$projects = Resource::make(Project::class)
    ->form(Schema::make()
        ->components([
            TextInput::make('name')->required(),
            TextInput::make('status')->default('draft'),
        ]))
    ->table(Table::make()
        ->columns([TextColumn::make('name')]));

$projects->pages([
    'index' => ListRecords::route('/')
        ->headerActions([CreateAction::make()]),
]);
```

For records without a model, configure [`createUsing()` on a data source](../resources/data-sources#writing-through-a-source). You may also bind it directly with `CreateAction::make()->source($source)`.

Outside a resource, use `model()` and `schema()` to specify what to create. On an Eloquent table, Filament infers the model from the query:

```php
use App\Models\Project;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;

CreateAction::make()
    ->model(Project::class)
    ->schema([
        TextInput::make('name')->required(),
    ]);
```

Use `schema()` on the action to supply a different fixed schema. Put dynamic fields in a section and use `fillForm()` to set initial values.

Use `steps()` instead of `schema()` to [split the form into steps](../schemas/wizards#using-a-wizard-to-create-a-record).

Filament checks the model policy's `create()` method when opening the modal and again on submit. A missing `create()` method allows creation. On a resource, Filament also checks resource access and any restrictions you set with `authorizeCreateUsing()`.

## Customizing data before saving

Use `mutateDataUsing()` to change validated data before the action saves it:

```php
use App\Models\User;
use Filament\Actions\CreateAction;

CreateAction::make()
    ->mutateDataUsing(static fn (array $data, User $user): array => [
        ...$data,
        'owner_id' => $user->getKey(),
    ]);
```

## Customizing the creation process

Use `using()` to replace the write. Choose which attributes to save, including any server-controlled values, and return the saved model so Filament can save related fields and pass the record to `after()`:

```php
use App\Models\Project;
use Filament\Actions\CreateAction;
use Illuminate\Support\Arr;

CreateAction::make()
    ->using(static fn (array $data): Project => Project::query()->create(Arr::only($data, ['name', 'status'])));
```

## Redirecting after creation

When a user creates a record in a modal from the `ListRecords` page header, Filament reloads the current URL, including its query string, to refresh the list. Use `successRedirectUrl(null)` to skip the reload. Table actions refresh the table without redirecting.

Use `successRedirectUrl()` to redirect after creating a record, such as to one of the resource's [record pages](../resources/listing-records#generating-urls-to-resource-pages). **Create & create another** skips the redirect.

```php
use App\Models\Project;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;

$projects = Resource::make(Project::class)
    ->actions([CreateAction::make()]);

$projects->pages([
    'index' => ListRecords::route('/')
        ->headerActions([
            $projects->getAction('create')
                ->successRedirectUrl(static fn (Project $record): string => $projects->getUrl('history', ['record' => $record])),
        ]),
    'history' => Page::route('/{record}/history'),
]);
```

## Customizing the save notification

When the record is created, Filament shows a **Created** [notification](../notifications/overview), which stays open through a redirect. Use `successNotificationTitle()` to change its title:

```php
use App\Models\Project;
use Filament\Actions\CreateAction;

CreateAction::make()
    ->successNotificationTitle(static fn (Project $record): string => "Created {$record->name}");
```

<DynamicSetting language="php" methods="successRedirectUrl() successNotificationTitle()" expressions="server" />

Use `successNotification()` to customize the whole notification. The function may inject the default `$notification` and the created `$record`:

```php
use App\Models\Project;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;

CreateAction::make()
    ->successNotification(static fn (Notification $notification, Project $record): Notification => $notification
        ->title("Created {$record->name}")
        ->body('Invite your team to start planning.'));
```

Pass `null` to either method to turn the notification off.

## Lifecycle hooks

Hooks run code at points in the action's lifecycle:

```php
use Filament\Actions\CreateAction;

CreateAction::make()
    ->beforeFormFilled(static function (): void {
        // Runs before the form fields are populated with their default values.
    })
    ->afterFormFilled(static function (): void {
        // Runs after the form fields are populated with their default values.
    })
    ->beforeFormValidated(static function (): void {
        // Runs before the form fields are validated when the form is submitted.
    })
    ->afterFormValidated(static function (): void {
        // Runs after the form fields are validated when the form is submitted.
    })
    ->before(static function (): void {
        // Runs before the form fields are saved to the database.
    })
    ->after(static function (): void {
        // Runs after the form fields are saved to the database, inside the transaction.
    });
```

Throw `Filament\Actions\ActionFailed` with a user-facing message from `after()` to roll back the write and keep the form open.

## Halting the creation process

Call `failure()` with a message, then `halt()` to stop before saving and keep the draft open. Use `cancel()` instead to close the modal.

```php
use App\Models\User;
use Filament\Actions\CreateAction;

CreateAction::make()
    ->before(static function (CreateAction $action, User $user): void {
        if (! $user->can('use-subscription')) {
            $action->failure('Renew your subscription to add a project.');
            $action->halt();
        }
    });
```

## Creating another record

**Create & create another** saves the record, then leaves the form open and resets it to its initial values.

### Modifying the create another action

Use `createAnotherAction()` to customize the button:

```php
use Filament\Actions\Action;
use Filament\Actions\CreateAction;

CreateAction::make()
    ->createAnotherAction(static fn (Action $action): Action => $action->label('Save and add another'));
```

### Disabling create another

Pass `false` to `createAnother()` to remove the button:

```php
use Filament\Actions\CreateAction;

CreateAction::make()
    ->createAnother(false);
```

<DynamicSetting language="php" methods="createAnother()" expressions="browser" />

### Preserving data when creating another

Pass field names to `preserveFormDataWhenCreatingAnother()` to keep their values in the next draft. A repeater keeps its rows:

```php
use Filament\Actions\CreateAction;

CreateAction::make()
    ->preserveFormDataWhenCreatingAnother(['status', 'members']);
```

You may also pass a function that returns the values to keep from the submitted data:

```php
use Filament\Actions\CreateAction;
use Illuminate\Support\Arr;

CreateAction::make()
    ->preserveFormDataWhenCreatingAnother(static fn (array $data): array => Arr::only($data, ['status']));
```

Filament never preserves hidden fields or passwords.

## Using a slide-over

To open a [slide-over](modals) instead of a dialog, configure the modal on the action:

```php
use Filament\Actions\CreateAction;
use Filament\Schemas\Components\Modal;

CreateAction::make()
    ->modal(Modal::make()->slideOver());
```

## Displaying the form on a page

Register a [create page](../resources/creating-records) to open the form from the list page instead of in a modal. The page supplies its own `CreateAction` unless you register one as `create` on the resource.

To create only one record when the same submission reaches the server twice, in the modal or on the page, make the registered action [`retryable()`](../resources/creating-records#retrying-a-submission-safely).

To embed the registered action's form in a custom page, add `$projects->getAction('create')->getForm()` to the page's content. An embedded form doesn't support `retryable()`.

## Running the action without a page

With `model()` and `schema()` set on a standalone action, call `$create->run(data: ['name' => 'Atlas'])`. For a [shared action](overview#sharing-an-action-across-interfaces) registered on the resource, call `$projects->getAction('create')->run(data: ['name' => 'Atlas'])`.
