package pages

import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

type TemplateActivity struct{}

var _ filament.TimelineSource = TemplateActivity{}

func (TemplateActivity) Key() string { return "creation" }

func (TemplateActivity) Type() string { return "text" }

func (TemplateActivity) Methods() map[string]filament.Method { return nil }

func (TemplateActivity) Page(ctx *filament.Context, cursor, focus *string) (*filament.TimelinePage, error) {
	user := models.CurrentUser(ctx)
	template, err := ctx.Subject[models.ProjectTemplate]()
	if err != nil || template == nil || template.CreatedAt.IsZero() || user == nil || !user.HasVerifiedEmail() {
		return nil, err
	}

	return &filament.TimelinePage{Entries: []filament.TimelineEntry{{
		ID: "created", OccurredAt: template.CreatedAt.UTC().Format("2006-01-02T15:04:05.000000Z"),
		Data: map[string]any{"text": "Project template created."},
	}}}, nil
}
