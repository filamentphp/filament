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

Open this page with a query such as `/admin/posts?post=123`. The query comes from the browser, so scope the lookup to the user's records and authorize it. A failed lookup keeps its status, such as `404`, and never becomes a creation form.

The callback runs once per request, so keep it free of side effects. It may return a class instead of an object to create a record, but not `null`.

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

Without a record, the fill returns `null` and the fields use their defaults. Your submit handler maps the submitted values back to the record.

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

The replacement must be an object of the same class, or an array for an array subject. After a successful submission, the form fills from it. It lasts for the current request only, so the next request looks up the record again.
