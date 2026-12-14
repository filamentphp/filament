---
title: Overview
---

## Introduction

Filament for Laravel Go lets you build admin panels for [Laravel Go](https://laravel.com/go) applications. You describe each page in Go, as a tree of components such as sections, forms and fields, and Filament renders it with React through [Inertia](https://inertiajs.com):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

filament.NewPanel("admin").
	Pages(
		filament.NewPage("settings").
			Title("Settings").
			Schema([]filament.Component{
				forms.NewForm("settings").
					Schema([]filament.Component{
						forms.NewTextInput("site_name").
							Required(true),
					}),
			}),
	)
```

> [!WARNING]
> The Inertia-based implementation of Filament for Laravel Go is unreleased and experimental, with no compatibility guarantees.

To set up Filament, visit the [installation guide](installation), then build your first page with the [quickstart](quickstart).

## Panels and pages

A [panel](../panels/overview) is a set of pages under one path, such as `/admin`, with its own navigation and theme. Each [page](../panels/pages) has a title and a schema: the components that make up its content.

## Schemas

A [schema](../schemas/overview) is a list of components. Layout components, such as [sections](../schemas/sections), hold other components, and content components, such as text, show something. You can build your own [custom components](../schemas/custom-components) with a React component and a Go type.

## Forms

A [form](../forms/overview) holds fields, such as a [text input](../forms/text-input), a [select](../forms/select) or a [repeater](../forms/repeater). It loads values, validates them and passes them to your submit handler. Fields can follow each other's values with [expressions](../schemas/expressions) or [live updates](../forms/live-updates). You may also build [custom fields](../forms/custom-fields).

## Infolists

An [infolist](../infolists/overview) displays read-only values. Add `infolists.NewTextEntry()` for a single value or a [repeatable entry](../infolists/repeatable-entry) for a collection. Use entries directly in a page's schema or to [preview form values](../infolists/overview#showing-a-form-summary) without adding fields to the submission.

## Checking the setup at startup

When your app boots, each panel checks its configuration and reports any problems before accepting requests. The [panels documentation](../panels/overview#checking-the-panels-setup) explains which components can be checked at startup.

## Writing the frontend

Filament's React components are the `@filament-hq/ui` package. The [UI documentation](../../../ui/docs/01-overview.md) covers that package, the props each component receives, and how to write the React half of a custom component.
