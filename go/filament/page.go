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
	Title  string `json:"title"`
	Schema []Node `json:"schema"`
}

func (p *Page) props(ctx context.Context, url string) (pageProps, error) {
	schema, err := renderAll(context.WithValue(ctx, pageURLKey{}, url), p.schema, FormState{})

	return pageProps{Title: p.title, Schema: schema}, err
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
