package filamentlaravel

import (
	"context"
	"slices"
	"strings"
)

// Page is a page of a panel, served at the panel's path followed by its slug,
// such as /admin/settings.
type Page struct {
	slug   string
	title  string
	schema []Component
}

// NewPage returns a page with this slug, which is also its title until
// [Page.Title] sets one.
func NewPage(slug string) *Page {
	return &Page{slug: slug, title: slug}
}

// Title sets the title shown at the top of the page and in the panel's
// navigation.
func (p *Page) Title(title string) *Page {
	p.title = title

	return p
}

// Schema sets the components that make up the page's content.
func (p *Page) Schema(components ...Component) *Page {
	p.schema = slices.Clone(components)

	return p
}

type pageProps struct {
	Title      string     `json:"title"`
	MethodsURL string     `json:"methodsUrl"`
	Schema     []wireNode `json:"schema"`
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
	Result    any                 `json:"result"`
	State     FormState           `json:"state,omitempty"`
	Errors    map[string]string   `json:"errors,omitempty"`
	Submitted *submittedForm      `json:"submitted,omitempty"`
	Schema    []wireNode          `json:"schema,omitzero"`
	Nodes     map[string]wireNode `json:"nodes,omitempty"`
}

// submittedForm is a form after a submit succeeded: its values and
// components as they load again.
type submittedForm struct {
	State  map[string]any `json:"state"`
	Schema []wireNode     `json:"schema"`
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
			// A form inside a hidden component can't be used, and one inside
			// a disabled component is disabled: it can't send changes or
			// submit, which would pass its handler none of its fields.
			// The form's own methods, afterStateUpdated and submit, write.
			_, own := entry.methods()[request.Method]

			usable, disabled, err := resolved.usable(ctx, index, FormState{}, own && request.Component == entry.key)
			if !usable {
				return response, err != nil, err
			}

			return form.call(at(ctx, where{disabled: disabled, locked: disabled}, nil), entry.key, request)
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

	if usable, _, err := resolved.usable(ctx, index, FormState{}, method.writes); !usable {
		return response, err != nil, err
	}

	called := resolved.contextFor(ctx, index, FormState{})
	if method.writes {
		called = called.writing()
	}
	response.Result, err = method.call(called, request.Arguments)
	if err == nil {
		called.publishBindings()
	}

	return response, true, err
}
