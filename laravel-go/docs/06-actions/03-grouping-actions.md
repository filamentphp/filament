---
title: Grouping actions
---

## Introduction

You may group actions into a dropdown or a row of adjacent buttons:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewActionGroup("tools").
	Actions([]filament.Component{
		actions.NewAction("help").
			URL("/help"),
	})
```

## Grouping and styling actions

Give each group a local key. Its `Actions()` accepts only actions and other action groups. The following dropdown contains `tools.help` and `tools.home`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewActionGroup("tools").
	Label("Team tools").
	Actions([]filament.Component{
		actions.NewAction("help").
			Icon(filament.HeroiconArrowRight).
			URL("/help"),
		actions.NewAction("home").
			URL("/"),
	})
```

Set `ButtonGroup(true)` to show adjacent buttons instead. You can set the group's own `Icon()` and `Color()` or hide or disable the whole group.

<DynamicSetting language="go" methods="Label() ButtonGroup() Icon() Color() Hidden() Disabled()" expressions="browser" />
