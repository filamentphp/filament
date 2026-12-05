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

// call runs the method of the component at address, with the values the
// browser sent for the form around it, if any. changes holds the values the
// method changed in that form. ok is false when the page has no such
// component or method.
func (p *Page) call(ctx context.Context, address, method string, arguments, input map[string]any) (result any, changes FormState, ok bool, err error) {
	for _, found := range p.callables() {
		if found.address != address {
			continue
		}

		call, ok := found.methods[method]
		if !ok {
			return nil, nil, false, nil
		}

		state := FormState{}
		if found.form != nil {
			if state, err = found.form.submittedState(ctx, input); err != nil {
				return nil, nil, true, err
			}
		}

		callbackContext := newContext(ctx, state)

		result, err := call.call(callbackContext, arguments)
		if err != nil || found.form == nil {
			return result, nil, true, err
		}

		changes, err = found.form.changedState(state, callbackContext.State)

		return result, changes, true, err
	}

	return nil, nil, false, nil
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
