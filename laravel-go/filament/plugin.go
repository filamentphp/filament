package filament

import (
	"context"
	"fmt"
	"reflect"

	"go.laravel.com/web"
)

// Plugin adds a module's resources, pages and components to the panels that
// use it. Its type identifies it, so a panel has at most one plugin of each
// type. Add it to a panel with [Panel.Plugin].
type Plugin interface {
	// Register configures the panel when [Panel.Plugin] adds the plugin, such
	// as with [Panel.Resources], [Panel.Pages] or, for setup on each request,
	// [Panel.Middleware].
	Register(panel *Panel)
}

type panelPlugin struct {
	plugin Plugin
	pages  []*Page
}

type panelKey struct{}

// Plugin adds plugin to the panel and runs its Register method. The panel's
// own resources and pages stay, and its later [Panel.Pages] calls keep the
// plugin's pages. Adding a second plugin of the same type panics.
func (p *Panel) Plugin(plugin Plugin) *Panel {
	for _, registered := range p.plugins {
		if reflect.TypeOf(registered.plugin) == reflect.TypeOf(plugin) {
			panic(fmt.Sprintf("filament: panel %q already has the plugin %T", p.id, plugin))
		}
	}

	registering := &panelPlugin{plugin: plugin}
	p.plugins = append(p.plugins, registering)
	previous := p.registeringPlugin
	p.registeringPlugin = registering
	defer func() { p.registeringPlugin = previous }()
	plugin.Register(p)

	return p
}

// CurrentPlugin returns the plugin of type T on the panel handling the
// request, from a callback's [Context] or a request's context. It reports
// false outside a request to a panel with that plugin.
func CurrentPlugin[T Plugin](ctx context.Context) (T, bool) {
	if panel, ok := ctx.Value(panelKey{}).(*Panel); ok {
		for _, registered := range panel.plugins {
			if plugin, ok := registered.plugin.(T); ok {
				return plugin, true
			}
		}
	}

	var missing T

	return missing, false
}

func (p *Panel) identifyPanel(r *web.Request, next web.Next) *web.Response {
	return next(r.WithContext(context.WithValue(r.Context(), panelKey{}, p)))
}
