---
title: Presence
---

## Showing who is on a page

Place `Presence::forPage()` where you want to show the other people on the page. Use `authorizeUsing()` to decide who may participate:

```php
use App\Models\User;
use Filament\Schemas\Components\Presence;
use Illuminate\Support\Facades\Gate;

Presence::forPage()
    ->authorizeUsing(static fn (User $participant) => Gate::forUser($participant)->inspect('manageSettings'));
```

Configure [panel access](../panels/authentication) and [real-time updates](realtime), and use a cache store shared by your servers that supports [atomic locks](https://laravel.com/docs/cache#atomic-locks). Filament uses the signed-in user's `name` and groups their tabs together.

Check the supplied `$participant`, who may be someone other than the current user. Filament separates panels and tenants and checks access again before sharing a participant's name or focus.

## Showing who is working on a record

Use `Presence::forRecord()` inside a form to share presence across pages for the same saved [subject](../forms/subjects):

```php
use App\Models\Post;
use App\Models\User;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Presence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

Form::make('post')
    ->subject(static function (Request $request): Post {
        $post = Post::onWriteConnection()->findOrFail($request->integer('post'));
        Gate::authorize('update', $post);

        return $post;
    })
    ->schema([
        Presence::forRecord()
            ->authorizeUsing(static fn (User $participant, Post $subject) => Gate::forUser($participant)->inspect('update', $subject)),
        TextInput::make('title'),
        TextInput::make('summary'),
    ]);
```

Filament shows focus beside a visible field with the same path on the same page, form and record. Fields inside modals or repeater items and fields revealed only by unsaved changes don't share focus.

Use `forPage()` for focus on forms without a subject. For forms with a subject, only `forRecord()` shares focus, so a change of record can't move a focus indicator to the wrong record.

Presence doesn't send draft values, lock fields, grant access or replace [conflict protection](../forms/persistence#resolving-concurrent-edits).

You may [share a participant check](10-discussions.md#sharing-a-participant-check) with record discussions by calling `authorizeParticipantUsing()` on the resource.

## Separating audiences

Give each audience a distinct `name()` when different groups work on the same page or record. If you place two presence components in the same schema, give them different [keys](overview#setting-component-keys):

```php
use App\Models\User;
use Filament\Schemas\Components\Presence;
use Illuminate\Support\Facades\Gate;

Presence::forPage()
    ->key('staffPresence')
    ->name('staff')
    ->authorizeUsing(static fn (User $participant) => Gate::forUser($participant)->inspect('viewStaff'));
```

## Recovering from a dropped connection

Filament checks presence every 10 seconds and when you reconnect. A tab that stops responding expires after 30 seconds. Other participants stop seeing it on their next check.
