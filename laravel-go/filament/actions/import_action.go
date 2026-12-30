package actions

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// NewImportAction opens a CSV uploader and a column mapping form.
func NewImportAction() *Action { return filament.NewImportAction(newImportFile, newImportSelect) }

// The page action owns temporary references, not the modal's local form.
type importFile struct {
	*forms.FileUpload
	owner           *filament.Context
	target, example string
}

var _ filament.Field = (*importFile)(nil)

func newImportFile(ctx *filament.Context, policy *filament.Upload, target, example string, updated func(*filament.Context) error) filament.Field {
	field := forms.NewFileUpload("file").Upload(policy).
		Label(localization.Get(ctx, "filament-actions::import.modal.form.file.label")).
		Placeholder(localization.Get(ctx, "filament-actions::import.modal.form.file.placeholder")).
		Required(true).WithFileNames(true).StoreFiles(false).Live(true).AfterStateUpdated(updated)

	return &importFile{FileUpload: field, owner: ctx, target: target, example: example}
}

// Props adds the owning action's upload target and the downloadable example CSV.
func (f *importFile) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	props, err := f.FileUpload.Props(ctx, field)
	if err != nil {
		return nil, err
	}
	values := props.(map[string]any)
	values["uploadTarget"], values["exampleCsv"] = f.target, f.example

	return values, nil
}

// ValidateState checks the temporary upload against the action that owns it.
func (f *importFile) ValidateState(_ *filament.Context, value any, field filament.ResolvedField) (string, error) {
	return f.FileUpload.ValidateState(f.owner, value, field)
}

func newImportSelect(ctx *filament.Context, name, label, helper string, required bool, options func(*filament.Context) ([]filament.SelectOption, error)) filament.Field {
	return forms.NewSelect("columnMap." + name).Label(label).InlineLabel(true).HelperText(helper).
		Placeholder(localization.Get(ctx, "filament-actions::import.modal.form.columns.placeholder")).Required(required).Options(options)
}
