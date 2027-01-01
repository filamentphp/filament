package filament_test

import (
	"errors"
	"fmt"
	"html"
	"path"
	"strings"
	"time"

	"go.laravel.com/date"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func textEntriesConformancePage() *filament.Page {
	state := func(ctx *filament.Context) string { return fmt.Sprint(ctx.EntryState()) }

	return filament.NewPage("text-entries").Content(filament.NewSchema(
		infolists.NewTextEntry("published_at").Key("date").Date(),
		infolists.NewTextEntry("published_at").Key("dateTime").DateTime().DateTimeFormat("2006-01-02 15:04").Timezone("America/New_York"),
		infolists.NewTextEntry("total").Numeric().NumericDecimalPlaces(2).Color(filament.ColorSuccess).URL("/totals"),
		infolists.NewTextEntry("total").Key("separators").
			Numeric().NumericDecimalPlaces(2).NumericDecimalSeparator(",").NumericThousandsSeparator("."),
		infolists.NewTextEntry("price").Money("eur").MoneyDivideBy(100),
		infolists.NewTextEntry("bio").Limit(10).Prefix("By ").Suffix("!"),
		infolists.NewTextEntry("bio").Key("words").Words(3).WordsEnd(" (more)"),
		infolists.NewTextEntry("status").
			FormatStateUsing(func(_ *filament.Context, state any) (string, error) {
				text := fmt.Sprint(state)

				return strings.ToUpper(text[:1]) + text[1:], nil
			}).
			Copyable(true).CopyableState(func(ctx *filament.Context) (string, error) { return "#" + state(ctx), nil }),
		infolists.NewTextEntry("tags").Separator(",").Badge(true).Color(func(ctx *filament.Context) (filament.Color, error) {
			if state(ctx) == "red" {
				return filament.ColorDanger, nil
			}

			return filament.ColorGray, nil
		}),
		infolists.NewTextEntry("authors").ListWithLineBreaks(true).LimitList(2).
			URL(func(ctx *filament.Context) (string, error) { return "/authors/" + strings.ToLower(state(ctx)), nil }),
		infolists.NewTextEntry("authors").Key("expandable").Bulleted(true).LimitList(3).ExpandableLimitedList(true),
		infolists.NewTextEntry("authors").Key("inline"),
		infolists.NewTextEntry("notes").Markdown(true),
		infolists.NewTextEntry("status").Key("styled").Color(filament.ColorPrimary).Icon("heroicon-o-check").
			IconColor(filament.ColorSuccess).IconPosition(filament.IconPositionAfter).Size(filament.TextSizeLarge).Weight(filament.FontWeightBold).
			FontFamily(filament.FontFamilyMono).LineClamp(2).Wrap(false).
			Copyable(true).CopyMessage("Done"),
		infolists.NewTextEntry("none").State([]any{}).Placeholder("None"),
		infolists.NewTextEntry("orders_count").Counts("orders"),
		infolists.NewTextEntry("subtotal").Sum("orders", "total").Money("USD"),
		infolists.NewTextEntry("average").Avg("orders", "total"),
		infolists.NewTextEntry("lowest").Min("orders", "total"),
		infolists.NewTextEntry("highest").Max("orders", "total"),
		infolists.NewTextEntry("returns_count").Counts("returns").Default(42),
		infolists.NewTextEntry("refunds").Sum("returns", "total").Placeholder("None"),
		infolists.NewTextEntry("invoices_count").Counts("invoices").Placeholder("Not loaded"),
		infolists.NewTextEntry("status").Key("rich").Limit(1).Copyable(true).
			FormatStateUsing(func(_ *filament.Context, state any) (filament.HTMLString, error) {
				return filament.HTMLString("<strong>" + html.EscapeString(fmt.Sprint(state)) + "</strong>"), nil
			}),
		infolists.NewTextEntry("published_at").Key("zoned").Timezone("America/New_York").
			Time().TimeFormat("15:04").DateTimeTooltip().DateTimeTooltipFormat("2006-01-02 15:04"),
	).Subject(filament.NewMapSubject(map[string]any{
		"published_at": "2026-03-04 05:06:07", "price": 123456, "total": 1234.5, "status": "draft",
		"bio": "The quick brown fox jumps over the lazy dog", "tags": "red,green", "notes": "**Bold**",
		"authors": []any{"Ada", "Grace", "Hedy", "Joan"},
		"orders":  []map[string]any{{"total": 0}, {"total": -2}, {"total": "12.50"}, {"total": nil}},
		"returns": []map[string]any{},
	})))
}

func dateEntriesConformancePage() *filament.Page {
	return filament.NewPage("date-entries").Content(filament.NewSchema(
		infolists.NewTextEntry("at").Key("date").Timezone("America/New_York").
			Date().DateTimeTooltip().DateTimeTooltipFormat("January 2006 15:04"),
		infolists.NewTextEntry("at").Key("time").Timezone("America/New_York").
			Time().DateTooltip().DateTooltipFormat("Monday 2 January 2006"),
		infolists.NewTextEntry("at").Key("combined").Timezone("America/New_York").
			DateTime().DateTimeFormat("2 January 2006 15:04").TimeTooltip().TimeTooltipFormat("15:04"),
		infolists.NewTextEntry("earlier").State(func(ctx *filament.Context) (any, error) {
			return date.Now(ctx).UTC().Add(-49 * time.Hour), nil
		}).Since().SinceTooltip(),
	).Subject(filament.NewMapSubject(map[string]any{"at": "2026-03-01T01:30:45Z"})))
}

func iconEntriesConformancePage() *filament.Page {
	tracked := filament.State("tracking").IsFilled()
	unused := func(*filament.Context) (string, error) { panic("empty entry callback") }

	return filament.NewPage("icon-entries").Content(filament.NewSchema(
		infolists.NewIconEntry("approved").Boolean(true).Default(true),
		infolists.NewIconEntry("archived").Placeholder("Unknown").EmptyTooltip("Not checked").URL("/check").
			Icon(unused).Tooltip(unused).
			Boolean(func(*filament.Context) (bool, error) { panic("empty boolean") }).
			Color(func(*filament.Context) (filament.Color, error) { panic("empty color") }).
			Size(func(*filament.Context) (filament.IconSize, error) { panic("empty size") }),
		infolists.NewIconEntry("published").State([]any{nil, " "}).Default(false).FalseIcon(filament.HeroiconClock).FalseColor(filament.ColorWarning),
		infolists.NewIconEntry("status").State(shipped).Size(filament.IconSizeExtraLarge),
		infolists.NewIconEntry("stages").State([]string{"sent", "pending"}).
			Icon(func(ctx *filament.Context) (string, error) {
				if ctx.EntryState() == "sent" {
					return filament.HeroiconTruck, nil
				}

				return filament.HeroiconClock, nil
			}).
			Color(func(ctx *filament.Context) (filament.Color, error) {
				if ctx.EntryState() == "sent" {
					return filament.ColorSuccess, nil
				}

				return filament.ColorWarning, nil
			}).
			Size(func(ctx *filament.Context) (filament.IconSize, error) {
				if ctx.EntryState() == "sent" {
					return filament.IconSizeLarge, nil
				}

				return filament.IconSizeSmall, nil
			}).
			Tooltip(func(ctx *filament.Context) (string, error) {
				state := ctx.EntryState().(string)

				return strings.ToUpper(state[:1]) + state[1:], nil
			}).
			URL(func(ctx *filament.Context) (string, error) { return "/orders/" + ctx.EntryState().(string), nil }),
		forms.NewForm("preview").Schema(filament.NewSchema(
			forms.NewTextInput("tracking"),
			infolists.NewIconEntry("tracking").TrueIcon(filament.When(tracked, filament.HeroiconTruck, filament.HeroiconClock)).
				WithoutFalseIcon().TrueColor(filament.ColorInfo).FalseColor(filament.ColorWarning).Boolean(tracked).
				Size(filament.When(tracked, filament.IconSizeExtraSmall, filament.IconSizeTwoExtraLarge)),
			infolists.NewIconEntry("checks").State(filament.When(tracked, "sent", "")).Default([]any{true, nil, false}).
				TrueIcon(filament.HeroiconCheckBadge).TrueColor(filament.ColorInfo).WithoutFalseIcon().Wrap(false).ListWithLineBreaks(true),
		).FromState(true)),
	).Subject(filament.NewMapSubject(map[string]any{"approved": false})))
}

func colorEntriesConformancePage() *filament.Page {
	copyColor := func(ctx *filament.Context) (string, error) { return "Color: " + ctx.EntryState().(string), nil }

	return filament.NewPage("color-entries").Content(filament.NewSchema(
		infolists.NewColorEntry("brand_color").Copyable(true).CopyMessage(" "),
		infolists.NewColorEntry("background").Placeholder("Not set").EmptyTooltip("No theme").
			Tooltip(func(*filament.Context) (string, error) { panic("empty entry tooltip") }).
			Copyable(func(*filament.Context) (bool, error) { panic("empty entry copyable") }),
		infolists.NewColorEntry("overlay").State([]any{}).Separator(",").Default("rgba(10, 20, 30, 0.5)").AlignEnd(),
		infolists.NewColorEntry("gaps").State([]any{nil, " "}).Copyable(true).CopyableState(copyColor),
		infolists.NewColorEntry("palette").State("#fff||hsl(210 50% 40%)").Separator("|").Wrap(false).URL("/theme").
			Tooltip(func(ctx *filament.Context) (string, error) {
				switch ctx.EntryState() {
				case "#fff":
					return "Light", nil
				case "":
					return "Unset", nil
				}

				return "Dark", nil
			}).
			Copyable(func(ctx *filament.Context) (bool, error) { return ctx.EntryState() == "hsl(210 50% 40%)", nil }).
			CopyableState(copyColor).
			CopyMessage("Accent copied"),
		forms.NewForm("preview").Schema(filament.NewSchema(
			forms.NewTextInput("accent"),
			infolists.NewColorEntry("accent").Default("rgb(4, 5, 6)").Copyable(filament.State("accent").IsFilled()).
				CopyableState(func(*filament.Context) (string, error) { panic("removed copy state") }).WithoutCopyableState(),
			infolists.NewColorEntry("accent").Default("#abc").Copyable(true).CopyableState(copyColor),
			infolists.NewColorEntry("accent").Placeholder("Not set").Copyable(true).CopyableState(copyColor),
			infolists.NewColorEntry("accent").Default("#123").Tooltip(copyColor),
			infolists.NewColorEntry("accent").Default("#456").Copyable(func(ctx *filament.Context) (bool, error) {
				return ctx.EntryState() == "#456", nil
			}),
		).FromState(true)),
	).Subject(filament.NewMapSubject(map[string]any{"brand_color": "#123abc"})))
}

func imageEntriesConformancePage() *filament.Page {
	team := []string{"https://example.com/ada.jpg", "https://example.com/ben.jpg", "https://example.com/cy.jpg", "https://example.com/di.jpg"}
	person := func(ctx *filament.Context) string {
		return strings.TrimSuffix(path.Base(ctx.EntryState().(string)), ".jpg")
	}

	return filament.NewPage("image-entries").Content(filament.NewSchema(
		infolists.NewImageEntry("photo").Alt("Our office").ImageHeight(64).Square(true).
			Tooltip("London").URL("/offices/london").OpenURLInNewTab(true),
		infolists.NewImageEntry("team").
			Circular(true).
			Stacked(true).
			Limit(2).
			LimitedRemainingText(true).
			LimitedRemainingTextTooltip(func(ctx *filament.Context) (string, error) {
				return fmt.Sprintf("%d people", len(ctx.EntryState().([]string))), nil
			}).
			Alt(func(ctx *filament.Context) (string, error) { return person(ctx), nil }).
			ExtraImgAttributes(map[string]string{"loading": "lazy"}).
			MergeExtraImgAttributes(func(ctx *filament.Context) (map[string]string, error) {
				return map[string]string{"data-person": person(ctx)}, nil
			}).
			DefaultImageURL(func(*filament.Context) (string, error) { panic("unexpected default image callback") }),
		infolists.NewImageEntry("logo").DefaultImageURL("/images/default-logo.svg").Alt("Default logo").ImageWidth("6rem"),
		infolists.NewImageEntry("banner").Placeholder("No banner").EmptyTooltip("Upload a banner").URL("/banners").Wrap(false),
	).Subject(filament.NewMapSubject(map[string]any{"photo": "https://example.com/office.jpg", "team": team, "logo": nil})))
}

func keyValueEntriesConformancePage() *filament.Page {
	return filament.NewPage("key-value-entries").Content(filament.NewSchema(
		infolists.NewKeyValueEntry("meta"),
		infolists.NewKeyValueEntry("settings").KeyLabel("Property").
			ValueLabel(func(ctx *filament.Context) (string, error) {
				rows, _ := ctx.EntryState().([]any)

				return fmt.Sprintf("%d settings", len(rows)), nil
			}).
			InlineLabel(true).URL("/settings").Tooltip("All settings"),
		infolists.NewKeyValueEntry("missing").Default(map[string]any{"fallback": "yes"}),
		infolists.NewKeyValueEntry("empty").Placeholder("Nothing").EmptyTooltip("None yet"),
		infolists.NewKeyValueEntry("meta").Key("override").
			State(func(*filament.Context) (any, error) { return map[string]string{"b": "B", "a": "A"}, nil }).
			AlignEnd(),
	).Subject(filament.NewMapSubject(map[string]any{
		"meta": map[string]any{"1": "one", "archived": false, "nested": map[string]any{"mode": "dark/light", "sizes": []any{1.0, 2.5}}, "notes": nil, "zero": 0},
		"settings": []any{
			map[string]any{"key": "2", "value": "two"},
			map[string]any{"key": 1, "value": "one"},
		},
		"empty": map[string]any{},
	})))
}

func repeatableEntriesConformancePage() *filament.Page {
	return filament.NewPage("repeatable-entries").Content(filament.NewSchema(
		infolists.NewRepeatableEntry("account.teams").Grid(2).Columns(2).AboveLabel("Our teams").Schema([]filament.Component{
			infolists.NewTextEntry("name"),
			infolists.NewRepeatableEntry("members").Contained(false).Placeholder("Nobody").Schema([]filament.Component{
				infolists.NewTextEntry("name"),
			}),
		}),
		forms.NewForm("edit").FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"teams": []map[string]any{{"name": "Marketing"}}}, nil
		}).Schema(filament.NewSchema(
			forms.NewRepeater("teams").DefaultItems(0).Label(filament.When(filament.State("teams").IsFilled(), "Teams", "Groups")).
				PartiallyRenderAfterStateUpdated(true).Table([]schemas.TableColumn{schemas.NewTableColumn("Team").MarkAsRequired(true)}).
				Schema([]filament.Component{forms.NewTextInput("name").Required(true)}),
			infolists.NewRepeatableEntry("teams").Table([]schemas.TableColumn{schemas.NewTableColumn("Team")}).
				Placeholder("Empty").Schema([]filament.Component{infolists.NewTextEntry("name")}),
		).FromState(true)),
		forms.NewForm("conditional").Schema(filament.NewSchema(
			forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
			schemas.NewSection("Directory").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				items, _ := ctx.Get("teams").(filament.Items)
				if len(items) == 0 {
					return []filament.Component{schemas.NewText("Empty")}, nil
				}

				return []filament.Component{infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewTextEntry("name")})}, nil
			}),
		).FromState(true)),
		forms.NewForm("mixed").Schema([]filament.Component{
			forms.NewTextInput("owner").Disabled(true).Label(func(*filament.Context) (string, error) { return "Owner", nil }),
			forms.NewRepeater("contacts").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name").Default("New")}),
			forms.NewRepeater("codes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("code").Default(func(*filament.Context) (string, error) { return "Generated", nil })}),
			forms.NewRepeater("records").DefaultItems(0).RecordIdentity(true),
			forms.NewRepeater("approvals").DefaultItems(0).Deletable(func(*filament.Context) (bool, error) { return true, nil }),
			forms.NewRepeater("steps").DefaultItems(0).Reorderable(func(*filament.Context) (bool, error) { return true, nil }),
		}),
		forms.NewForm("pinned").FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"contacts": []map[string]any{{"name": "Ada"}}}, nil
		}).Schema(filament.NewSchema(
			forms.NewRepeater("contacts").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("name")}),
			forms.NewRepeater("teams").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("title")}),
			infolists.NewRepeatableEntry("teams").Schema([]filament.Component{infolists.NewTextEntry("/contacts.0.name")}),
		).FromState(true)),
	).Subject(filament.NewMapSubject(map[string]any{
		"account": map[string]any{"teams": []map[string]any{
			{"name": "Design", "private": "secret", "members": []map[string]any{{"name": "Ada"}, {"name": "Grace"}}},
			{"name": "Sales", "members": []map[string]any{}},
		}},
	})))
}

func entriesConformancePage() *filament.Page {
	return filament.NewPage("entries").Content(filament.NewSchema(
		infolists.NewTextEntry("customer.contacts.0.display_name").Key("customer").
			Default(func(*filament.Context) (any, error) { return nil, errors.New("unused default evaluated") }).
			InlineLabel(true).Alignment(filament.AlignmentEnd).
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Customer: %v", ctx.EntryState()), nil }).
			URL("/customers/42").OpenURLInNewTab(true).
			BelowLabel("Primary contact"),
		infolists.NewTextEntry("count").State(0).Default(9).Placeholder("Unknown").HiddenLabel(true),
		infolists.NewTextEntry("enabled").State(false).Default(true),
		infolists.NewTextEntry("plan").State(nil).Default("Standard").
			Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Plan: %v", ctx.EntryState()), nil }),
		infolists.NewTextEntry("missing").Placeholder("Not provided"),
		infolists.NewTextEntry("secret").Key("secret").Hidden(true).
			State(func(*filament.Context) (any, error) { return nil, errors.New("hidden state evaluated") }).
			AfterContent(func(*filament.Context) (string, error) {
				return "", errors.New("hidden slot evaluated")
			}),
		newScore("rating").State(4).Maximum(5),
		infolists.NewTextEntry("boundary").State(9007199254740991),
		infolists.NewTextEntry("identifier").State(9007199254740993),
		infolists.NewTextEntry("negative").Default(-9007199254740993),
		recordingConformanceFormWithFill("edit", map[string]any{"city": "Bath"},
			forms.NewTextInput("city"),
			infolists.NewTextEntry("summary").
				State(func(ctx *filament.Context) (any, error) { return "City: " + ctx.String("city"), nil }).
				Label(filament.When(filament.State("city").Is("York"), "Office", "Location")),
			infolists.NewTextEntry("authors").State([]string{"Ada", "Grace"}).
				Bulleted(filament.State("city").Is("York")).LimitList(1).ExpandableLimitedList(true),
			schemas.NewSection("Preview").Schema(filament.NewSchema(
				infolists.NewTextEntry("city"),
				infolists.NewTextEntry("city").Default("Unknown"),
				infolists.NewTextEntry("city").State("Original"),
				infolists.NewTextEntry("summary").Placeholder("Missing"),
				infolists.NewTextEntry("delivery").
					State(filament.When(filament.State("city").Is("York"), "Local", "")).
					Default(filament.When(filament.State("city").Is("Bath"), "Courier", "Standard")),
			).FromState(true)),
		),
		schemas.NewSection("Account").Key("account").StatePath("account").Schema(filament.NewSchema(
			schemas.NewSection("Contacts").StatePath("contacts.0").Schema(filament.NewSchema(
				infolists.NewTextEntry("name").ColumnSpanFull(),
				infolists.NewTextEntry("region").Default("Local").
					Tooltip(func(ctx *filament.Context) (string, error) { return fmt.Sprintf("Region: %v", ctx.EntryState()), nil }),
				infolists.NewTextEntry("name").State("Override").InlineLabel(false),
				infolists.NewTextEntry("name").State("   ").Placeholder("Unknown"),
				newScore("rating").State(4).Maximum(5),
				infolists.NewTextEntry("secret").Hidden(func(*filament.Context) (bool, error) { return true, nil }).
					State(func(*filament.Context) (any, error) { return nil, errors.New("hidden state evaluated") }),
			).Columns(filament.Columns{"md": 2}).Dense(true)),
		).InlineLabel(true)),
		infolists.NewTextEntry("name"),
		infolists.NewTextEntry("account.contacts.00.name"),
		infolists.NewTextEntry("missing").State("").Default("  ").Placeholder("Unknown"),
		infolists.NewTextEntry("code").State("0").Default("other"),
		schemas.NewSection("Breakdown").StatePath("summary").Schema(filament.NewSchema(
			infolists.NewTextEntry("total").Tooltip(func(ctx *filament.Context) (string, error) {
				breakdown, err := ctx.Subject[map[string]any]()
				if err != nil || breakdown == nil {
					return "", err
				}
				parent, err := ctx.ParentSubject[map[string]any]()
				if err != nil || parent == nil {
					return "", err
				}

				return fmt.Sprintf("%v: %v", (*parent)["name"], (*breakdown)["total"]), nil
			}),
		).Subject(filament.NewMapSubject(map[string]any{"total": 42}))),
	).Subject(filament.NewMapSubject(map[string]any{
		"customer": map[string]any{
			"contacts": []any{map[string]any{"display_name": "Ada"}},
			"secret":   "not for the browser",
		},
		"plan": "Private",
		"account": map[string]any{
			"contacts": []any{map[string]any{"name": "Ada", "region": "  ", "secret": "Private"}},
		},
		"name":   "Root",
		"secret": "Private",
	})))
}
