package filament

import (
	"context"
	"encoding/json"
	"errors"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
)

// Breadcrumb is one label in a page's trail. Leave URL empty for unlinked text.
type Breadcrumb struct {
	Label string
	URL   string
	html  bool
}

// NewBreadcrumb accepts a plain label or an HTMLString.
func NewBreadcrumb[V string | HTMLString](label V) Breadcrumb {
	_, html := any(label).(HTMLString)

	return Breadcrumb{Label: string(label), html: html}
}

// MarshalJSON preserves the plain text alternative for HTML labels.
func (b Breadcrumb) MarshalJSON() ([]byte, error) {
	var label any = b.Label
	if b.html {
		label = HTMLString(b.Label)
	}

	return json.Marshal(struct {
		Label any    `json:"label"`
		URL   string `json:"url,omitempty"`
	}{label, b.URL})
}

// Breadcrumb sets the page's own label, opting a standalone page into breadcrumbs.
func (p *Page) Breadcrumb(label string) *Page {
	p.breadcrumb = label

	return p
}

// Breadcrumbs replaces the entire trail. An empty slice hides it.
func (p *Page) Breadcrumbs[V []Breadcrumb | func(*Context) ([]Breadcrumb, error)](trail V) *Page {
	setting := NewProp[[]Breadcrumb](trail)
	setting.value = slices.Clone(setting.value)
	p.breadcrumbs = &setting

	return p
}

// WithoutBreadcrumbs hides the trail even on resource pages.
func (p *Page) WithoutBreadcrumbs() *Page { return p.Breadcrumbs([]Breadcrumb{}) }

func (p *Page) resolveBreadcrumbs(ctx context.Context, title, recordTitle string) ([]Breadcrumb, error) {
	if p.breadcrumbs != nil {
		return p.breadcrumbs.resolve(ctx, nil)
	}
	label := p.breadcrumb
	// A resource that manages its records on one page has no trail to it.
	if p.resource == nil || p.manageRecords {
		if label == "" {
			return nil, nil
		}

		return []Breadcrumb{{Label: label}}, nil
	}
	if label == "" {
		switch {
		case p.listRecords:
			label = localization.Get(ctx, "filament-panels::resources/pages/list-records.breadcrumb")
		case p.createRecord:
			label = localization.Get(ctx, "filament-panels::resources/pages/create-record.breadcrumb")
		case p.editRecord:
			label = localization.Get(ctx, "filament-panels::resources/pages/edit-record.breadcrumb")
		case p.viewRecord != nil:
			label = localization.Get(ctx, "filament-panels::resources/pages/view-record.breadcrumb")
		default:
			label = title
		}
	}
	resource := Breadcrumb{Label: p.resourceBreadcrumb}
	allowed, err := canAccessIndex(newContext(ctx, nil))
	if err != nil && !errors.Is(err, auth.ErrUnauthenticated) {
		return nil, err
	}
	if allowed {
		resource.URL, err = p.resource.URL().Absolute(false).Build(ctx)
		if err != nil {
			return nil, err
		}
	}

	if p.bindsRecord() && !p.editRecord && p.resource.recordTitleAttribute() != "" {
		return []Breadcrumb{resource, {Label: recordTitle}, {Label: label}}, nil
	}

	return []Breadcrumb{resource, {Label: label}}, nil
}
