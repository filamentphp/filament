---
title: Themes
---

## Introduction

A panel's pages load a theme instead of your app's CSS. By default, that's Filament's own. You may load your own theme using the `ViteTheme()` method, passing the path of a CSS file that Vite builds:

```go
import "github.com/filamentphp/filament-go"

filament.NewPanel("admin").
	ViteTheme("resources/css/filament/admin/theme.css")
```

Keep each panel's theme in `resources/css/filament/<panel>/theme.css`, and add it to the `input` of Laravel's Vite plugin in `vite.config.ts`:

```ts
laravel({
    input: ['resources/css/filament/admin/theme.css', 'resources/js/app.tsx'],
}),
```

To learn how to write the theme, including its CSS variables and classes and the styles of your custom components, visit the [UI documentation on themes](../../../ui/docs/04-themes.md).
