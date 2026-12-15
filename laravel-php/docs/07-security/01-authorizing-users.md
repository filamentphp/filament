---
title: Authorizing users
---

## Introduction

A panel's [middleware](../02-panels/01-overview.md#protecting-a-panel) decides who may open the panel, and every request its components make. It doesn't decide what each user may see or change inside it. Your callbacks do that, from the request.

Filament validates submitted field values against their settings and the [rules](../04-forms/01-overview.md#adding-validation-rules) you add. Validation does not authorize access. Treat all browser input as untrusted:

- The form's state, which every callback reads, and the `$data` your submit handler receives.
- A method's `$arguments`, and a select's `$search`.
- A hook's old value, `$old`.

Setting callbacks read state before submission validation. Submit handlers receive validated values, but must still check permissions.

A user can send any values, call any method of a component on the page, and make any branch of a [`schema()`](../03-schemas/01-overview.md#working-out-components-from-the-forms-state) callback appear.

## Reading the user from the request

Read the signed-in user from the injected `Request` or with `#[CurrentUser]` to authorize or scope what a callback returns, such as the records a select may search. Never decide what a user may see or change from the form's state alone.

## Protecting values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../03-schemas/05-expressions.md) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. The form's state comes from the browser, so an expression, or a callback that reads the form's state, can be turned off by the user.
- Never put secrets, or values only some users may see, in an expression, since every value written into one reaches the browser.

## Checking the submission

The submit handler receives validated values, not permission to save them. Check that the user may change each record and value before saving. Throw `ValidationException::withMessages()` for invalid choices to show messages under fields; use Laravel's authorization, such as `Gate::authorize()`, to deny an operation.

## Validating with the database

Database rules such as `Rule::unique()` and `Rule::exists()` check a table, not whether the user may read or change its records. Scope them to the records the user may access with `where()`, and take the IDs they ignore from the server, such as the [bound record](../04-forms/07-subjects.md), never from the form's state, which the user can change:

```php
use App\Models\Post;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Validation\Rule;

TextInput::make('slug')
    ->rules(static function (#[CurrentUser] User $user, ?Post $post = null): array {
        if ($post === null) {
            throw new \LogicException('An authorized post is required for this edit form.');
        }

        return [
            Rule::unique('posts', 'slug')
                ->where('user_id', $user->getKey())
                ->ignore($post),
        ];
    });
```

Two requests can pass a uniqueness check at once, so back the column with a unique index too.

## Checking methods

A method's arguments and the form's state come from the browser. Authorize the user before querying with them in [custom component methods](../03-schemas/04-custom-components.md#adding-server-methods) and a select's [search and selection resolver](../04-forms/03-select.md#searching-the-server). The resolver must apply the same access scope as the search, since it validates chosen IDs.
