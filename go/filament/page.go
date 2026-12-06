package filament

import (
	"context"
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
	schema, err := renderAll(ctx, p.schema, FormState{}, "")

	return pageProps{Title: p.title, MethodsURL: methodsURL(url), Schema: schema}, err
}

func methodsURL(pageURL string) string {
	return pageURL + "/methods"
}

// callables returns the page's components that have methods, in definition
// order. A form is one, with its afterStateUpdated and submit.
func (p *Page) callables() []placement {
	var found []placement

	for _, placed := range place(p.schema, "", "", nil, "") {
		if _, methods := methodsOf(placed.component); len(methods) > 0 {
			found = append(found, placed)
		}
	}

	return found
}

// methodResponse is what a component's method sends back, as
// `MethodResponse` in `ui/core/contract.ts` types it.
type methodResponse struct {
	Result any               `json:"result"`
	State  FormState         `json:"state,omitempty"`
	Errors map[string]string `json:"errors,omitempty"`
	Saved  *savedForm        `json:"saved,omitempty"`
	Schema []Node            `json:"schema,omitempty"`
	Nodes  map[string]Node   `json:"nodes,omitempty"`
}

// savedForm is a form after a submission saved it: its values and
// components as they load again.
type savedForm struct {
	State  map[string]any `json:"state"`
	Schema []Node         `json:"schema"`
}

// call runs a component's method for request, with the values the browser
// sent for the form around it, if any, and returns the response.
//
// A component's own methods, such as a select's search, only read: they get
// the form's values, their changes to them are dropped, and the response
// holds only their result.
//
// A form's afterStateUpdated and submit send the user's changes: the hooks of
// the fields whose state paths are in request.Updated run in order, each
// seeing the values the ones before it set. Hooks of fields that are disabled
// or hidden, or that aren't in the form, are skipped. The response holds the
// State they changed, by state path. afterStateUpdated then renders the form
// again, as its Schema, or as Nodes by absolute key when every changed field
// renders partially. submit validates the values and returns Errors by state
// path, rendering the form when hooks ran, or runs the form's submit handler
// and returns Saved with the form's values and schema as they load again.
//
// ok is false when the page has no such component or method, or the
// component is a hidden field.
func (p *Page) call(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	callables := p.callables()

	index := slices.IndexFunc(callables, func(found placement) bool { return found.key == request.Component })
	if index < 0 {
		return response, false, nil
	}

	found := callables[index]

	_, methods := methodsOf(found.component)

	call, ok := methods[request.Method]
	if !ok {
		return response, false, nil
	}

	state := FormState{}
	if found.form != nil {
		if state, err = found.form.submittedState(ctx, request.State); err != nil {
			return response, true, err
		}
	}

	// A hidden field can't be used. Its change still reaches the server
	// through the form, whose runHooks skips its hook, as it does a disabled
	// one's.
	if field, isField := found.component.(field); isField {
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
	form, isForm := found.component.(*Form)
	if !isForm {
		response.Result, err = call.call(callbackContext, request.Arguments)

		return response, true, err
	}

	updated := request.Updated

	if err := form.runHooks(callbackContext, updated, request.Old); err != nil {
		return response, true, err
	}

	if response.State, err = form.changedState(ctx, state, callbackContext.State); err != nil {
		return response, true, err
	}

	if request.Method == submit {
		// Disabled fields keep their values whatever the hooks set.
		submitted, err := form.submittedState(ctx, form.flat(callbackContext.State))
		if err != nil {
			return response, true, err
		}

		if response.Errors, err = form.handleSubmit(ctx, submitted); err != nil {
			return response, true, err
		}

		if response.Errors == nil {
			saved, err := form.initialState(ctx)
			if err != nil {
				return response, true, err
			}

			schema, err := renderAll(ctx, form.schema, saved, found.key)
			if err != nil {
				return response, true, err
			}

			response.Saved = &savedForm{State: form.flat(saved), Schema: schema}

			return response, true, nil
		}
	}

	// Each changed field asks for its form, or only some keys, to render
	// again.
	var render rendering

	for _, path := range updated {
		for _, field := range form.fieldsAt(path) {
			keys := field.partialRender()
			for index, key := range keys {
				keys[index] = join(found.key, key)
			}

			render.add(keys)
		}
	}

	if !render.any {
		return response, true, nil
	}

	rendered := newContext(ctx, state).State
	for path, value := range response.State {
		rendered.Set(path, value)
	}

	if render.form {
		response.Schema, err = renderAll(ctx, form.schema, rendered, found.key)
	} else {
		response.Nodes, err = renderKeys(ctx, form.schema, render.keys, rendered, found.key)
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

// forms returns the forms in the page's schema, with their absolute keys.
func (p *Page) forms() []placement {
	var forms []placement

	for _, placed := range place(p.schema, "", "", nil, "") {
		if _, isForm := placed.component.(*Form); isForm {
			forms = append(forms, placed)
		}
	}

	return forms
}
