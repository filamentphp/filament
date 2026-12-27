---
title: Subjects
---

## Introduction

A subject gives a schema, a component and their callbacks an array, an object or a class, such as the record a form edits. It doesn't fill fields, save anything or authorize access. To load and save an Eloquent record, use [persistence](persistence) instead.

## Identifying a type without an object

You may pass a class to `subject()` to name the type a form works with before a record exists, such as in a creation form:

```php
use App\Models\Post;
use Filament\Forms\Components\Form;

Form::make('post')
    ->subject(Post::class);
```

Callbacks receive the class as `$subjectType` and the object, or `null`, as `$subject`. You may also request the object by its type, such as `?Post $post`, or an array subject by the name `array $subject`.

## Resolving and authorizing an existing record

You may pass a callback to `subject()` that looks up and authorizes the record on each request:

<DynamicSetting language="php" methods="subject()" expressions="none" />

```php
use App\Models\Post;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

Form::make('post')
    ->subject(static function (Request $request): Post {
        $post = $request->user()->posts()->findOrFail($request->query('post'));

        Gate::authorize('update', $post);

        return $post;
    })
    ->fillUsing(static fn (Post $post): array => ['headline' => $post->title])
    ->schema([
        TextInput::make('headline')
            ->required(),
    ]);
```

Open this page with a query such as `/admin/posts?post=123`. The query comes from the browser, so scope the lookup to the user's records and authorize it. A failed lookup keeps its status, such as `404`.

The callback may run more than once per request, so keep it free of side effects. It may return a class to create a record, but not `null`.

## Mapping attributes to fields

You may load only the attributes the form needs, under any field names, from the form's `fillUsing()` callback:

```php
use App\Models\Post;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;

Form::make('post')
    ->subject(Post::class)
    ->fillUsing(static fn (?Post $post): ?array => $post ? [
        'title' => $post->title,
        'body' => $post->body,
    ] : null)
    ->schema([
        TextInput::make('title')
            ->required(),
        TextInput::make('body'),
    ]);
```

Without a record, the fields use their defaults. Your submit handler maps the submitted values back to the record.

## Binding service-backed objects

A subject may be any object, such as a data object your application loads and saves through a service:

```php
use App\Data\ContactData;
use App\Services\ContactService;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;

Form::make('contact')
    ->subject(static fn (ContactService $contactService): ContactData => $contactService->load())
    ->fillUsing(static fn (ContactData $contact): array => ['name' => $contact->name])
    ->schema([
        TextInput::make('name')
            ->required(),
    ])
    ->submitUsing(static function (ContactService $contactService, array $data): void {
        $contactService->save($data);
    });
```

## Protecting manual edits

Use `protectAgainstConflicts()` to [review conflicting edits](persistence#resolving-concurrent-edits) in a form that saves through `submitUsing()`. Resolve and authorize the latest subject on each request. Give it a stable `subjectKey()` that distinguishes accounts and records, without including the version.

<DynamicSetting language="php" methods="subjectKey()" expressions="none" />

```php
use App\Data\ContactData;
use App\Services\ContactService;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Persistence\EditConflict;
use Illuminate\Http\Client\RequestException;

Form::make('contact')
    ->subject(static fn (ContactService $contactService): ContactData => $contactService->load())
    ->subjectKey(static fn (ContactData $contact): string => "contacts.{$contact->accountId}.{$contact->id}")
    ->fillUsing(static fn (ContactData $contact): array => [
        'name' => $contact->name,
        'email' => $contact->email,
    ])
    ->protectAgainstConflicts()
    ->schema([
        TextInput::make('name')->required(),
        TextInput::make('email')->email(),
    ])
    ->submitUsing(static function (Context $context, ContactService $contactService, ContactData $contact, array $data): void {
        try {
            $saved = $contactService->update($contact->id, $data, ifMatch: $contact->etag);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 412) {
                throw new EditConflict(previous: $exception);
            }

            throw $exception;
        }

        $context->replaceSubject($saved);
    });
```

Filament compares the values from `fillUsing()` and passes the validated, merged data to `submitUsing()` with the subject it just compared. Your service must check that subject's version atomically with the write, for example by sending its ETag in `If-Match`.

Throw `EditConflict` only when the service rejects a stale version without saving anything. Filament reloads the subject and compares the draft again without retrying the write. A timeout doesn't tell you whether the write succeeded.

After saving, Filament resolves the subject again unless you call `replaceSubject()` with the saved object. If its key changes, Filament reports the save but won't switch the editor to a different subject.

Return the full editable values from `fillUsing()`. If a draft field is missing from the original or latest form, Filament stops the save.

A [refresh action](../actions/overview#refreshing-a-form) or [real-time update](../schemas/realtime#refreshing-an-edit-form) resolves the subject again and calls `fillUsing()` without calling `submitUsing()`.

Filament refreshes and compares a manual repeater as one ordered list. If both users change it differently, or a hidden field appears in an existing row while the user edits the list, Filament stops the save so the user can reconcile the changes.

Manual conflict protection doesn't require model persistence or real-time updates. You can't combine it with `submitDirectly()`. Use `subjectKey(null)` to remove a key after turning protection off.

## Inheriting and overriding context

Components inherit the nearest subject around them, and each form starts with its own. Calling `subject()` on a component replaces the inherited subject for it and the components inside it, and `subject(null)` clears it. Callbacks may request the subject around that one as `$parentSubject`.

A section's `statePath()` nests its fields' state without changing their subject.

## Replacing the subject after an application write

After your submit handler or a component method saves a record, you may replace the subject with the saved record using `Context::replaceSubject()`:

```php
use App\Models\Post;
use Filament\Context;
use Filament\Forms\Components\Form;

Form::make('post')
    ->submitUsing(static function (Context $context, Post $post, array $data): void {
        $post->title = $data['headline'];
        $post->saveOrFail();

        $context->replaceSubject($post->fresh());
    });
```

The replacement must be an object of the same class, or an array for an array subject. After a successful submission, the form fills from it, and the next request looks up the record again.
