package fields

import (
	"context"
	"reflect"

	"go.laravel.com/db"
)

// MaxSelectLabels bounds both the label lookup and the editable set of links.
const MaxSelectLabels = 100

// LinksUnavailable reports when the owner has too many manageable links to edit.
var LinksUnavailable func(ctx context.Context) bool

// RecordSelect connects an action's form to the same select for locked lookups.
// The action, field and resource live in three separate packages.
type RecordSelect struct {
	Verb                                string
	Field, Columns, Duplicates, Another any
	PivotAttributes                     any
	ValidatePivotData                   func(ctx context.Context, join any, data map[string]any) (db.Values, error)
	Related                             reflect.Type
	AuthorizesOptions                   bool
	Change                              func(ctx context.Context, data map[string]any, using any) (func() error, error)
}

// Linking distinguishes attach and associate from their inverse operations.
func (s *RecordSelect) Linking() bool {
	return s.Verb == "attach" || s.Verb == "associate"
}

// InvalidOptionKey reports stale membership when a link can no longer be removed.
func (s *RecordSelect) InvalidOptionKey() string {
	if !s.Linking() {
		return "filament-actions::" + s.Verb + ".single.notifications.not_related.title"
	}

	return "filament-forms::validation.select.invalid_option"
}

// ConfigureRecordSelect lets forms bind picker settings without importing actions.
var ConfigureRecordSelect func(*RecordSelect)

// BindRelationshipAction lets the resource register a typed picker without importing forms.
var BindRelationshipAction func(action any, parent, related reflect.Type, name, verb string, build func() *RecordSelect)
