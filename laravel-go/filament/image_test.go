package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestImageSettingsReplaceCallbacksAndRestoreDefaults(t *testing.T) {
	image := schemas.NewImage("old.png", "Old description").
		URL(func(*filament.Context) (string, error) { panic("replaced URL") }).URL("team.png").
		Alt(func(*filament.Context) (string, error) { panic("replaced alt") }).Alt("").
		ImageSize(func(*filament.Context) (int, error) { panic("replaced dimensions") }).
		WithoutImageWidth().WithoutImageHeight().
		Tooltip(func(*filament.Context) (string, error) { panic("removed tooltip") }).WithoutTooltip().
		Circular(func(*filament.Context) (bool, error) { panic("replaced circular") }).Circular(false).
		Alignment(func(*filament.Context) (filament.Alignment, error) { panic("replaced alignment") }).AlignStart()
	client := newPage(t, image)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props", map[string]any{
		"url": "team.png", "alt": "", "imageWidth": nil, "imageHeight": "8rem",
		"alignment": "start", "tooltip": nil, "circular": false,
	})
}

func TestImageDimensionsAcceptTypedCallbacksAndExpressions(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("title").Default("North"),
		schemas.NewImage("team.png", "Team").
			ImageWidth(func(ctx *filament.Context) (int, error) { return len(ctx.String("title")) * 10, nil }).
			ImageHeight(func(*filament.Context) (string, error) { return "auto", nil }),
		schemas.NewImage(filament.When(filament.State("title").IsFilled(), "team.png", "empty.png"),
			filament.When(filament.State("title").IsFilled(), "Team", "")).
			ImageWidth(filament.When(filament.State("title").IsFilled(), "100%", "auto")).
			ImageHeight(filament.When(filament.State("title").IsFilled(), 120, 48)).
			Alignment(filament.When(filament.State("title").IsFilled(), filament.AlignmentCenter, filament.AlignmentStart)).
			Tooltip(filament.When(filament.State("title").IsFilled(), "Office", "")).
			Circular(filament.State("title").IsFilled()),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.1.props.imageWidth", 50).
		AssertProp("page.schema.0.schema.1.props.imageHeight", "auto").
		AssertProp("page.schema.0.schema.2.props", map[string]any{
			"url": "team.png", "alt": "Team", "imageWidth": "100%", "imageHeight": 120,
			"alignment": "center", "tooltip": "Office", "circular": true,
		}).
		AssertProp("page.schema.0.schema.2.expressions.imageHeight.if.0.filled.state", "title").
		AssertProp("page.schema.0.schema.2.expressions.imageWidth.if.0.filled.state", "title")
}

func TestImageAllowsLocalRepeaterItemsOnlyWithoutCallbacks(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("offices").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("title"),
			schemas.NewImage("team.png", "Team").
				ImageSize(filament.When(filament.State("title").IsFilled(), 120, 48)),
		}),
	}))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.localItems.fields.offices.mode", "create").
		AssertProp("page.schema.0.props.localItems.schema.0.schema.0.schema.1.props.imageHeight", 48).
		AssertProp("page.schema.0.props.localItems.schema.0.schema.0.schema.1.expressions.imageWidth.if.0.filled.state", "offices.__fi__.title")

	for _, image := range []*schemas.Image{
		schemas.NewImage(func(*filament.Context) (string, error) { panic("URL callback") }, "Team"),
		schemas.NewImage("team.png", func(*filament.Context) (string, error) { panic("alt callback") }),
		schemas.NewImage("team.png", "Team").ImageWidth(func(*filament.Context) (int, error) { panic("width callback") }),
		schemas.NewImage("team.png", "Team").ImageHeight(func(*filament.Context) (string, error) { panic("height callback") }),
		schemas.NewImage("team.png", "Team").Tooltip(func(*filament.Context) (string, error) { panic("tooltip callback") }),
		schemas.NewImage("team.png", "Team").Circular(func(*filament.Context) (bool, error) { panic("circular callback") }),
		schemas.NewImage("team.png", "Team").Alignment(func(*filament.Context) (filament.Alignment, error) { panic("alignment callback") }),
	} {
		if image.LocalItemSupport().Component != nil {
			t.Fatal("an image with a callback allowed local item rendering")
		}
	}
}

func TestImageRejectsChildSchemas(t *testing.T) {
	defer func() {
		if recovered := recover(); recovered != "filament: image cannot contain a schema" {
			t.Fatalf("got panic %v, want leaf schema rejection", recovered)
		}
	}()
	image := schemas.NewImage("team.png", "Team").Schema([]filament.Component{schemas.NewText("Child")})
	if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{image}))); err != nil {
		t.Fatalf("got startup error %v, want leaf schema rejection", err)
	}
}
