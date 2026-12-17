---
title: Authorizing users
---

## Introduction

Use [panel authentication](../panels/authentication) or your application's [middleware](../panels/overview#protecting-a-panel) to decide who may open the panel and send its requests. Your callbacks decide what each user may see or change inside it, from the request.

## Treating browser input as untrusted

Validation checks values against your fields' settings and [rules](../forms/validation), not the user's permissions. A user can send any values, call any method of a visible component, and make any branch of a [`schema()` callback](../schemas/overview#working-out-components-from-the-forms-state) appear. Treat these as untrusted:

- The form's state, which every callback reads, and the `$data` your submit handler receives.
- A method's `$arguments`, and a select's search.
- A hook's `$old` value.

## Reading the user from the request

On a page that requires authentication, read Laravel's signed-in user with `#[CurrentUser]` or from the injected `Request`. This works with both panel login and your application's middleware:

```php
use App\Models\User;
use Filament\Schemas\Components\Section;
use Illuminate\Container\Attributes\CurrentUser;

Section::make('Administration')
    ->visible(static fn (#[CurrentUser] User $user): bool => $user->can('access-admin'));
```

If you're editing another user, request `#[CurrentUser] User $actor` for the signed-in user and `User $subject` for the [record being edited](../forms/subjects). A `User` type hint alone can resolve to the record. If guests may visit the page, use `#[CurrentUser] ?User $actor` and handle `null`.

Root model persistence requires [`authorizeUsing()`](../forms/persistence#resolving-and-authorizing-records). Actions run without a permission check unless you [authorize them separately](../actions/overview#authorizing-and-controlling-execution).

Never decide what a user may see or change from the form's state alone.

## Hiding and disabling values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. An expression, or a callback that reads the form's state, follows values the user controls.
- Never put secrets, or values only some users may see, in an expression. Every value in one reaches the browser.

## Checking the submission

Your submit handler receives validated values, not permission to save them. Check that the user may change each record and value before saving. Throw `ValidationException::withMessages()` to show a message under a field, or use Laravel's authorization, such as `Gate::authorize()`, to deny the operation.

## Validating with the database

Database rules such as `unique()` and `exists()` check a table, not whether the user may read its records. Scope them to the user's records with their `modifyRuleUsing` parameter. `unique()` ignores the form's [subject](../forms/subjects); take any other record it ignores from the server, never from the form's state:

```php
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Validation\Rules\Unique;

TextInput::make('slug')
    ->unique(table: 'posts', modifyRuleUsing: static fn (Unique $rule, #[CurrentUser] User $user): Unique => $rule->where('user_id', $user->getKey()));
```

Two requests can pass a uniqueness check at the same time, so back the column with a unique index too.

## Checking methods

Authorize the user before querying with a method's arguments or the form's state, in [custom component methods](../schemas/custom-components) and a select's [search results and option labels](../forms/select#returning-custom-search-results). `getOptionLabelsUsing()` must apply the same scope as the search, since it validates the options the user chose.
