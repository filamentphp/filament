package filament

import (
	"context"
	"encoding/json"
	"html/template"
	"slices"
	"strings"

	"go.laravel.com/view"
)

func viteFuncs(ctx context.Context) template.FuncMap {
	return template.FuncMap{
		// ctx stands for the context of the render that calls the function.
		"filamentVite": func(entryPoint string, appStyles ...string) (template.HTML, error) {
			entries := append(slices.Clone(appStyles), entryPoint)
			var script template.HTML
			if assets, ok := ctx.Value(panelAssetsKey{}).(*panelAssets); ok {
				entries = []string{assets.theme, entryPoint, pageComponent}
				if assets.themeMode != nil {
					var err error
					if script, err = themeModeScript(*assets.themeMode, view.Funcs(ctx)["cspNonce"].(func() string)()); err != nil {
						return "", err
					}
				}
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

			return script + functions["viteReactRefresh"].(func() template.HTML)() + tags, nil
		},
	}
}

// themeModeScript applies the panel's appearance before the first paint, and
// again when the operating system's appearance changes.
func themeModeScript(mode themeMode, nonce string) (template.HTML, error) {
	// encoding/json escapes <, > and & inside strings, so the configuration can't close the script.
	configuration, err := json.Marshal(mode)
	if err != nil {
		return "", err
	}
	if nonce != "" {
		nonce = ` nonce="` + template.HTMLEscapeString(nonce) + `"`
	}

	return template.HTML(strings.NewReplacer("{nonce}", nonce, "{configuration}", string(configuration)).Replace(`<script{nonce}>
    (({ panel, mode, switcher }) => {
        const key = 'filament:theme:' + JSON.stringify([panel])
        const query = matchMedia('(prefers-color-scheme: dark)')
        const apply = () => {
            let current = mode
            if (switcher) {
                try {
                    const stored = localStorage.getItem(key)
                    if (['light', 'dark', 'system'].includes(stored)) current = stored
                } catch {}
            }
            document.documentElement.classList.toggle('dark', current === 'dark' || (current === 'system' && query.matches))
        }
        apply()
        query.addEventListener('change', apply)
    })({configuration})
</script>
`)), nil //nolint:gosec // The script is fixed and its configuration is JSON with HTML characters escaped.
}
