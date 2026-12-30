package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

// Exporter declares the columns available to a resource's export actions.
type Exporter interface {
	Columns() []*ExportColumn
}

type exporterQuery[T any] interface {
	ModifyQuery(*Context, *model.Builder[T]) *model.Builder[T]
}

type (
	exporterFormats           interface{ Formats() []ExportFormat }
	exporterOptions           interface{ OptionsFormComponents() []Component }
	exporterFileDisk          interface{ FileDiskName() string }
	exporterFileName          interface{ FileName() string }
	exporterCSVDelimiter      interface{ CSVDelimiter() string }
	exporterNotificationTitle interface{ CompletedNotificationTitle() string }
	exporterNotificationBody  interface{ CompletedNotificationBody(int) string }
)

type exportSettings struct {
	exporter             Exporter
	bulk                 bool
	mapping, visibleOnly Prop[bool]
	columns              Prop[int]
	formats              *Prop[[]ExportFormat]
	disk, fileName       *Prop[string]
	modify               any
	fileRows
}

type exportOptionsKey struct{}

// ExportOptions returns validated options with Action.Options overrides. Numbers are json.Number.
func (c *Context) ExportOptions() map[string]any {
	options, _ := c.Value(exportOptionsKey{}).(map[string]any)
	return cloneValue(options).(map[string]any)
}

// NewExportAction exports the filtered records from a resource table.
func NewExportAction() *Action {
	return newExportAction("export", "filament-actions::export.label", false)
}

// NewExportBulkAction exports the selected records from a resource table.
func NewExportBulkAction() *Action {
	return newExportAction("exportSelected", "filament-actions::export.bulk_label", true)
}

func newExportAction(key, label string, bulk bool) *Action {
	action := NewAction(key).Label(translated(label)).Color(ColorGray).Icon(HeroiconArrowDownTray)
	action.export = &exportSettings{bulk: bulk, mapping: fixed(true), columns: fixed(1), fileRows: fileRows{chunk: fixed(100)}}
	name := "actions.NewExportAction"
	if bulk {
		name = "actions.NewExportBulkAction"
	}
	action.resourceAction = &resourceAction{
		builtIn: name,
		failure: "filament-actions::export.notifications.failed.title",
		bind: func(source ActionSource, template *Action) registeredAction {
			resource, ok := source.(interface {
				bindExport(*Action) registeredAction
			})
			if !ok || nilResourceDefinition(template.export.exporter) || template.retryable || template.resourceAction.using != nil {
				panic("filament: register an export action with an exporter on a resource")
			}

			return resource.bindExport(template)
		},
	}

	return action
}

// Exporter supplies the available columns and defaults for this export.
func (a *Action) Exporter(exporter Exporter) *Action {
	a.exportSettings().exporter = exporter
	return a
}

// ColumnMapping lets users choose columns and edit their headings. Defaults to true.
func (a *Action) ColumnMapping[V bool | func(*Context) (bool, error)](enabled V) *Action {
	a.exportSettings().mapping = NewProp[bool](enabled)
	return a
}

// ColumnMappingColumns sets the number of columns in the picker on large screens.
func (a *Action) ColumnMappingColumns[V int | func(*Context) (int, error)](columns V) *Action {
	a.exportSettings().columns = NewProp[int](columns)
	return a
}

// EnableVisibleTableColumnsByDefault limits the initial selection to visible table columns.
func (a *Action) EnableVisibleTableColumnsByDefault[V bool | func(*Context) (bool, error)](enabled V) *Action {
	a.exportSettings().visibleOnly = NewProp[bool](enabled)
	return a
}

// Formats sets the available formats. The first is selected by default.
func (a *Action) Formats[V []ExportFormat | func(*Context) ([]ExportFormat, error)](formats V) *Action {
	setting := NewProp[[]ExportFormat](formats)
	setting.value = slices.Clone(setting.value)
	a.exportSettings().formats = &setting

	return a
}

// WithoutFormats restores the exporter's formats, or CSV and XLSX by default.
func (a *Action) WithoutFormats() *Action { a.exportSettings().formats = nil; return a }

// FileDisk selects a private storage disk for the completed export.
func (a *Action) FileDisk[V aggregateName](disk V) *Action {
	a.exportSettings().disk = new(NewProp[string](disk))
	return a
}

// WithoutFileDisk removes the action's storage disk override.
func (a *Action) WithoutFileDisk() *Action { a.exportSettings().disk = nil; return a }

// FileName sets the download name without the file extension.
func (a *Action) FileName[V aggregateName](name V) *Action {
	a.exportSettings().fileName = new(NewProp[string](name))
	return a
}

// WithoutFileName restores the exporter's file name or the model's table name.
func (a *Action) WithoutFileName() *Action { a.exportSettings().fileName = nil; return a }

// CSVDelimiter sets the single-byte separator between CSV fields.
func (a *Action) CSVDelimiter[V aggregateName](delimiter V) *Action {
	a.fileSettings().delimiter = new(NewProp[string](delimiter))
	return a
}

// WithoutCSVDelimiter restores delimiter detection on import or the exporter's default.
func (a *Action) WithoutCSVDelimiter() *Action { a.fileSettings().delimiter = nil; return a }

// Options overrides submitted file action options with the given values.
func (a *Action) Options[V map[string]any | func(*Context) (map[string]any, error)](options V) *Action {
	setting := NewProp[map[string]any](options)
	setting.value = maps.Clone(setting.value)
	a.fileSettings().options = setting

	return a
}

// ModifyQueryUsing narrows the table query after the exporter's ModifyQuery hook.
func (a *Action) ModifyQueryUsing[T any](modify func(*Context, *model.Builder[T]) *model.Builder[T]) *Action {
	if modify == nil {
		panic("filament: use WithoutModifyQueryUsing to remove the callback")
	}
	a.exportSettings().modify = modify

	return a
}

// WithoutModifyQueryUsing removes only the action's query modifier.
func (a *Action) WithoutModifyQueryUsing() *Action { a.exportSettings().modify = nil; return a }

// ChunkSize sets how many records the worker reads at a time. Defaults to 100.
func (a *Action) ChunkSize[V int | func(*Context) (int, error)](size V) *Action {
	a.fileSettings().chunk = NewProp[int](size)
	return a
}

// MaxRows caps the record count before queuing a file action.
func (a *Action) MaxRows[V int | func(*Context) (int, error)](maximum V) *Action {
	a.fileSettings().maximum = new(NewProp[int](maximum))
	return a
}

// WithoutMaxRows removes the record limit.
func (a *Action) WithoutMaxRows() *Action { a.fileSettings().maximum = nil; return a }

func (a *Action) fileSettings() *fileRows {
	if a.imports != nil {
		return &a.importSettings().fileRows
	}

	return &a.exportSettings().fileRows
}

func (a *Action) exportSettings() *exportSettings {
	if a.export == nil || a.registered {
		panic("filament: configure the export action before registration")
	}

	return a.export
}

func (r *Resource[T]) bindExport(template *Action) registeredAction {
	checkExporterHooks[T](template.export.exporter)

	settings := new(*template.export)
	template.export = settings
	template.resourceAction.heading = NewProp[string](func(ctx *Context) (string, error) {
		return localization.Get(ctx, "filament-actions::export.modal.heading", "label", r.pluralLabel()), nil
	})
	template.Modal(func(modal *Modal) {
		if modal.options["width"] == nil {
			modal.Width(settings.modalWidth)
		}
		modal.primarySubmitForGrayTrigger(template.color)
	})
	template.surfaces["modal"].defaultSubmitActionLabel = "filament-actions::export.modal.actions.export.label"
	template.surfaces["modal"].lazy = new(true)
	template.Schema(func(ctx *Context) ([]Component, error) {
		export, err := r.resolveExport(ctx, settings, nil)
		if err != nil {
			return nil, err
		}

		return export.form(ctx)
	})
	binding := receiptBinding[map[string]any, ActionReceipt]{template: template, resource: r, guard: func(ctx context.Context, _ ActionRequest[map[string]any]) (bool, error) {
		return false, r.AuthorizeViewAny(ctx)
	}}
	method := Method{writes: true, call: func(ctx *Context, data map[string]any) (any, error) {
		export, err := r.resolveExport(ctx, settings, nil)
		if err != nil {
			return nil, err
		}
		if err := export.prepare(ctx, data); err != nil {
			return nil, err
		}

		return pageHandlerResult(binding.invoke(ctx.Context, nil, "", func(accepted context.Context) (ActionReceipt, error) {
			here := *ctx
			here.Context = accepted

			return startFile(&here, export.input)
		}))
	}}
	registered := r.bindResourceAction(template, func(ctx context.Context, _ *T) error {
		memo := memoOf(ctx)
		return auth.Allow(memo != nil && memo.panel != nil && memo.panel.auth != nil && memo.panel.resources[r.slug] == r)
	}, method)
	registered.receipts = binding.methods(nil)
	registered.processFile = func(ctx *Context, raw []byte) (*fileResult, error) {
		var input exportInput
		if err := json.Unmarshal(raw, &input); err != nil {
			return nil, err
		}
		export, err := r.resolveExport(ctx, settings, &input)
		if err != nil {
			return nil, err
		}

		return export.write(ctx)
	}

	return registered
}

// A mistyped optional hook would otherwise be silently skipped, even when it restricts the query.
func checkExporterHooks[T any](exporter Exporter) {
	checkFileHooks("exporter", exporter,
		reflect.TypeFor[exporterQuery[T]](),
		reflect.TypeFor[exporterFormats](),
		reflect.TypeFor[exporterOptions](),
		reflect.TypeFor[exporterFileDisk](),
		reflect.TypeFor[exporterFileName](),
		reflect.TypeFor[exporterCSVDelimiter](),
		reflect.TypeFor[exporterNotificationTitle](),
		reflect.TypeFor[exporterNotificationBody](),
	)
}

func checkFileHooks(kind string, definition any, hooks ...reflect.Type) {
	registered := reflect.TypeOf(definition)
	receiver := registered
	if registered.Kind() != reflect.Pointer {
		receiver = reflect.PointerTo(registered)
	}

	for _, hook := range hooks {
		if registered.Implements(hook) {
			continue
		}

		method := hook.Method(0)
		if receiver != registered && receiver.Implements(hook) {
			panic(fmt.Sprintf("filament: %s %s has a pointer receiver for %s, register a %s instead", kind, registered, method.Name, receiver))
		}
		if _, exists := receiver.MethodByName(method.Name); exists {
			panic(fmt.Sprintf("filament: %s %s must declare %s%s", kind, registered, method.Name, strings.TrimPrefix(method.Type.String(), "func")))
		}
	}
}

func (s *exportSettings) modalWidth(ctx *Context) (Width, error) {
	columns, err := s.columns.Resolve(ctx)
	if err != nil {
		return "", err
	}
	switch columns {
	case 1:
		return WidthMedium, nil
	case 2:
		return WidthThreeExtraLarge, nil
	case 3:
		return WidthFiveExtraLarge, nil
	default:
		return WidthSevenExtraLarge, nil
	}
}

func (s *exportSettings) availableFormats(ctx *Context) ([]ExportFormat, error) {
	formats := []ExportFormat{ExportFormatCSV, ExportFormatXLSX}
	if s.formats != nil {
		var err error
		formats, err = s.formats.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	} else if provider, ok := s.exporter.(exporterFormats); ok {
		formats = provider.Formats()
	}
	var available []ExportFormat
	for _, format := range formats {
		if format != ExportFormatCSV && format != ExportFormatXLSX {
			return nil, errors.New("filament: unknown export format")
		}
		if !slices.Contains(available, format) {
			available = append(available, format)
		}
	}
	if len(available) == 0 {
		return nil, errors.New("filament: configure at least one export format")
	}

	return available, nil
}

func (e *resolvedExport[T]) form(ctx *Context) ([]Component, error) {
	format := &exportFormatField{}
	format.FieldBase = NewFieldBase(format, "radio", "format")
	for _, option := range e.formats {
		format.options = append(format.options, NewSelectOption(string(option), strings.ToUpper(string(option))))
	}
	fields := []Component{format.Label(localization.Get(ctx, "filament-actions::export.modal.form.format.label")).Required(true)}
	if e.mapping {
		columns, err := e.settings.columns.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if columns < 1 {
			return nil, errors.New("filament: the number of columns must be positive")
		}
		grid := Columns{"default": 1}
		if columns > 1 {
			grid["sm"], grid["lg"] = 2, columns
		}
		if columns > 3 {
			grid["md"] = 3
		}
		var paths []string
		var choices []Component
		for _, column := range e.columns {
			label, err := column.GetLabel(ctx)
			if err != nil {
				return nil, err
			}
			enabled, err := e.enabled(ctx, column)
			if err != nil {
				return nil, err
			}
			path := "columnMap." + column.name + ".isEnabled"
			paths = append(paths, path)
			include := localization.Get(ctx, "filament-actions::export.modal.form.columns.form.is_enabled.label", "column", label)
			heading := localization.Get(ctx, "filament-actions::export.modal.form.columns.form.label.label", "column", label)
			choices = append(choices, NewFlex(NewSchema(
				NewCheckbox(path).Label(include).HiddenLabel(true).Default(enabled).Grow(false),
				NewTextInput("columnMap."+column.name+".label").Label(heading).HiddenLabel(true).Default(label).
					ExtraInputAttributes(map[string]string{"dir": "auto"}).Disabled(State(path).IsNot(true)).Required(true).MaxLength(255),
			)).VerticalAlignment(VerticalAlignmentCenter))
		}
		toggle := func(enabled bool) Method {
			return NewWriteMethod(func(ctx *Context, _ struct{}) (any, error) {
				for _, path := range paths {
					ctx.Set(path, enabled)
				}

				return nil, nil
			})
		}
		columnsLabel := localization.Get(ctx, "filament-actions::export.modal.form.columns.label")
		group := &exportColumnActions{}
		group.ActionGroupBase = NewActionGroupBase(group, "columns")
		group.Label(columnsLabel).WithoutDropdown().ColumnSpanFull().Hidden(len(choices) < 2).Actions([]Component{
			NewAction("selectAll").Label(localization.Get(ctx, "filament-actions::export.modal.form.columns.actions.select_all.label")).Link().Action(toggle(true)),
			NewAction("deselectAll").Label(localization.Get(ctx, "filament-actions::export.modal.form.columns.actions.deselect_all.label")).Link().Action(toggle(false)),
		})
		fields = append(fields, NewFieldset(columnsLabel).Columns(grid).Schema(append([]Component{group}, choices...)))
	}
	if provider, ok := e.settings.exporter.(exporterOptions); ok {
		fields = append(fields, provider.OptionsFormComponents()...)
	}

	return fields, nil
}

type exportColumnActions struct {
	ActionGroupBase[*exportColumnActions]
}

var _ Field = (*exportFormatField)(nil)

// The forms package depends on actions, so the fixed format choice uses the radio renderer directly.
type exportFormatField struct {
	FieldBase[*exportFormatField]
	options []SelectOption
}

func (f *exportFormatField) DefaultState(*Context) (any, error) { return f.options[0].Value, nil }

func (f *exportFormatField) Props(*Context, ResolvedField) (any, error) {
	return map[string]any{"options": f.options, "inline": true, "cards": false, "descriptions": map[string]any{}, "gridDirection": nil}, nil
}

func (f *exportFormatField) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
	if !slices.ContainsFunc(f.options, func(option SelectOption) bool { return option.Value == value }) {
		return field.ValidationMessage("in", localization.Get(ctx, "filament-actions::export.validation.format")), nil
	}

	return "", nil
}
