package filament

import (
	"context"
	"maps"
	"slices"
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
	schema, err := renderAll(context.WithValue(ctx, pageURLKey{}, url), p.schema, FormState{})

	return pageProps{Title: p.title, MethodsURL: methodsURL(url), Schema: schema}, err
}

func methodsURL(pageURL string) string {
	return pageURL + "/methods"
}

// callable is a [Callable] component of the page, with its address and the
// form around it, if any.
type callable struct {
	address   string
	key       string
	form      *Form
	component Component
	methods   map[string]Method
}

// callables returns the page's [Callable] components in definition order.
func (p *Page) callables() []callable {
	var found []callable

	var collect func(components []Component, form *Form)
	collect = func(components []Component, form *Form) {
		for _, component := range components {
			if inner, isForm := component.(*Form); isForm {
				collect(inner.schema, inner)

				continue
			}

			if key, methods := methodsOf(component); len(methods) > 0 {
				address := key
				if form != nil {
					address = form.key + "." + key
				}

				found = append(found, callable{address: address, key: key, form: form, component: component, methods: methods})
			}

			if container, ok := component.(Container); ok {
				collect(container.Components(), form)
			}
		}
	}
	collect(p.schema, nil)

	return found
}

// methodResponse is what a component's method sends back, as
// `MethodResponse` in `ui/core/contract.ts` types it.
type methodResponse struct {
	Result any             `json:"result"`
	State  FormState       `json:"state,omitempty"`
	Schema []Node          `json:"schema,omitempty"`
	Nodes  map[string]Node `json:"nodes,omitempty"`
}

// call runs a component's method for request, with the values the browser
// sent for the form around it, if any, and returns the response.
//
// A component's own methods, such as a select's search, only read: they get
// the form's values, their changes to them are dropped, and the response
// holds only their result.
//
// afterStateUpdated sends the user's changes: the hooks of the fields in
// request.Updated run in order, each seeing the values the ones before it
// set, and the response holds the State they changed and the form rendered
// again, as its Schema, or as Nodes by key when every changed field renders
// partially. Hooks of fields that are disabled or hidden, or that aren't in
// the form, are skipped.
//
// ok is false when the page has no such component or method, or for a method
// other than afterStateUpdated of a hidden field.
func (p *Page) call(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	callables := p.callables()

	index := slices.IndexFunc(callables, func(found callable) bool { return found.address == request.Component })
	if index < 0 {
		return response, false, nil
	}

	found := callables[index]

	call, ok := found.methods[request.Method]
	if !ok {
		return response, false, nil
	}

	state := FormState{}
	if found.form != nil {
		if state, err = found.form.submittedState(ctx, request.State); err != nil {
			return response, true, err
		}
	}

	updatesState := request.Method == afterStateUpdated

	// A hidden field can't be used, but its change still reaches the server,
	// whose hook runHooks skips, as it does for a disabled one.
	if field, isField := found.component.(field); isField && !updatesState {
		resolved, err := field.resolve(ctx, state)
		if err != nil {
			return response, true, err
		}

		if resolved.hidden {
			return response, false, nil
		}
	}

	callbackContext := newContext(ctx, state)

	// Reading methods may run alongside the form's other requests, so their
	// changes to the state would conflict with the ones those requests make.
	if !updatesState || found.form == nil {
		response.Result, err = call.call(callbackContext, request.Arguments)

		return response, true, err
	}

	updated := request.Updated

	if err := found.form.runHooks(callbackContext, updated, request.Old); err != nil {
		return response, true, err
	}

	if response.State, err = found.form.changedState(ctx, state, callbackContext.State); err != nil {
		return response, true, err
	}

	// Each changed field asks for its form, or only some keys, to render
	// again.
	var render rendering

	for _, name := range updated {
		if field := found.form.field(name); field != nil {
			render.add(field.partialRender())
		}
	}

	if !render.any {
		return response, true, nil
	}

	rendered := maps.Clone(state)
	maps.Copy(rendered, response.State)

	if render.form {
		response.Schema, err = renderAll(ctx, found.form.schema, rendered)
	} else {
		response.Nodes, err = renderKeys(ctx, found.form.schema, render.keys, rendered)
	}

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

// forms returns the forms in the page's schema.
func (p *Page) forms() []*Form {
	var forms []*Form

	var collect func(components []Component)
	collect = func(components []Component) {
		for _, component := range components {
			switch component := component.(type) {
			case *Form:
				forms = append(forms, component)
			case Container:
				collect(component.Components())
			}
		}
	}
	collect(p.schema)

	return forms
}
