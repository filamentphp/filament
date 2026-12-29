package filament

import (
	"cmp"
	"context"
	"encoding/json/v2"
	"errors"
	"net/http"
	"slices"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

const defaultGlobalSearchDebounce = 500 * time.Millisecond

type panelGlobalSearch struct {
	enabled     bool
	keyBindings []string
	debounce    Prop[time.Duration]
}

type globalSearchProps struct {
	KeyBindings []string `json:"keyBindings"`
	Debounce    int64    `json:"debounce"`
}

type globalSearchGroup struct {
	Resource string               `json:"resource"`
	Label    string               `json:"label"`
	Results  []globalSearchResult `json:"results"`
}

type globalSearchResult struct {
	Title   string               `json:"title"`
	URL     string               `json:"url"`
	Details []globalSearchDetail `json:"details"`
}

type globalSearchDetail struct {
	Label string `json:"label"`
	Value string `json:"value"`
}

// GlobalSearch allows the panel to search resources that opt in.
func (p *Panel) GlobalSearch(condition bool) *Panel {
	p.globalSearch.enabled = condition

	return p
}

// GlobalSearchKeyBindings replaces the shortcuts that focus global search.
func (p *Panel) GlobalSearchKeyBindings(bindings ...string) *Panel {
	p.globalSearch.keyBindings = slices.Clone(bindings)

	return p
}

// GlobalSearchDebounce sets how long typing must pause before searching.
func (p *Panel) GlobalSearchDebounce[V time.Duration | func(*Context) (time.Duration, error)](debounce V) *Panel {
	p.globalSearch.debounce = NewProp[time.Duration](debounce)

	return p
}

// WithoutGlobalSearchDebounce restores the half-second delay.
func (p *Panel) WithoutGlobalSearchDebounce() *Panel {
	return p.GlobalSearchDebounce(defaultGlobalSearchDebounce)
}

func (p *Panel) globalSearchProps(ctx context.Context) (*globalSearchProps, error) {
	if !p.globalSearch.enabled {
		return nil, nil
	}
	for _, resource := range p.orderedResources {
		search, err := resource.prepareGlobalSearch(ctx)
		if err != nil {
			return nil, err
		}
		if search == nil {
			continue
		}
		debounce, err := p.globalSearch.debounce.resolve(ctx, nil)
		if err != nil {
			return nil, err
		}
		if debounce < 0 {
			return nil, errors.New("filament: GlobalSearchDebounce must be non-negative")
		}

		return &globalSearchProps{KeyBindings: append([]string{}, p.globalSearch.keyBindings...), Debounce: debounce.Milliseconds()}, nil
	}

	return nil, nil
}

type globalSearchResource struct {
	slug, label string
	sort        int
	results     func(string) ([]globalSearchResult, error)
}

// A nil slice means search is unavailable, not that the query found no matches.
func (p *Panel) globalSearchResults(ctx context.Context, term string) ([]globalSearchGroup, error) {
	if !p.globalSearch.enabled {
		return nil, nil
	}
	var resources []*globalSearchResource
	for _, resource := range p.orderedResources {
		search, err := resource.prepareGlobalSearch(ctx)
		if err != nil {
			return nil, err
		}
		if search != nil {
			resources = append(resources, search)
		}
	}
	if len(resources) == 0 {
		return nil, nil
	}
	slices.SortStableFunc(resources, func(left, right *globalSearchResource) int {
		return cmp.Compare(left.sort, right.sort)
	})
	groups := []globalSearchGroup{}
	for _, resource := range resources {
		results, err := resource.results(term)
		if err != nil {
			return nil, err
		}
		if len(results) > 0 {
			groups = append(groups, globalSearchGroup{Resource: resource.slug, Label: resource.label, Results: results})
		}
	}

	return groups, nil
}

func (p *Panel) callGlobalSearch(ctx context.Context, request *methodRequest) *web.Response {
	value, supplied := request.Arguments["search"]
	term, ok := value.(string)
	if supplied && value == nil {
		// Laravel converts blank strings to null. Distinguish them from an explicit JSON null.
		body, err := memoOf(ctx).request.PeekBody(maxMethodBody)
		if err != nil {
			return web.Fail(err)
		}
		var raw struct {
			Arguments struct {
				Search *string `json:"search"`
			} `json:"arguments"`
		}
		ok = json.Unmarshal(body, &raw) == nil && raw.Arguments.Search != nil
	}
	if !ok {
		return localization.Abort(ctx, http.StatusUnprocessableEntity)
	}
	groups, err := p.globalSearchResults(ctx, term)
	if _, invalid := errors.AsType[InvalidSelection](err); invalid {
		return localization.Abort(ctx, http.StatusUnprocessableEntity)
	}
	if err != nil {
		return web.Fail(err)
	}
	if groups == nil {
		return localization.Abort(ctx, http.StatusNotFound)
	}

	return web.JSON(methodResponse{Result: groups})
}
