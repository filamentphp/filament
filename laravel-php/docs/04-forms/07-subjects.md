---
title: Subjects
---

## Introduction

A subject supplies a server-owned array, object or class to a schema or component and its callbacks. It does not fill fields, save records, authorize access or start transactions. Use `subject()` with an array for [read-only entries](../05-infolists/01-overview.md), an Eloquent model or any native PHP object, including service-backed records.

Use [persistence](08-persistence.md) when you want Filament to load and save an explicit set of Eloquent attributes and owned relationships.

## Identifying a type without an object

Pass a class to `subject()` to identify the type without constructing an object, such as for a creation form:

```php
use App\Models\Post;
use Filament\Forms\Components\Form;

Form::make('post')
    ->subject(Post::class);
```

In callbacks, `$subjectType` is the class name and `$subject` is the native object or `null`. For arrays, request `array $subject` by name. Its `$subjectType` is `null`. You can also request an object by its native type, such as `?Post $post`. `Context::getSubjectType()`, `getSubject()` and `getParentSubject()` provide the same context explicitly. Passing a different class to `getSubject(Post::class)` is a configuration error.

Neither the class nor the record is serialized into form state. Project only the attributes the browser needs with `fillUsing()`.

## Resolving and authorizing an existing record

Pass an already authorized object with `subject($post)` when configuring a page for the current request. For a scoped lookup on each request, pass a callback and authorize access before returning the record:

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

This example opens with a query such as `/admin/posts?post=123`; panel pages do not add record route parameters. Protect the panel with authentication middleware. Query values, browser state and item keys are untrusted selectors, not authorization. Binding a subject does not authorize your writes or related records. A failed resolver retains its native status and never falls back to a creation form.

Resolution runs on each request that uses the scope, before dependent schemas, defaults, validation and handlers. Filament caches a resolution only within that request. State, ancestry or resolver changes may cause it to resolve again, so keep resolvers read-only.

A callback may return a class instead of an object to choose creation dynamically. Return a class deliberately; a callback returning `null` is an error, so a missing edit target never silently becomes a creation form. An explicit `subject(null)` clears context. The last `subject()` call replaces the previous setting without running its callback.

## Mapping attributes to fields

Use the form's `fillUsing()` callback to project only the attributes the form needs, renaming or nesting them as necessary:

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

With a class-only subject this fill returns `null`, leaving fields to their defaults. With a resolver it loads the bound record's values. Missing keys use defaults; explicit `null` replaces them. Your submit handler still maps the input to model writes or services.

For an intentional rename, use `TextInput::make('headline')->attribute('title')` and return `headline` from `fillUsing()`; see [mapping allowed attributes](08-persistence.md#mapping-allowed-attributes). With a passive subject, your submit handler still maps that input explicitly.

## Binding service-backed objects

A subject does not require an Eloquent model. You can bind a DTO, service, page, request or another application object. For an application `ContactData` object loaded and saved through a service:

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

Your service handles access checks and writes. `ModelPersistence` is only for automatic Eloquent loading and saving; a custom save callback does not turn it into a service-backed persistence adapter.

## Inheriting and overriding context

Schemas, layouts, fields, custom components and repeater items inherit their nearest subject. A layout's `statePath()` scopes field and entry lookups without selecting a related record. Every `Form` starts an independent subject boundary. Binding a subject to its child schema changes what the children see, while the form's callbacks and persistence still use the form's subject.

A child's `subject()` replaces the inherited subject. `subject(Post::class)` clears the inherited instance even when the class matches. `subject(null)` clears both type and instance. A child resolver receives its parent's context, while the child's callbacks receive the newly resolved context. `$parentSubject` supplies the immediate parent's array or object.

Give dynamic scopes distinct component keys when they represent distinct records or roles. Reuse the same callback or object when rebuilding the same existing-record scope inside a dynamic schema. A different callback or object starts a new resolution.

## Replacing the subject after an application write

After a submit handler or writing component method saves a native record, call `Context::replaceSubject()`:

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

Configure a subject on this form, and perform your own authorization and transaction handling. The replacement must match the bound class or be another array for an array subject. The handler immediately sees its staged replacement; Filament publishes it only after the handler succeeds. A successful submission refills from the replacement. A handler validation error retains the user's input and original subject. Reading methods and display callbacks cannot replace the record.

The replacement lasts for this request only. A later request must resolve and authorize the record again, using an edit route or server-owned continuation. Replacing the subject does not undo application database writes when a handler fails.

A writing method does not refill the form. Protected values already loaded in that request remain from the original fill, even when callbacks now see a replacement record. Use a successful submission when you need the form to refill from the saved replacement.
