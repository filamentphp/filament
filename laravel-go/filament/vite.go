package filament

import (
	"context"
	"html/template"
	"slices"

	"go.laravel.com/view"
)

func viteFuncs(ctx context.Context) template.FuncMap {
	return template.FuncMap{
		// ctx stands for the context of the render that calls the function.
		"filamentVite": func(entryPoint string, appStyles ...string) (template.HTML, error) {
			entries := append(slices.Clone(appStyles), entryPoint)
			if theme, ok := ctx.Value(panelThemeKey{}).(string); ok {
				entries = []string{theme, entryPoint, pageComponent}
			}

			uniqueEntries := make([]string, 0, len(entries))
			for _, entry := range entries {
				if !slices.Contains(uniqueEntries, entry) {
					uniqueEntries = append(uniqueEntries, entry)
				}
			}

			functions := view.Funcs(ctx)
			tags, err := functions["vite"].(func(...string) (template.HTML, error))(uniqueEntries...)
			if err != nil {
				return "", err
			}

			return functions["viteReactRefresh"].(func() template.HTML)() + tags, nil
		},
	}
}
