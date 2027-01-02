package tables

import (
	"encoding/json"
	"slices"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/model"
)

// SelectColumn edits a value in a table row by choosing one of its options.
// The state its hooks receive is the chosen option's [forms.SelectOption.Key],
// the related record's key with a relationship, or nil when nothing is chosen.
type SelectColumn struct {
	filament.EditableColumnBase[*SelectColumn, any]
	selectField     *forms.Select
	rememberOptions filament.Prop[bool]
}

var _ filament.Column = (*SelectColumn)(nil)

// selectColumnProps are the props of the select a cell shows, leaving out
// its field wrapper.
var selectColumnProps = []string{"placeholder", "native", "loadingPlaceholder", "searchable", "searchesServer", "searchesPages", "options", "optionLabels", "searchDebounce", "optionsLimit", "searchLabels", "searchValues", "wrapOptionLabels", "selectablePlaceholder", "noOptionsMessage", "noSearchResultsMessage", "searchPrompt", "searchingMessage"}

// NewSelectColumn binds a select to a named attribute.
func NewSelectColumn(name string) *SelectColumn {
	column := &SelectColumn{rememberOptions: filament.NewProp[bool](true)}
	column.EditableColumnBase = filament.NewEditableColumnBase[any](column, "select-column", name, func(name string) *forms.Select {
		// A cell holds one value, so a belongs_to_many relationship fails the select's own check.
		column.selectField = forms.NewSelect(name).Multiple(false)

		return column.selectField
	})
	fields.EditableCellField(column, selectColumnProps, []string{"optionsPage", "search"})

	return column
}

// NewSelectColumnFromAttribute keeps the case's access checks, label,
// sorting, rules and options. The cell reads the fields the attribute
// [filament.Attribute.DependsOn] from the record, so its options callback
// can read them with ctx.Get. [SelectColumn.Options] replaces the
// attribute's options.
func NewSelectColumnFromAttribute(attributeCase filament.HasAttribute) *SelectColumn {
	column := filament.FromAttribute(attributeCase, NewSelectColumn)
	switch options := fields.AttributeOptions(attributeCase.Attribute()).(type) {
	case []forms.SelectOption:
		column.selectField.Options(options)
	case func(*filament.Context) ([]forms.SelectOption, error):
		column.selectField.Options(column.remembered(options))
	case filament.Expression[[]forms.SelectOption]:
		column.selectField.Options(options)
	}

	return column
}

// Options sets the options, as [forms.Select.Options] does, without
// expressions. Filament loads a callback's options, or a search callback's
// starting options, once for the whole column, unless
// [SelectColumn.RememberOptions] is false.
func (c *SelectColumn) Options[V []forms.SelectOption | [][2]string | func(ctx *filament.Context) ([]forms.SelectOption, error) | func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) | func(ctx *filament.Context, search *string, page, perPage int) (forms.SelectOptionPage, error)](options V) *SelectColumn {
	switch options := any(options).(type) {
	case []forms.SelectOption:
		c.selectField.Options(options)
	case [][2]string:
		c.selectField.Options(options)
	case func(*filament.Context) ([]forms.SelectOption, error):
		c.selectField.Options(c.remembered(options))
	case func(*filament.Context, *string) ([]forms.SelectOption, error):
		// Only the starting options, without a search, load once.
		starting := c.remembered(func(ctx *filament.Context) ([]forms.SelectOption, error) { return options(ctx, nil) })
		c.selectField.Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
			if search == nil {
				return starting(ctx)
			}

			return options(ctx, search)
		})
	case func(*filament.Context, *string, int, int) (forms.SelectOptionPage, error):
		c.selectField.Options(options)
	}

	return c
}

// remembered loads options once per request for each combination of the
// values of the fields the column's attribute depends on.
func (c *SelectColumn) remembered(options func(*filament.Context) ([]forms.SelectOption, error)) func(*filament.Context) ([]forms.SelectOption, error) {
	if options == nil {
		return nil
	}

	return func(ctx *filament.Context) ([]forms.SelectOption, error) {
		remember, err := c.rememberOptions.Resolve(ctx)
		if err != nil || !remember {
			if err != nil {
				return nil, err
			}

			return options(ctx)
		}
		dependencies := []any{}
		if attributeCase := c.AttributeCase(); attributeCase != nil {
			for _, name := range attributeCase.Attribute().Dependencies() {
				dependencies = append(dependencies, ctx.Get(name))
			}
		}
		values, err := json.Marshal(dependencies)
		if err != nil {
			return nil, err
		}
		loaded, err := fields.RememberInRequest(ctx, rememberedOptions{c, string(values)}, func() (any, error) {
			return options(ctx)
		})
		if err != nil {
			return nil, err
		}

		return slices.Clone(loaded.([]forms.SelectOption)), nil
	}
}

// batchLabels makes the select's label lookup label the chosen values of
// every cell on the page with the same dependencies at once, unless
// [SelectColumn.RememberOptions] is false.
func (c *SelectColumn) batchLabels() {
	fields.WrapLabelLookup(c.selectField, func(labels func(*filament.Context, []string) ([]forms.SelectOption, error)) func(*filament.Context, []string) ([]forms.SelectOption, error) {
		return func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
			remember, err := c.rememberOptions.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			dependencies := map[string]any{}
			if attributeCase := c.AttributeCase(); attributeCase != nil {
				// As the page notes them, the cell's own value isn't a dependency.
				for _, name := range attributeCase.Attribute().Dependencies() {
					if name != attributeCase.Attribute().Name() {
						dependencies[name] = ctx.Get(name)
					}
				}
			}
			encoded, err := json.Marshal(dependencies)
			if err != nil {
				return nil, err
			}
			key := fields.PageCells{Column: &c.EditableColumnBase, Dependencies: string(encoded)}
			kept, _ := fields.RecallInRequest(ctx, key)
			page, _ := kept.([]string)
			if !remember || !containsAll(page, values) {
				return labels(ctx, values)
			}
			loaded, err := fields.RememberInRequest(ctx, pageLabels{key}, func() (any, error) { return labels(ctx, slices.Clone(page)) })
			if err != nil {
				return nil, err
			}

			return slices.Clone(loaded.([]forms.SelectOption)), nil
		}
	})
}

// pageLabels keys the options that label a page's cells.
type pageLabels struct{ cells fields.PageCells }

func containsAll(page, values []string) bool {
	return len(page) > 0 && !slices.ContainsFunc(values, func(value string) bool { return !slices.Contains(page, value) })
}

type rememberedOptions struct {
	column       *SelectColumn
	dependencies string
}

// RememberOptions sets whether Filament loads an options callback once for
// the whole column, which it does unless this is false. Use false when the
// callback reads the row's record or the cell's own value.
func (c *SelectColumn) RememberOptions[V bool | func(ctx *filament.Context) (bool, error)](condition V) *SelectColumn {
	c.rememberOptions = filament.NewProp[bool](condition)

	return c
}

// Native sets whether the cell uses the browser's own select, which it does
// until this is false. A searchable cell always uses the JavaScript select.
func (c *SelectColumn) Native[V bool | func(ctx *filament.Context) (bool, error)](native V) *SelectColumn {
	c.selectField.Native(native)

	return c
}

// SearchableOptions sets whether the user can filter the options by typing.
// A list of columns searches those columns of an options relationship.
func (c *SelectColumn) SearchableOptions[V bool | []string | func(ctx *filament.Context) (bool, error)](searchable V) *SelectColumn {
	c.selectField.Searchable(searchable)

	return c
}

// GetOptionLabelsUsing labels the chosen values of remote options, as
// [forms.Select.GetOptionLabelsUsing] does. A value it doesn't label fails
// validation.
func (c *SelectColumn) GetOptionLabelsUsing(optionLabels func(ctx *filament.Context, values []string) ([]forms.SelectOption, error)) *SelectColumn {
	c.selectField.GetOptionLabelsUsing(optionLabels)
	c.batchLabels()

	return c
}

// WithoutOptionLabelsUsing removes the label callback.
func (c *SelectColumn) WithoutOptionLabelsUsing() *SelectColumn {
	c.selectField.WithoutOptionLabelsUsing()

	return c
}

// NoOptionsMessage sets the message shown when there are no options.
func (c *SelectColumn) NoOptionsMessage[V string | func(ctx *filament.Context) (string, error)](message V) *SelectColumn {
	c.selectField.NoOptionsMessage(message)

	return c
}

// NoOptionsSearchResultsMessage sets the message shown when no option
// matches the search.
func (c *SelectColumn) NoOptionsSearchResultsMessage[V string | func(ctx *filament.Context) (string, error)](message V) *SelectColumn {
	c.selectField.NoSearchResultsMessage(message)

	return c
}

// OptionsSearchPrompt sets the message shown before the user types in a
// select that searches the server.
func (c *SelectColumn) OptionsSearchPrompt[V string | func(ctx *filament.Context) (string, error)](message V) *SelectColumn {
	c.selectField.SearchPrompt(message)

	return c
}

// OptionsSearchingMessage sets the message shown while a search loads.
func (c *SelectColumn) OptionsSearchingMessage[V string | func(ctx *filament.Context) (string, error)](message V) *SelectColumn {
	c.selectField.SearchingMessage(message)

	return c
}

// OptionsSearchDebounce sets how long typing must pause before a server
// search runs, one second until you set it.
func (c *SelectColumn) OptionsSearchDebounce[V time.Duration | func(ctx *filament.Context) (time.Duration, error)](debounce V) *SelectColumn {
	c.selectField.SearchDebounce(debounce)

	return c
}

// SearchOptionLabels sets whether filtering matches option labels, which it
// does unless this is false.
func (c *SelectColumn) SearchOptionLabels[V bool | func(ctx *filament.Context) (bool, error)](searchLabels V) *SelectColumn {
	c.selectField.SearchLabels(searchLabels)

	return c
}

// SearchOptionValues sets whether filtering matches option values, which it
// doesn't until this is true.
func (c *SelectColumn) SearchOptionValues[V bool | func(ctx *filament.Context) (bool, error)](searchValues V) *SelectColumn {
	c.selectField.SearchValues(searchValues)

	return c
}

// ForceOptionsSearchCaseInsensitive sets whether relationship searches
// ignore case, which they do unless this is false.
func (c *SelectColumn) ForceOptionsSearchCaseInsensitive[V bool | func(ctx *filament.Context) (bool, error)](condition V) *SelectColumn {
	c.selectField.ForceSearchCaseInsensitive(condition)

	return c
}

// OptionsLimit sets the most matching options the JavaScript select shows,
// or the page size of paginated options, 50 until you set it.
func (c *SelectColumn) OptionsLimit[V int | func(ctx *filament.Context) (int, error)](limit V) *SelectColumn {
	c.selectField.OptionsLimit(limit)

	return c
}

// WrapOptionLabels sets whether long option labels wrap, which they do
// unless this is false and they're truncated instead.
func (c *SelectColumn) WrapOptionLabels[V bool | func(ctx *filament.Context) (bool, error)](wrap V) *SelectColumn {
	c.selectField.WrapOptionLabels(wrap)

	return c
}

// SelectablePlaceholder sets whether the user can return the select to
// nothing chosen, which they can unless this is false.
func (c *SelectColumn) SelectablePlaceholder[V bool | func(ctx *filament.Context) (bool, error)](selectable V) *SelectColumn {
	c.selectField.SelectablePlaceholder(selectable)

	return c
}

// Placeholder sets the text shown when nothing is chosen, "Select an option"
// until it's set. An empty text shows none.
func (c *SelectColumn) Placeholder[V string | func(ctx *filament.Context) (string, error)](placeholder V) *SelectColumn {
	c.selectField.Placeholder(placeholder)

	return c
}

// DisableOptionWhen disables each option when the callback returns true. The
// column rejects a disabled option on save. nil removes the callback.
func (c *SelectColumn) DisableOptionWhen(disable func(ctx *filament.Context, value, label string) (bool, error)) *SelectColumn {
	c.selectField.DisableOptionWhen(disable)

	return c
}

// OptionsRelationship takes the options from the row model's belongs_to
// relationship, with the title column as each label, as
// [forms.Select.Relationship] does. Users may choose any record in the
// relationship query unless [SelectColumn.AuthorizeOptionUsing] restricts
// them.
func (c *SelectColumn) OptionsRelationship[Parent, Related any, V string | func(*filament.Context) (string, error)](name string, title V) *SelectColumn {
	c.selectField.Relationship[Parent, Related](name, title)
	c.batchLabels()

	return c
}

// OptionsRelationshipWithoutTitle takes the options from a relationship,
// labelled by [SelectColumn.GetOptionLabelFromRecordUsing].
func (c *SelectColumn) OptionsRelationshipWithoutTitle[Parent, Related any](name string) *SelectColumn {
	c.selectField.RelationshipWithoutTitle[Parent, Related](name)
	c.batchLabels()

	return c
}

// OptionsRelationshipModifyQueryUsing filters or orders the related models.
// The search text is nil outside a search.
func (c *SelectColumn) OptionsRelationshipModifyQueryUsing[T any](modify func(ctx *filament.Context, query *model.Builder[T], search *string) *model.Builder[T]) *SelectColumn {
	c.selectField.RelationshipModifyQueryUsing(modify)

	return c
}

// AuthorizeOptionUsing checks each related record of an options
// relationship. Return an auth.Denial to omit the option.
func (c *SelectColumn) AuthorizeOptionUsing[T any](authorize func(ctx *filament.Context, record *T) error) *SelectColumn {
	c.selectField.AuthorizeOptionUsing(authorize)

	return c
}

// WithoutAuthorizeOptionUsing removes the AuthorizeOptionUsing restriction.
func (c *SelectColumn) WithoutAuthorizeOptionUsing() *SelectColumn {
	c.selectField.WithoutAuthorizeOptionUsing()

	return c
}

// GetOptionLabelFromRecordUsing labels each related record of an options
// relationship instead of its title column.
func (c *SelectColumn) GetOptionLabelFromRecordUsing[T any, V string | filament.HTMLString](label func(ctx *filament.Context, record *T) (V, error)) *SelectColumn {
	c.selectField.GetOptionLabelFromRecordUsing(label)

	return c
}

// WithoutGetOptionLabelFromRecordUsing restores the title column as the label.
func (c *SelectColumn) WithoutGetOptionLabelFromRecordUsing() *SelectColumn {
	c.selectField.WithoutGetOptionLabelFromRecordUsing()

	return c
}

// PreloadOptions shows the first page of a searchable options relationship
// as soon as the user opens the select.
func (c *SelectColumn) PreloadOptions[V bool | func(ctx *filament.Context) (bool, error)](condition V) *SelectColumn {
	c.selectField.Preload(condition)

	return c
}
