package filament

import (
	"cmp"
	"context"
	"crypto/rand"
	"encoding/json"
	"errors"
	"io"
	"maps"
	"os"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/storage"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

type importSettings struct {
	fileRows
	offset       Prop[int]
	rules        []Prop[[]validation.Rule]
	upload       *Upload
	file         func(*Context, *Upload, string, string, func(*Context) error) Field
	selectColumn func(*Context, string, string, string, bool, func(*Context) ([]SelectOption, error)) Field
	process      func(*Context, []byte) (*fileResult, error)
}

// NewImportAction connects the actions package's form fields to the shared file worker.
func NewImportAction(file func(*Context, *Upload, string, string, func(*Context) error) Field, selectColumn func(*Context, string, string, string, bool, func(*Context) ([]SelectOption, error)) Field) *Action {
	action := NewAction("import").Label(translated("filament-actions::import.label")).Color(ColorGray).Icon(HeroiconArrowUpTray).
		SuccessNotificationTitle(translated("filament-actions::import.notifications.started.title"))
	action.imports = &importSettings{fileRows: fileRows{chunk: fixed(100)}, file: file, selectColumn: selectColumn,
		upload: NewUpload("import").AcceptedFileTypes("text/csv", "text/plain", "application/csv", "application/vnd.ms-excel", "text/tab-separated-values")}
	action.Modal(func(modal *Modal) { modal.Width(WidthLarge); modal.primarySubmitForGrayTrigger(action.color) })
	action.surfaces["modal"].defaultSubmitActionLabel = "filament-actions::import.modal.actions.import.label"
	action.surfaces["modal"].lazy = new(true)

	return action
}

// Importer derives the model from the importer. Registering it on a resource adds the resource's restrictions.
func (a *Action) Importer[T any](importer Importer[T]) *Action {
	a.importSettings()
	if nilResourceDefinition(importer) {
		panic("filament: an import action needs an importer")
	}
	checkImporterHooks(importer)
	a.resourceAction = &resourceAction{builtIn: "actions.NewImportAction", standalone: true,
		bind: func(source ActionSource, template *Action) registeredAction {
			resource, ok := source.(*Resource[T])
			if !ok || template.retryable || template.resourceAction.using != nil {
				panic("filament: register the import action on its importer's resource")
			}
			template.resourceAction.standalone = false
			template.imports = new(*template.imports)

			return bindImport(template, importer, resource)
		},
	}
	registered := bindImport(a, importer, nil)
	a.handler, a.receipts = registered.method, registered.receipts

	return a
}

// UploadPolicy returns the CSV upload policy, or nil for actions other than imports.
func (a *Action) UploadPolicy() *Upload {
	if a.imports == nil {
		return nil
	}

	return a.imports.upload
}

// HeaderOffset sets how many CSV records precede the headings in uploads, examples and failure reports.
func (a *Action) HeaderOffset[V int | func(*Context) (int, error)](offset V) *Action {
	a.importSettings().offset = NewProp[int](offset)
	return a
}

// FileRules appends validation rules for the uploaded file, before the worker is queued.
func (a *Action) FileRules[V importRules](rules V) *Action {
	settings := a.importSettings()
	setting := NewProp[[]validation.Rule](rules)
	setting.value = slices.Clone(setting.value)
	settings.rules = append(settings.rules, setting)

	return a
}

func (a *Action) importSettings() *importSettings {
	if a.imports == nil || a.registered {
		panic("filament: configure the import action before registration")
	}

	return a.imports
}

func (a *Action) standaloneImport() bool {
	return a != nil && a.imports != nil && a.resourceAction != nil && a.resourceAction.standalone && a.lookup == nil
}

func bindImport[T any](template *Action, definition Importer[T], resource *Resource[T]) registeredAction {
	settings := template.imports
	importer := boundImporter[T]{definition: definition, resource: resource, settings: settings}
	template.resourceAction.heading = NewProp[string](func(ctx *Context) (string, error) {
		label := localization.Get(ctx, "filament-tables::table.default_plural_model_label")
		if resource != nil {
			label = resource.pluralLabel()
		}

		return localization.Get(ctx, "filament-actions::import.modal.heading", "label", label), nil
	})
	template.Schema(importer.form)
	binding := receiptBinding[map[string]any, ActionReceipt]{template: template, guard: func(ctx context.Context, _ ActionRequest[map[string]any]) (bool, error) {
		if resource == nil {
			return false, nil
		}

		return false, resource.AuthorizeViewAny(ctx)
	}}
	if resource != nil {
		binding.resource = resource
	}
	method := Method{writes: true, call: func(ctx *Context, data map[string]any) (any, error) {
		input, err := importer.prepare(ctx, data)
		if err != nil {
			return nil, err
		}
		result, err := binding.invoke(ctx.Context, nil, "", func(accepted context.Context) (ActionReceipt, error) {
			here := *ctx
			here.Context = accepted

			return startFile(&here, input)
		})
		if err != nil {
			input.delete(ctx)
		}

		return pageHandlerResult(result, err)
	}}
	var registered registeredAction
	if resource != nil {
		registered = resource.bindResourceAction(template, func(ctx context.Context, _ *T) error {
			memo := memoOf(ctx)
			return auth.Allow(memo != nil && memo.panel != nil && memo.panel.auth != nil && memo.panel.resources[resource.slug] == resource)
		}, method)
	} else {
		template.resourceAction.authorize = func(ctx *Context) error {
			memo := memoOf(ctx)
			return auth.Allow(memo != nil && memo.panel != nil && memo.panel.auth != nil && auth.ID(ctx) != "")
		}
		template.resourceAction.prepareFor = func(ctx *Context, _ any, _ *string, _ bool) error { return template.resourceAction.authorize(ctx) }
		registered = registeredAction{template: template, method: method}
	}
	registered.receipts = binding.methods(nil)
	settings.process = importer.process
	registered.processFile = settings.process

	return registered
}

func (s *importSettings) csv(ctx *Context) (importCSV, error) {
	offset, err := s.offset.Resolve(ctx)
	if err != nil {
		return importCSV{}, err
	}
	// Every non-empty preamble record needs at least one byte and a newline before the header.
	if offset < 0 || int64(offset) >= s.upload.maxBytes()/2 {
		return importCSV{}, errors.New("filament: expected a non-negative CSV header offset within the upload limit")
	}
	format := importCSV{HeaderOffset: offset}
	if s.delimiter != nil {
		format.Delimiter, err = s.delimiter.Resolve(ctx)
		if err == nil && format.Delimiter == "" {
			err = errInvalidCSV
		}
	}

	return format, err
}

func (i boundImporter[T]) form(ctx *Context) ([]Component, error) {
	settings := i.settings
	format, err := settings.csv(ctx)
	if err != nil {
		return nil, err
	}
	overrides, err := settings.options.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	here, columns, err := i.columns(ctx, overrides)
	if err != nil {
		return nil, err
	}
	example, err := exampleCSV(here, columns, format)
	if err != nil {
		return nil, err
	}
	cached := map[string][]string{}
	headers := func(state *Context) []string {
		file, _ := state.Get("/file").(map[string]any)
		reference, _ := file["reference"].(string)
		if !strings.HasPrefix(reference, "tmp:") {
			return nil
		}
		if names, ok := cached[reference]; ok {
			return names
		}
		cached[reference] = nil
		// The file field reports an unavailable or malformed file on submission.
		fileInfo, err := ctx.CurrentUpload().Temporary(reference)
		if err != nil {
			return nil
		}
		stream, err := fileInfo.Disk.ReadStream(ctx, fileInfo.Path)
		if err != nil {
			return nil
		}
		defer func() { _ = stream.Close() }()
		_, names, err := format.open(io.LimitReader(stream, fileInfo.Size))
		if err == nil {
			cached[reference] = names
		}

		return cached[reference]
	}
	file := settings.file(ctx, settings.upload, ctx.where.key, example, func(state *Context) error {
		names := headers(state)
		for _, column := range columns {
			matches, err := column.matches(here)
			if err != nil {
				return err
			}
			var match any
			for _, header := range names {
				if matches[normalizeHeader(header)] {
					match = header
					break
				}
			}
			state.Set("columnMap."+column.name, match)
		}

		return nil
	})
	options := func(state *Context) ([]SelectOption, error) {
		names := headers(state)
		choices := make([]SelectOption, len(names))
		for index, name := range names {
			choices[index] = NewSelectOption(name, name)
		}

		return choices, nil
	}
	var selects []Component
	for _, column := range columns {
		label, err := column.GetLabel(here)
		if err != nil {
			return nil, err
		}
		helper, err := column.helper.Resolve(here)
		if err != nil {
			return nil, err
		}
		required, err := column.required.Resolve(here)
		if err != nil {
			return nil, err
		}
		selects = append(selects, settings.selectColumn(here, column.name, label, helper, required, options))
	}
	fields := []Component{file, NewFieldset(localization.Get(ctx, "filament-actions::import.modal.form.columns.label")).Columns(1).
		Visible(func(state *Context) (bool, error) { return len(headers(state)) > 0, nil }).Schema(selects)}
	if provider, ok := i.definition.(exporterOptions); ok {
		fields = append(fields, provider.OptionsFormComponents()...)
	}

	return fields, nil
}

func exampleCSV(ctx *Context, columns []*ImportColumn, format importCSV) (string, error) {
	file, err := writeSpreadsheet(ExportFormatCSV, cmp.Or(format.Delimiter, ","), format.HeaderOffset, func(write func([]spreadsheetCell) error) error {
		headers := make([]spreadsheetCell, len(columns))
		values := make([][]string, len(columns))
		count := 0
		for index, column := range columns {
			header, err := column.exampleHeader.Resolve(ctx)
			if err != nil {
				return err
			}
			headers[index].value = cmp.Or(header, column.name)
			values[index], err = column.exampleStrings(ctx)
			if err != nil {
				return err
			}
			count = max(count, len(values[index]))
		}
		if err := write(headers); err != nil {
			return err
		}
		for index := range count {
			row := make([]spreadsheetCell, len(columns))
			for position, examples := range values {
				if index < len(examples) {
					row[position].value = examples[index]
				}
			}
			if err := write(row); err != nil {
				return err
			}
		}

		return nil
	})
	if err != nil {
		return "", err
	}
	defer removeTemporaryFile(file)
	if _, err := file.Seek(0, 0); err != nil {
		return "", err
	}
	raw, err := io.ReadAll(file)

	return string(raw), err
}

type importInput struct {
	Disk, Path, Model, Importer string
	Mapping                     map[string]int
	Options                     map[string]any
	CSV                         importCSV
	Count, ChunkSize            int
}

type importUpload struct {
	file       UploadFile
	name, path string
}

// Name returns the filename submitted with the temporary upload reference.
func (u importUpload) Name() string { return u.name }

// ContentType returns the MIME type detected by the upload policy.
func (u importUpload) ContentType() string { return u.file.MIMEType }

// Size returns the inspected file size in bytes.
func (u importUpload) Size() int64 { return u.file.Size }

// Open gives each validation rule a fresh reader for the inspected file.
func (u importUpload) Open() (io.ReadCloser, error) { return os.Open(u.path) }

// Extension derives the extension from the detected MIME type rather than the submitted name.
func (u importUpload) Extension() string {
	switch u.file.MIMEType {
	case "text/plain":
		return "txt"
	case "text/tab-separated-values":
		return "tsv"
	default:
		return "csv"
	}
}

func (i boundImporter[T]) prepare(ctx *Context, data map[string]any) (importInput, error) {
	var input importInput
	invalid := wire.InvalidArguments("file", localization.Get(ctx, "filament-actions::import.validation.file"))
	file, _ := data["file"].(map[string]any)
	reference, _ := file["reference"].(string)
	name, _ := file["name"].(string)
	bound := ctx.CurrentUpload()
	if !strings.HasPrefix(reference, "tmp:") || name == "" || bound.check("temporary") != nil {
		return input, invalid
	}
	info, err := bound.locate(reference, true)
	if err != nil {
		return input, invalid
	}
	// Parse and enqueue exactly the bytes checked by the upload policy.
	local, err := os.CreateTemp("", "filament-*")
	if err != nil {
		return input, err
	}
	defer removeTemporaryFile(local)
	if _, err := bound.policy.inspect(bound.ctx, &info, false, local); err != nil {
		return input, invalid
	}
	checks := []validation.Rule{rule.Extensions("csv", "txt")}
	for _, setting := range i.settings.rules {
		rules, err := setting.Resolve(ctx)
		if err != nil {
			return input, err
		}
		checks = append(checks, rules...)
	}
	upload := struct {
		File validation.File `json:"file"`
	}{importUpload{file: info, name: name, path: local.Name()}}
	failed, err := validation.Validate(ctx, &upload, rule.Field(&upload.File, checks...).Label(localization.Get(ctx, "filament-actions::import.modal.form.file.label")))
	if err != nil {
		return input, err
	}
	if len(failed) > 0 {
		return input, wire.InvalidArguments("file", failed[0].Messages[0])
	}
	input.CSV, err = i.settings.csv(ctx)
	if err != nil {
		return input, err
	}
	if _, err := local.Seek(0, 0); err != nil {
		return input, err
	}
	reader, headers, err := input.CSV.open(local)
	if err != nil {
		return input, invalid
	}
	input.Options = maps.Clone(data)
	delete(input.Options, "file")
	delete(input.Options, "columnMap")
	overrides, err := i.settings.options.Resolve(ctx)
	if err != nil {
		return input, err
	}
	maps.Copy(input.Options, overrides)
	here, columns, err := i.columns(ctx, input.Options)
	if err != nil {
		return input, err
	}
	input.Mapping = map[string]int{}
	for _, column := range columns {
		path := "columnMap." + column.name
		value, _ := getPath(data, path)
		required, err := column.required.Resolve(here)
		if err != nil {
			return input, err
		}
		if !required && (value == nil || value == "") {
			continue
		}
		header, _ := value.(string)
		index := slices.Index(headers, header)
		if index < 0 {
			return input, wire.InvalidArguments(path, localization.Get(ctx, "filament-actions::import.validation.mapping"))
		}
		input.Mapping[column.name] = index
	}
	if len(input.Mapping) == 0 {
		return input, wire.InvalidArguments("file", localization.Get(ctx, "filament-actions::import.validation.columns"))
	}
	limits, err := i.settings.resolve(ctx)
	if err != nil {
		return input, err
	}
	input.ChunkSize = limits.ChunkSize
	for {
		_, err := readCSVRow(reader)
		if errors.Is(err, io.EOF) && input.Count > 0 {
			break
		}
		if err != nil {
			return input, invalid
		}
		input.Count++
		if err := limits.check(ctx, input.Count, "file"); err != nil {
			return input, err
		}
	}
	filesystems := config.From(ctx).Filesystems
	input.Disk = filesystems.Default
	if input.Disk == "public" {
		input.Disk = "local"
	}
	if !privateFileDisk(filesystems, input.Disk, 0) {
		return input, errors.New("filament: an import requires a private disk")
	}
	input.Model, input.Importer = importType(reflect.TypeFor[T]()), importType(reflect.TypeOf(i.definition))
	input.Path = "filament-imports/" + rand.Text() + ".csv"
	if _, err := local.Seek(0, 0); err != nil {
		return input, err
	}
	if err := storage.Use(input.Disk).WriteStream(ctx, input.Path, local); err != nil {
		input.delete(ctx)
		return input, err
	}

	return input, nil
}

func importType(model reflect.Type) string {
	if model.Kind() == reflect.Pointer {
		model = model.Elem()
	}

	return model.PkgPath() + "." + model.Name()
}

func (r fileRequest) deleteImport(ctx context.Context) {
	var input importInput
	if json.Unmarshal(r.Input, &input) == nil {
		input.delete(ctx)
	}
}

func (i importInput) delete(ctx context.Context) {
	if strings.HasPrefix(i.Path, "filament-imports/") && safeFileName(i.Path) && privateFileDisk(config.From(ctx).Filesystems, i.Disk, 0) {
		_ = storage.Use(i.Disk).Delete(context.WithoutCancel(ctx), i.Path)
	}
}
