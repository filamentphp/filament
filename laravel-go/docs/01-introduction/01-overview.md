---
title: Overview
---

## Introduction

Filament for Laravel Go builds admin panels for [Laravel Go](https://laravel.com/go) applications. You describe each page in Go as a list of components, such as sections, forms and fields, and Filament renders it with React through [Inertia](https://inertiajs.com):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

filament.NewPanel("admin").
	Pages(
		filament.NewPage("settings").
			Title("Settings").
			Content([]filament.Component{
				forms.NewForm("settings").
					Schema([]filament.Component{
						forms.NewTextInput("site_name").
							Required(true),
					}),
			}),
	)
```

> [!WARNING]
> Filament for Laravel Go is unreleased and experimental, with no compatibility guarantees.

To set up Filament, follow the [installation guide](installation), then build your first page with the [quickstart](quickstart).

## Panels and pages

A [panel](../panels/overview) is a set of pages under one path, such as `/admin`, with its own navigation and [theme](../panels/themes). Each [page](../panels/pages) has a title and a schema.

## Schemas

A [schema](../schemas/overview) is the list of components that make up a page, or the content of another component. [Sections](../schemas/sections) group components under a heading, and [text](../schemas/primes) shows a paragraph. You may also build your own [custom components](../schemas/custom-components).

## Forms

A [form](../forms/overview) holds fields, such as a [text input](../forms/text-input), a [select](../forms/select), a [file upload](../forms/file-upload) or a [repeater](../forms/repeater). It loads their values, validates them and passes them to your submit handler. Fields can follow each other's values with [expressions](../schemas/expressions) or [live updates](../forms/live-updates). You may also build your own [custom fields](../forms/custom-fields).

## Infolists

An [infolist](../infolists/overview) displays read-only values with entries, such as a text entry or a [repeatable entry](../infolists/repeatable-entry) for a collection. You may add entries to a page's schema or beside a form's fields.

## Actions

An [action](../actions/overview) is a button or link in a schema. It can run a server callback, ask for confirmation or open a [modal](../actions/modals) that collects input.

## Resources

A [resource](../resources/overview) defines which records and attributes a user can read. You can find a record by key or filter, sort and paginate a list without building a page.

## Tables

A [table](../tables/overview) displays a resource list, a model query or records supplied by your application. You can filter, sort and paginate the records, open a row or build a custom column.

## Writing the frontend

Filament's React components are the `@filament-hq/ui` package. The [UI documentation](../../../ui/docs/01-overview.md) covers the package, the props each component receives, and how to write the React half of a custom component.
