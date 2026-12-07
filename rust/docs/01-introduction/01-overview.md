---
title: Overview
---

## Introduction

Filament for Rust lets you build admin panels for [Laravel Rust](https://laravel.com/rust) applications. You describe each page in Rust, as a tree of components such as sections, forms and fields, and Filament renders it with React through [Inertia](https://inertiajs.com):

```rust
use filament::forms::{Form, TextInput};
use filament::{Page, Panel};

Panel::new("admin").pages([Page::new("settings")
    .title("Settings")
    .schema([Form::new("settings").schema([
        TextInput::new("site_name").required(true),
    ])])])
```

> [!WARNING]
> Filament for Rust is experimental. Until 1.0, every 0.x release may contain breaking changes.

## Panels and pages

A [panel](../panels/overview) is a set of pages under one path, such as `/admin`, with its own navigation and theme. Each [page](../panels/pages) has a title and a schema: the components that make up its content.

## Schemas

A [schema](../schemas/overview) is a list of components. Layout components, such as [sections](../schemas/sections), hold other components, and content components, such as text, show something. You can build your own [custom components](../schemas/custom-components) with a React component and a few lines of Rust.

## Forms

A [form](../forms/overview) is a component that holds fields, such as a [text input](../forms/text-input), a [select](../forms/select) or a [repeater](../forms/repeater). It loads its values, validates them and passes them to your submit handler. Fields can [react to each other](../forms/live-updates) as the user edits them, and you can write [custom fields](../forms/custom-fields) that work exactly as Filament's own do.

## Checking the setup at startup

When your app boots, each panel checks its pages, forms and fields, and stops the app with a list of every mistake it finds, each with its location:

```
panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs option_label_using(), which labels and validates chosen values
```

This means mistakes such as two fields with the same name, or a select that can't label its values, show when you start the app, not when a user opens the page.

## Sharing the frontend with Filament for Go

Filament for Rust and [Filament for Go](https://github.com/filamentphp/filament-go) send the same props to the same React components, the `@filament-hq/ui` package. The [UI documentation](../../../ui/docs/01-overview.md) covers that package, the props each component receives, and how to write the React half of a custom component.
