---
title: Model binding
---

## Introduction

A binding supplies server-owned model context to a component and its callbacks. It does not fill fields, save records, authorize access or start transactions. You can bind any native PHP object, including service-backed records that do not use Eloquent. Forms without a binding remain data-only.

Use [persistence](07-persistence.md) when you want Filament to load and save an explicit set of Eloquent attributes and owned relationships.

## Identifying a model without a record

Use `Binding::model()` for a creation form. It identifies the class without constructing an empty record:

```php
use App\Models\Post;
use Filament\Binding;
use Filament\Forms\Components\Form;

Form::make('post')
    ->binding(Binding::model(Post::class));
```

In callbacks, `$model` is the class name and `$record` is the native object or `null`. You can also request the bound record by its native type, such as `?Post $post`. `Context::getModel()`, `getRecord()` and `getParentRecord()` provide the same context explicitly. Passing a different class to `getRecord(Post::class)` is a configuration error.

Neither the class nor the record is serialized into form state. Project only the attributes the browser needs with `fillUsing()`.

## Resolving and authorizing an existing record

Use `recordUsing()` for a scoped lookup, and authorize access before returning the record:

<DynamicSetting language="php" methods="recordUsing()" expressions="none" />

```php
use App\Models\Post;
use Filament\Binding;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

Form::make('post')
    ->binding(Binding::model(Post::class)
        ->recordUsing(static function (Request $request): Post {
            $post = $request->user()->posts()->findOrFail($request->route('post'));
            Gate::authorize('update', $post);

            return $post;
        }))
    ->fillUsing(static fn (Post $record): array => ['headline' => $record->title])
    ->schema([TextInput::make('headline')->required()]);
```

Protect the panel with authentication middleware. Route parameters, browser state and item keys are untrusted selectors, not authorization. Binding does not authorize your writes or related records. A failed resolver retains its native status and never falls back to a creation form.

Resolution runs on each request that uses the scope, before dependent schemas, defaults, validation and handlers. Filament caches a resolution only within that request. State, ancestry or resolver changes may cause it to resolve again, so keep resolvers read-only.

## Inheriting and overriding context

Containers, fields, custom components and repeater items inherit their nearest binding. A state path only nests values; it does not select a related record. Every `Form` starts an independent binding boundary.

A child's `binding()` replaces both model and record. `Binding::model(Post::class)` clears the inherited record even when the class matches. `binding(null)` clears both. A child resolver receives its parent's context, while the child's callbacks receive the newly resolved context. `$parentRecord` supplies the immediate parent's record.

Give dynamic scopes distinct component keys when they represent distinct records or roles. Reuse a binding configuration when rebuilding the same existing-record scope inside a dynamic schema. Changing its resolver configuration resolves a new record; cloning the binding retains its configuration identity.

## Rebinding after an application write

After a submit handler or writing component method saves a native record, call `Context::rebind()`:

```php
use App\Models\Post;
use Filament\Context;
use Filament\Forms\Components\Form;

Form::make('post')
    ->submitUsing(static function (Context $context, Post $record, array $data): void {
        $record->title = $data['headline'];
        $record->saveOrFail();
        $context->rebind($record->fresh());
    });
```

Configure a binding on this form, and perform your own authorization and transaction handling. The replacement must match the bound class. The handler immediately sees its staged replacement; Filament publishes it only after the handler succeeds. A successful submission refills from the replacement. A handler validation error retains the user's input and original binding. Reading methods and display callbacks cannot rebind.

The replacement lasts for this request only. A later request must resolve and authorize the record again, using an edit route or server-owned continuation. Rebinding does not undo application database writes when a handler fails.

A writing method does not refill the form. Protected values already loaded in that request remain from the original fill, even when callbacks now see a replacement record. Use a successful submission when you need the form to refill from the saved replacement.
