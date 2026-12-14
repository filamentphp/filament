---
title: Overview
---

## Introduction

Filament for Laravel Rust lets you build admin panels for [Laravel Rust](https://laravel.com/rust) applications. You define pages using components such as sections, forms and fields. Filament renders them with React through [Inertia](https://inertiajs.com):

```rust
use filament::forms::{Form, TextInput};
use filament::{Page, Panel};

Panel::new("admin")
    .pages([Page::new("settings")
        .title("Settings")
        .schema([Form::new("settings")
            .schema([TextInput::new("site_name")
                .required(true)])])])
```

> [!WARNING]
> The Inertia-based implementation of Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees.

To set up Filament, visit the [installation guide](installation), then build your first page with the [quickstart](quickstart).

## Panels and pages

A [panel](../panels/overview) is a set of pages under one path, such as `/admin`, with its own navigation and theme. Each [page](../panels/pages) has a title and a schema: the components that make up its content.

## Schemas

A [schema](../schemas/overview) is a list of components. Layout components, such as [sections](../schemas/sections), hold other components, and content components, such as text, show something. You can build your own [custom components](../schemas/custom-components) with a React component and a few lines of Rust.

## Forms

A [form](../forms/overview) holds fields, such as a [text input](../forms/text-input), a [select](../forms/select), a [file upload](../forms/file-upload) or a [repeater](../forms/repeater). It loads and validates values, then passes them to your submit handler. Fields can follow each other's values with [expressions](../schemas/expressions) or [live updates](../forms/live-updates). You may also build [custom fields](../forms/custom-fields).

## Infolists

An [infolist](../infolists/overview) displays read-only values. Add `TextEntry` for a single value or a [repeatable entry](../infolists/repeatable-entry) for a collection directly to a page's schema. You can also [preview values alongside form fields](../infolists/overview#showing-a-form-summary) without adding them to the submission.

## Checking the setup at startup

When your app boots, each panel checks its pages, forms and fields, and stops the app with a list of every mistake it finds, as the [panels documentation](../panels/overview#checking-the-panels-setup) explains.

## Writing the frontend

Filament's React components are the `@filament-hq/ui` package. The [UI documentation](../../../ui/docs/01-overview.md) covers that package, the props each component receives, and how to write the React half of a custom component.
