package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

// The settings only a delete bulk action has. Using, Before and After apply to each record.
type bulkDeletion struct {
	enabled         bool
	using           any
	before, after   func(*Context) error
	failureTitle    func(*Context, int, int) (string, error)
	withoutFetching string
}

// deleteActionName is the name of the registered delete that a delete bulk action runs.
const deleteActionName = "delete"

// NewDeleteBulkAction deletes the selected table records after confirmation.
func NewDeleteBulkAction() *BulkAction {
	action := newBulkAction(deleteActionName)
	action.deletion.enabled = true
	action.Label(translated("filament-actions::delete.multiple.label")).Color(ColorDanger).RequiresConfirmation(true).
		SuccessNotificationTitle(translated("filament-actions::delete.multiple.notifications.deleted.title")).
		Modal(func(modal *Modal) {
			modal.Icon(HeroiconOutlinedTrash)
			modal.Heading(deleteBulkHeading)
			modal.defaultSubmitActionLabel = "filament-actions::delete.multiple.modal.actions.delete.label"
		})
	action.handler = NewWriteMethod(func(ctx *Context, _ struct{}) (any, error) {
		table, _ := owningTable(ctx)
		if table == nil || table.actionSource == nil {
			return nil, errors.New("filament: a delete bulk action requires a table query")
		}
		deleter, ok := table.actionSource(ctx).(bulkDeleter)
		if !ok {
			return nil, errors.New("filament: a delete bulk action requires a table query")
		}

		return deleter.deleteSelected(ctx, action)
	})
	action.isRegistered = func(ctx *Context) bool {
		table, _ := owningTable(ctx)
		return table != nil && table.query != nil
	}
	action.options.set("bulk", true)

	return action
}

func deleteBulkHeading(ctx *Context) (string, error) {
	label := localization.Get(ctx, "filament-tables::table.default_model_label")
	if resolved := ctx.where.tree; resolved != nil {
		if table, _ := resolved.actionTable(resolved.indexOf(ctx.where.key)); table != nil && table.actionSource != nil {
			if source, ok := table.actionSource(ctx).(interface{ titleCasePluralLabel() string }); ok {
				label = source.titleCasePluralLabel()
			}
		}
	}

	return localization.Get(ctx, "filament-actions::delete.multiple.modal.heading", "label", label), nil
}

func (r *modelRecords[T]) titleCasePluralLabel() string {
	if r.host != nil {
		return r.host.titleCasePluralLabel()
	}

	return str.Title(str.Plural(r.singularLabel()))
}

// Using replaces the delete of each selected record, inside its transaction.
func (a *BulkAction) Using[T any](using func(ctx *Context, record *T) error) *BulkAction {
	if !a.deletion.enabled || using == nil {
		panic("filament: set Using on a delete bulk action with a non-nil callback")
	}
	a.deletion.using = using

	return a
}

// Before runs after validation and before the action handler. On a delete
// bulk action, it runs before each record is deleted, inside its transaction.
func (a *BulkAction) Before(before func(ctx *Context) error) *BulkAction {
	if a.deletion.enabled {
		a.deletion.before = before

		return a
	}

	return a.ActionBase.Before(before)
}

// After runs when the handler returns a nil error. On a delete bulk action, it
// runs after each record is deleted, inside its transaction.
func (a *BulkAction) After(after func(ctx *Context) error) *BulkAction {
	if a.deletion.enabled {
		a.deletion.after = after

		return a
	}

	return a.ActionBase.After(after)
}

// FailureNotificationTitle displays a notification when execution fails. On a
// delete bulk action, it replaces the title of the summary shown when some
// records weren't deleted, and a callback may receive the success and total counts.
func (a *BulkAction) FailureNotificationTitle[V textSetting | func(ctx *Context, successCount, totalCount int) (string, error)](title V) *BulkAction {
	switch value := any(title).(type) {
	case func(*Context, int, int) (string, error):
		if !a.deletion.enabled {
			panic("filament: only a delete bulk action's failure title receives the counts")
		}
		a.deletion.failureTitle = value
	case string:
		if !a.deletion.enabled {
			return a.ActionBase.FailureNotificationTitle(value)
		}
		a.deletion.failureTitle = func(*Context, int, int) (string, error) { return value, nil }
	case func(*Context) (string, error):
		if !a.deletion.enabled {
			return a.ActionBase.FailureNotificationTitle(value)
		}
		a.deletion.failureTitle = func(ctx *Context, _, _ int) (string, error) { return value(ctx) }
	case Expression[string]:
		if a.deletion.enabled {
			panic("filament: a delete bulk action resolves its failure title on the server; pass text or a callback")
		}

		return a.ActionBase.FailureNotificationTitle(value)
	}

	return a
}

// WithoutFetchingSelectedRecords deletes the selection with one query per chunk,
// skipping per-record checks, model events and hooks. Explain why that's safe.
func (a *BulkAction) WithoutFetchingSelectedRecords(reason string) *BulkAction {
	if !a.deletion.enabled {
		panic("filament: set WithoutFetchingSelectedRecords on a delete bulk action")
	}
	if strings.TrimSpace(reason) == "" {
		panic("filament: explain why skipping per-record checks and model events is safe with WithoutFetchingSelectedRecords")
	}
	a.deletion.withoutFetching = reason

	return a
}

// Validate also rejects a delete bulk action that combines the single-query delete with per-record settings.
func (a *BulkAction) Validate() error {
	if err := a.ActionBase.Validate(); err != nil {
		return err
	}

	return a.checkDeletion()
}

func (a *BulkAction) checkDeletion() error {
	d := a.deletion
	if d.withoutFetching != "" && (a.callback || d.using != nil || d.before != nil || d.after != nil || a.individualRecords != nil) {
		return errors.New("filament: WithoutFetchingSelectedRecords skips Action, Using, Before, After and AuthorizeIndividualRecords")
	}

	return nil
}

// Render shows a trash icon when a menu draws a delete bulk action without its own icon.
func (a *BulkAction) Render(ctx *Context) (Node, error) {
	node, err := a.ActionBase.Render(ctx)
	if props, ok := node.Props.(map[string]any); ok && err == nil && a.deletion.enabled && ctx.where.inMenu {
		if _, set := props["icon"]; !set {
			props["icon"] = HeroiconTrash
		}
	}

	return node, err
}

// A delete bulk action that writes on its own isn't the registered delete it's inspected with.
func (a *BulkAction) inspectPlacement(run *inspectionRun) map[string]any {
	facts := a.ActionBase.inspectPlacement(run)
	switch {
	case a.deletion.withoutFetching != "":
		facts["handler"] = unknownFact("WithoutFetchingSelectedRecords() writes the selection with one query, without per-record checks or model events: " + a.deletion.withoutFetching)
	case a.writesOwnDelete():
		facts["handler"] = unknownFact("The bulk action runs its own write with Using(), Before(), After() or AuthorizeIndividualRecords(), without the registered action's hooks or approval.")
	}

	return facts
}

// writesOwnDelete reports whether a delete bulk action replaces the registered delete with its own.
func (a *BulkAction) writesOwnDelete() bool {
	d := a.deletion

	return d.using != nil || d.before != nil || d.after != nil || a.individualRecords != nil
}

// registeredDelete returns the resource's delete action that a delete bulk
// action placement runs, whatever the placement's key, or nil when the resource
// registers none. An action registered as "delete" that doesn't delete is an error.
func (a *BulkAction) registeredDelete(resource ResourceReader) (*Action, error) {
	if !a.deletion.enabled || a.callback || resource == nil {
		return nil, nil
	}
	template := resource.action(deleteActionName).template
	if template == nil {
		return nil, nil
	}
	if template.resourceAction == nil || template.resourceAction.ability != abilityDelete {
		return nil, fmt.Errorf("filament: the action registered as %q must be actions.NewDeleteAction() for a delete bulk action", deleteActionName)
	}

	return template, nil
}

type bulkDeleter interface {
	deleteSelected(*Context, *BulkAction) (any, error)
}

func (r *Resource[T]) deleteSelected(ctx *Context, action *BulkAction) (any, error) {
	return deleteSelectedRecords[T](ctx, action)
}

func (r *modelRecords[T]) deleteSelected(ctx *Context, action *BulkAction) (any, error) {
	return deleteSelectedRecords[T](ctx, action)
}

func deleteSelectedRecords[T any](ctx *Context, a *BulkAction) (any, error) {
	if err := a.checkDeletion(); err != nil {
		return nil, err
	}
	resource, selection, err := resolveTableSelection[T](ctx)
	if err != nil {
		return nil, err
	}
	if resource != nil && resource.source != nil {
		return nil, errors.New("filament: a delete bulk action requires a model resource")
	}
	if db.InTransaction(ctx) {
		return nil, errors.New("filament: run a delete bulk action outside a transaction so Filament can confirm each commit")
	}
	query, err := selection.tableQuery()
	if err != nil {
		return nil, err
	}
	selected := slices.Sorted(maps.Keys(selection.targets))
	var results []BulkActionResult
	var denied int
	if a.deletion.withoutFetching != "" {
		size, err := a.selectedRecordsChunkSize(ctx)
		if err != nil {
			return nil, err
		}
		results = deleteSelectedKeys(ctx, selection, query, selected, size)
	} else {
		registered, err := recordDeleteAction(ctx, a, resource, selection)
		if err != nil {
			return nil, err
		}
		results, denied = deleteEachRecord(ctx, registered, selection, query, selected)
	}

	return a.withResultsMessage(ctx, a.completed(ctx, results), results, denied), nil
}

// Without its own settings, a delete bulk action on a resource runs the
// registered delete, with its hooks and approval. Otherwise it runs its own.
func recordDeleteAction[T any](ctx *Context, a *BulkAction, resource *Resource[T], selection *RecordSelection[T]) (registeredAction, error) {
	d := a.deletion
	if !a.writesOwnDelete() && resource != nil {
		template, err := a.registeredDelete(resource)
		if err != nil {
			return registeredAction{}, err
		}
		if template != nil {
			return resource.action(deleteActionName), nil
		}
	}
	if resource == nil && a.individualRecords == nil {
		return registeredAction{}, errors.New("filament: a delete bulk action on a table without a resource requires AuthorizeIndividualRecords")
	}
	if _, ok := d.using.(func(*Context, *T) error); d.using != nil && !ok {
		return registeredAction{}, errors.New("filament: Using must match the table's model type")
	}
	individual, ok := a.individualRecords.(func(*Context, *T) error)
	if a.individualRecords != nil && !ok {
		return registeredAction{}, errors.New("filament: AuthorizeIndividualRecords must match the table's model type")
	}
	template := NewDeleteAction().Before(d.before).After(d.after)
	template.resourceAction.using = d.using
	if individual != nil {
		// Check each record with the page's context, as Action() does, in the record's transaction.
		template.resourceAction.authorizeRecord = func(transaction context.Context, record *T) error {
			here := ctx.Clone()
			here.Context = transaction

			return individual(recordContext(here, record), record)
		}
	}
	var parent *parentRelationship
	if table, _ := owningTable(ctx); table != nil && table.relationship != nil {
		parent = table.relationship.parent
	}

	return template.bindLocal(selection.records, parent)
}

// Each record runs in its own transaction. Continue after a rejection or
// failure, but stop once an outcome is unknown.
func deleteEachRecord[T any](ctx *Context, registered registeredAction, selection *RecordSelection[T], query *model.Builder[T], selected []string) ([]BulkActionResult, int) {
	results := make([]BulkActionResult, 0, len(selected))
	denied := 0
	proceed := true
	for _, key := range selected {
		result := BulkActionResult{Key: key, Status: "unattempted"}
		if proceed {
			var identifier *string
			if captured := selection.targets[key]; captured != "" {
				identifier = &captured
			}
			_, reported, err := runCheckedResourceAction(context.WithValue(ctx.Context, bulkRecordKey{}, true), registered, key, identifier, nil, func(transaction context.Context) error {
				return selection.checkTarget(transaction, query, key)
			})
			switch {
			case err != nil:
				result.Status = bulkStatus(err)
			case reported == "failure":
				result.Status = "failed"
			case reported == "unknown" || reported == "partialSuccess":
				result.Status = "unknown"
			default:
				result.Status = "completed"
			}
			if result.Status == "unknown" && err != nil {
				laravel.Report(ctx, err)
			}
			if result.Status == "rejected" && isBulkDenial(err) {
				denied++
			}
			proceed = result.Status != "unknown"
		}
		results = append(results, result)
	}

	return results, denied
}

func isBulkDenial(err error) bool {
	_, denied := errors.AsType[*auth.Denial](err)

	return denied || web.StatusOf(err) == http.StatusForbidden
}

// deleteSelectedKeys deletes each chunk of keys that still match the table's
// query with one locked query in a transaction.
func deleteSelectedKeys[T any](ctx *Context, selection *RecordSelection[T], query *model.Builder[T], selected []string, size int) []BulkActionResult {
	column := selection.records.key.Column
	results := make([]BulkActionResult, 0, len(selected))
	stopped := false
	for chunk := range slices.Chunk(selected, max(cmp.Or(size, len(selected)), 1)) {
		if stopped {
			for _, key := range chunk {
				results = append(results, BulkActionResult{Key: key, Status: "unattempted"})
			}

			continue
		}
		written, err := runActionTransaction(ctx.Context, func(transaction context.Context) (map[string]bool, error) {
			found, err := query.WhereIn(column, chunk).LockForUpdate().Pluck[any](transaction, column)
			if err != nil {
				return nil, err
			}
			matching := make(map[string]bool, len(found))
			for _, value := range found {
				key, err := keys.Model(value)
				if err != nil {
					return nil, err
				}
				matching[key] = true
			}
			if len(found) > 0 {
				// tenantquery:allow model.Query: Delete only the scoped, locked keys without MySQL's self-referencing subqueries.
				deleted, err := model.Query[T]().WhereIn(column, found).Delete(transaction)
				if err != nil {
					return nil, err
				}
				if deleted != int64(len(found)) {
					return nil, ErrActionFailed
				}
			}

			return matching, nil
		})
		status := ""
		if err != nil {
			status = deletedKeysStatus(err)
			if status == "unknown" || status == "failed" {
				laravel.Report(ctx, err)
			}
			stopped = status == "unknown"
		}
		for _, key := range chunk {
			switch {
			case err != nil:
				results = append(results, BulkActionResult{Key: key, Status: status})
			case written[key]:
				results = append(results, BulkActionResult{Key: key, Status: "completed"})
			default:
				results = append(results, BulkActionResult{Key: key, Status: "rejected"})
			}
		}
	}

	return results
}

// deletedKeysStatus maps a chunk's error. A query error inside the transaction
// rolled the chunk back, so it failed. runActionTransaction wraps a commit
// failure in a 500 *web.Error, and that outcome stays unknown, as does a failed rollback.
func deletedKeysStatus(err error) string {
	_, committing := errors.AsType[*web.Error](err)
	_, query := errors.AsType[*db.QueryError](err)
	if query && !committing && !uncertainActionError(err) && !db.IsNotFound(err) {
		return "failed"
	}

	return bulkStatus(err)
}

// withResultsMessage summarizes an incomplete delete for the notification,
// unless an outcome is unknown.
func (a *BulkAction) withResultsMessage(ctx *Context, response map[string]any, results []BulkActionResult, denied int) map[string]any {
	if !a.deletion.enabled {
		return response
	}
	total, completed := len(results), 0
	for _, result := range results {
		switch result.Status {
		case "unknown":
			return response
		case "completed":
			completed++
		}
	}
	if completed == total {
		return response
	}
	prefix := "filament-actions::delete.multiple.notifications.deleted_partial"
	var title string
	if completed == 0 {
		prefix = "filament-actions::delete.multiple.notifications.deleted_none"
		title = localization.Get(ctx, prefix+".title")
	} else {
		title = localization.Choice(ctx, prefix+".title", completed, "total", total)
	}
	if custom := a.deletion.failureTitle; custom != nil {
		text, err := custom(ctx, completed, total)
		if err != nil {
			// The records have already been deleted. Keep the default title.
			laravel.Report(ctx, err)
		} else {
			title = text
		}
	}
	var parts []string
	if title != "" {
		parts = append(parts, title)
	}
	if denied > 0 {
		parts = append(parts, localization.Choice(ctx, prefix+".missing_authorization_failure_message", denied))
	}
	if other := total - completed - denied; other > 0 {
		parts = append(parts, localization.Choice(ctx, prefix+".missing_processing_failure_message", other))
	}
	response["message"] = strings.Join(parts, " ")

	return response
}
