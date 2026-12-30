package fields

import "context"

// TablePicker supplies the field's eligibility checks to a request-local table.
type TablePicker struct {
	Table, Query any
	DefaultQuery func(table any)
	Labels       func([]string) (map[string]any, error)
	Initial      []string
	Maximum      int
}

// TableArguments carries the field's configuration, separate from browser input.
type TableArguments struct{}

// PickerMethod binds a select to the table's native read arguments and snapshots.
var PickerMethod func(prepare func(context.Context, bool) (*TablePicker, error)) any

// PickerAction presents the trigger, or checks access on a read when props is nil.
var PickerAction func(ctx context.Context, action any, props map[string]any) error
