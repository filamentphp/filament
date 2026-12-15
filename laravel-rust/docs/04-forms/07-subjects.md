---
title: Subjects
---

## Introduction

A subject gives a schema, a component and their callbacks a JSON value, a struct or a type, such as the record a form edits. It doesn't fill fields, save anything or authorize access. To load and save a model, use [persistence](persistence) instead.

## Identifying a type without an object

You may pass `Subject::of()` to `subject()` to name the type a form works with before a record exists, such as in a creation form:

```rust
use filament::Subject;
use filament::forms::Form;

use crate::models::Post;

Form::new("post")
    .subject(Subject::of::<Post>())
```

Callbacks read the type's `TypeId` with `context.subject_type()`, and the object, or `None`, with `context.subject::<Post>()?`. A JSON subject, which you pass to `subject()` as a `serde_json::Value`, is read with `context.subject::<Value>()?`.

## Resolving and authorizing an existing record

You may pass a closure to `Subject::resolve_using()` that looks up and authorizes the record on each request:

<DynamicSetting language="rust" methods="resolve_using()" expressions="none" />

```rust
use filament::forms::{Form, TextInput};
use filament::{Context, Subject};
use laravel::OrAbort;
use laravel::auth::Authorizable;
use serde_json::json;

use crate::models::{Post, PostPolicy, User};

#[laravel::query]
struct Selection {
    post: u64,
}

Form::new("post")
    .subject(Subject::of::<Post>()
        .resolve_using(|context: Context| async move {
            let request = context.request();
            let user = request.user::<User>().await?.or_abort(401)?;
            let selection: Selection = request.query().await?;
            let post = Post::query()
                .filter(Post::user_id.eq(user.id))
                .find_or_fail(selection.post)
                .await?;

            user.authorize(PostPolicy::update, &post).await?;

            Ok(post)
        }))
    .fill_using(|context: Context| async move {
        Ok(context.subject::<Post>()?.map(|post| json!({ "headline": post.title })))
    })
    .schema([TextInput::new("headline")
        .required(true)])
```

Open this page with a query such as `/admin/posts?post=123`. The query comes from the browser, so scope the lookup to the user's records and authorize it. A failed lookup keeps its status, such as `404`, and never becomes a creation form.

The closure runs on each request that needs the subject, and again if the form's state changes within one, so keep it free of side effects. It must return an object of the subject's type.

## Mapping attributes to fields

You may load only the attributes the form needs, under any field names, from the form's `fill_using()` callback:

```rust
use filament::forms::{Form, TextInput};
use filament::{Context, Subject};
use serde_json::json;

use crate::models::Post;

Form::new("post")
    .subject(Subject::of::<Post>())
    .fill_using(|context: Context| async move {
        Ok(context.subject::<Post>()?.map(|post| json!({
            "title": post.title,
            "body": post.body,
        })))
    })
    .schema([
        TextInput::new("title")
            .required(true),
        TextInput::new("body"),
    ])
```

Without a record, the fill returns `None` and the fields use their defaults. Your submit handler maps the submitted values back to the record.

## Binding service-backed objects

A subject may be any value, such as a data struct your application loads and saves through a service:

```rust
use filament::forms::{Form, TextInput};
use filament::{Context, Subject};
use serde::{Deserialize, Serialize};
use serde_json::json;

#[derive(Deserialize, Serialize)]
struct ContactData {
    name: String,
}

async fn load_contact() -> laravel::Result<ContactData> {
    // Load from your service...
    Ok(ContactData { name: String::new() })
}

async fn save_contact(_contact: ContactData) -> laravel::Result<()> {
    // Save through your service...
    Ok(())
}

Form::new("contact")
    .subject(Subject::of::<ContactData>()
        .resolve_using(|_| load_contact()))
    .fill_using(|context: Context| async move {
        Ok(context.subject::<ContactData>()?.map(|contact| json!({ "name": contact.name })))
    })
    .schema([TextInput::new("name")
        .required(true)])
    .submit_using(|_, contact: ContactData| save_contact(contact))
```

## Inheriting and overriding context

Components inherit the nearest subject around them, and each form starts with its own. Calling `subject()` on a component replaces the inherited subject for it and the components inside it, and `subject(Subject::none())` clears it. Callbacks may read the subject around that one with `context.parent_subject::<Post>()?`.

A section's `state_path()` nests its fields' state without changing their subject.

## Replacing the subject after an application write

After your submit handler or a component method saves a record, you may replace the subject with the saved record using `context.replace_subject()`:

```rust
use filament::Context;
use filament::forms::Form;
use laravel::OrAbort;
use serde::Deserialize;

use crate::models::Post;

#[derive(Deserialize)]
struct PostData {
    headline: String,
}

Form::new("post")
    .submit_using(|context: Context, data: PostData| async move {
        let mut post = Post::clone(&*context.subject::<Post>()?.or_abort(404)?);
        post.update().title(data.headline).await?;

        context.replace_subject(post)?;

        Ok(())
    })
```

The replacement must be an object of the same type, or a JSON value for a JSON subject. After a successful submission, the form fills from it. It lasts for the current request only, so the next request looks up the record again.
