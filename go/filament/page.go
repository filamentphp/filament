package filament

import (
	"context"
	"net/http"
	"slices"
	"strings"

	"go.laravel.com/web"
)

// Page is a page of a panel, served at the panel's path followed by its slug,
// such as /admin/settings.
type Page struct {
	slug   string
	title  string
	schema []Component
}

// NewPage returns a page with this slug, which is also its title until
// [Page.WithTitle] sets one.
func NewPage(slug string) *Page {
	return &Page{slug: slug, title: slug}
}

// WithTitle sets the title shown at the top of the page and in the panel's
// navigation.
func (p *Page) WithTitle(title string) *Page {
	p.title = title

	return p
}

// WithSchema sets the components that make up the page's content.
func (p *Page) WithSchema(components ...Component) *Page {
	p.schema = slices.Clone(components)

	return p
}

// pageProps is the page prop of a panel page.
type pageProps struct {
	Title      string `json:"title"`
	MethodsURL string `json:"methodsUrl"`
	Schema     []Node `json:"schema"`
}

func (p *Page) props(ctx context.Context, url string) (pageProps, error) {
	ctx = withMemo(ctx)

	resolved, err := resolveTree(p.schema, nil, resolveMode{live: true, ctx: ctx, state: FormState{}})
	if err != nil {
		return pageProps{}, err
	}

	schema, err := resolved.renderRoots(ctx, FormState{})

	return pageProps{Title: p.title, MethodsURL: methodsURL(url), Schema: schema}, err
}

func methodsURL(pageURL string) string {
	return pageURL + "/methods"
}

// methodResponse is what a component's method sends back, as
// `MethodResponse` in `ui/core/contract.ts` types it.
type methodResponse struct {
	Result    any               `json:"result"`
	State     FormState         `json:"state,omitempty"`
	Errors    map[string]string `json:"errors,omitempty"`
	Submitted *submittedForm    `json:"submitted,omitempty"`
	Schema    []Node            `json:"schema,omitempty"`
	Nodes     map[string]Node   `json:"nodes,omitempty"`
}

// submittedForm is a form after a submit succeeded: its values and
// components as they load again.
type submittedForm struct {
	State  map[string]any `json:"state"`
	Schema []Node         `json:"schema"`
}

// call runs a component's method for request and returns the response. A
// component in a form runs with the values the browser sent for it, as
// [Form.call] describes. Outside a form, it has no values, and only returns
// its Result. ok is false when the page has no such component or method, or
// the component is hidden.
func (p *Page) call(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	ctx = withMemo(ctx)

	resolved, err := resolveTree(p.schema, nil, resolveMode{live: true, ctx: ctx, state: FormState{}})
	if err != nil {
		return response, true, err
	}

	for index := range resolved.entries {
		entry := &resolved.entries[index]

		if form := entry.form(); form != nil && entry.key != "" &&
			(request.Component == entry.key || strings.HasPrefix(request.Component, entry.key+".")) {
			// A form inside a hidden component can't be used, and one inside a
			// disabled component is disabled.
			hidden, disabled, err := resolved.hiddenDisabled(index, ctx, FormState{})
			if err != nil || hidden {
				return response, err != nil, err
			}

			return form.call(disabledAround(ctx, disabled), entry.key, request)
		}
	}

	index := resolved.indexOf(request.Component)
	if index < 0 {
		return response, false, nil
	}

	method, ok := resolved.entries[index].methods()[request.Method]
	if !ok {
		return response, false, nil
	}

	hidden, disabled, err := resolved.hiddenDisabled(index, ctx, FormState{})
	if err != nil || hidden {
		return response, err != nil, err
	}

	if disabled && method.writes {
		return response, true, web.Errorf(http.StatusForbidden, "This component is disabled.")
	}

	here, err := resolved.contextFor(index, ctx, FormState{})
	if err != nil {
		return response, true, err
	}

	response.Result, err = method.call(here, request.Arguments)

	return response, true, err
}

// rendering is what a request renders again of a form. Everything in the
// request that changes the form asks for the whole form, or only some keys,
// and the requests combine: one that asks for the whole form wins, and
// otherwise the keys add up.
type rendering struct {
	any  bool
	form bool
	keys []string
}

// add asks for keys to render again, or the whole form for nil.
func (r *rendering) add(keys []string) {
	r.any = true

	if keys == nil {
		r.form = true

		return
	}

	for _, key := range keys {
		if !slices.Contains(r.keys, key) {
			r.keys = append(r.keys, key)
		}
	}
}
