package filament

import (
	"context"
	"errors"
	"net/http"
	"slices"
	"strings"
	"time"

	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

type pollingResult struct {
	Component string    `json:"component"`
	Status    int       `json:"status"`
	Result    *wireNode `json:"result"`
}

func (t *tree) callPolling(ctx context.Context, request *methodRequest, state *FormState) (response methodResponse, ok bool, err error) {
	if raw, batch := request.Arguments["components"]; batch {
		components, valid := raw.([]any)
		if !valid || len(components) < 1 || len(components) > 50 {
			return response, true, wire.InvalidArguments("arguments.components", localization.Get(ctx, "filament-schemas::validation.polling_components"))
		}
		keys := make([]string, len(components))
		seen := make(map[string]bool, len(components))
		for index, component := range components {
			key, valid := component.(string)
			if !valid || strings.TrimSpace(key) == "" || len(key) > maxNameBytes || seen[key] || index == 0 && key != request.Component {
				return response, true, wire.InvalidArguments("arguments.components", localization.Get(ctx, "filament-schemas::validation.component_keys"))
			}
			keys[index], seen[key] = key, true
		}

		results := make([]pollingResult, 0, len(keys))
		for _, key := range keys {
			if err := ctx.Err(); err != nil {
				return response, true, err
			}

			result := pollingResult{Component: key}
			// Let Laravel render and report failures, including panics and custom
			// error responses, without exposing their bodies in the batch.
			rendered := web.Handler(func(*web.Request) *web.Response {
				node, found, err := t.poll(ctx, key, state)
				if err != nil {
					return web.Fail(err)
				}
				if !found {
					return localization.Abort(ctx, http.StatusNotFound)
				}
				result.Result = &node

				return web.Text("")
			}).Respond(memoOf(ctx).request)
			if err := ctx.Err(); err != nil {
				return response, true, err
			}

			result.Status = rendered.Status
			results = append(results, result)
		}
		response.Result = results

		return response, true, nil
	}

	response.Result, ok, err = t.poll(ctx, request.Component, state)

	return response, ok, err
}

func (t *tree) poll(ctx context.Context, key string, state *FormState) (node wireNode, ok bool, err error) {
	index := t.indexOf(key)
	if index < 0 {
		return node, false, nil
	}
	reads := pageStateOf(ctx)
	frame := 0
	if reads != nil {
		frame = reads.enter()
	}
	hidden, _, _, err := t.hiddenDisabled(ctx, index, state)
	if reads != nil {
		reads.leave(frame)
	}
	if err != nil {
		return node, true, err
	}
	if hidden {
		// A component the page state hides keeps following it, so it can show
		// again. Visibility is resolved once per request and its reads kept on
		// the entries, so a cached check reads nothing here.
		var paths []string
		for _, owner := range append([]int{index}, t.ancestors(index)...) {
			for _, path := range t.entries[owner].visibilityPageStateReads {
				if !slices.Contains(paths, path) {
					paths = append(paths, path)
				}
			}
		}
		entry := t.entries[index]
		if len(paths) == 0 || entry.key == "" || entry.direct || !t.readOnlyBranch(index) {
			return node, false, nil
		}

		return wireNode{Type: entry.component.Node().Type, Key: entry.key, Hidden: true, Props: struct{}{}, PageState: paths}, true, nil
	}
	if usable, _, err := t.usable(ctx, index, state, false); !usable {
		return node, err != nil, err
	}
	// A component that follows page state refreshes when it changes, even without polling.
	polling := settingsOf(t.entries[index].component).hasPollingConfiguration()
	if !polling && (t.entries[index].key == "" || !t.readOnlyBranch(index)) {
		return node, false, nil
	}

	node, err = t.render(ctx, index, state, &targetRead{})
	if err == nil && !polling && len(node.PageState) == 0 {
		return wireNode{}, false, nil
	}

	return node, true, err
}

func (c *componentSettings) hasPollingConfiguration() bool {
	if c == nil {
		return false
	}

	interval, fixed := c.pollingInterval.Value()

	return interval != nil || !fixed
}

func (t *tree) checkPolling(index int) error {
	settings := settingsOf(t.entries[index].component)
	if !settings.hasPollingConfiguration() {
		return nil
	}
	if strings.TrimSpace(settings.ownKey()) == "" || t.entries[index].direct || !t.readOnlyBranch(index) {
		return errors.New("filament: polling requires a keyed, read-only component in an ordinary page or form")
	}
	if interval, fixed := settings.pollingInterval.Value(); fixed {
		_, err := pollingMilliseconds(*interval)

		return err
	}

	return nil
}

func (t *tree) pollingInterval(ctx *Context, index int) (int, error) {
	settings := settingsOf(t.entries[index].component)
	if !settings.hasPollingConfiguration() {
		return 0, nil
	}
	if err := t.checkPolling(index); err != nil {
		return 0, err
	}
	interval, err := settings.pollingInterval.Resolve(ctx)
	if err != nil || interval == nil {
		return 0, err
	}

	return pollingMilliseconds(*interval)
}

func pollingMilliseconds(interval time.Duration) (int, error) {
	if interval < time.Millisecond || interval > 2147483647*time.Millisecond || interval%time.Millisecond != 0 {
		return 0, errors.New("filament: a polling interval must be whole milliseconds between 1 and 2147483647")
	}

	return int(interval / time.Millisecond), nil
}
