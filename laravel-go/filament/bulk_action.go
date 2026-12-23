package filament

import (
	"context"
	"errors"
	"maps"
	"net/http"
	"slices"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/web"
)

// ErrActionFailed reports a confirmed failure, not an uncertain external result.
var ErrActionFailed = errors.New("filament: action failed")

// BulkActionResult reports one frozen key, including keys not attempted after a stop.
type BulkActionResult struct {
	Key    string `json:"key"`
	Status string `json:"status"`
}

// BulkActionOption accepts the current ListOptions or a ContinueUsing decision.
type BulkActionOption interface {
	applyBulk(*bulkOptions)
}

type bulkOptions struct {
	list          ListOptions
	continueUsing ContinueUsing
}

// ContinueUsing decides whether to attempt the next record after each result.
type ContinueUsing func(BulkActionResult) bool

func (c ContinueUsing) applyBulk(options *bulkOptions) { options.continueUsing = c }

func (o ListOptions) applyBulk(options *bulkOptions) { options.list = o }

// RunBulk invokes the registered handler once per selected record in key order.
func (h *recordHandler[T, Input, Result]) RunBulk(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], input Input, options ...BulkActionOption) ([]BulkActionResult, error) {
	if err := checkAction(ctx, resource, h.template); err != nil {
		return nil, err
	}
	if selection == nil {
		return nil, InvalidSelection("scope")
	}
	if db.InTransaction(ctx) {
		return nil, errors.New("filament: call RunBulk outside a transaction")
	}
	if h.template.requiresReadIdentifier && resource.version == nil {
		return nil, errors.New("filament: configure ReadIdentifierUsing on the resource")
	}
	settings := bulkOptions{list: selection.request}
	for _, option := range options {
		option.applyBulk(&settings)
	}
	if _, err := selection.validate(ctx, resource, settings.list); err != nil {
		return nil, err
	}

	results := make([]BulkActionResult, 0, len(selection.targets))
	proceed := true
	for _, key := range slices.Sorted(maps.Keys(selection.targets)) {
		result := BulkActionResult{Key: key, Status: "unattempted"}
		if proceed {
			_, err := runActionTransaction(ctx, func(ctx context.Context) (Result, error) {
				var zero Result
				if err := checkAction(ctx, resource, h.template); err != nil {
					return zero, err
				}
				record, err := selection.currentRecord(ctx, resource, key, h.template.requiresReadIdentifier)
				if err != nil {
					return zero, err
				}

				var synchronous receiptBinding[Input, Result]

				return synchronous.invoke(ctx, nil, "", func(ctx context.Context) (Result, error) {
					ctx = context.WithValue(ctx, receiptIDKey{}, "")

					return h.call(context.WithValue(ctx, acceptanceKey{}, &actionAcceptance{bulk: true}), &record, input)
				})
			})
			result.Status = bulkStatus(err)
			if result.Status == "unknown" {
				laravel.Report(ctx, err)
			}
			proceed = result.Status == "completed" || result.Status == "rejected"
			if settings.continueUsing != nil {
				proceed = settings.continueUsing(result)
			}
		}
		results = append(results, result)
	}

	return results, nil
}

func (h *recordOnlyHandler[T, Result]) RunBulk(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], options ...BulkActionOption) ([]BulkActionResult, error) {
	return h.recordHandler.RunBulk(ctx, resource, selection, struct{}{}, options...)
}

func (s *RecordSelection[T]) currentRecord(ctx context.Context, resource *Resource[T], key string, check bool) (T, error) {
	var zero T
	list, err := s.validate(ctx, resource, s.request)
	if err != nil {
		return zero, err
	}
	query, err := resource.selectionQuery(ctx, list)
	if err != nil {
		return zero, err
	}
	record, err := resource.findInQuery(ctx, query, key, true)
	if err != nil {
		return zero, err
	}
	actual, err := resource.recordKey(&record)
	if err != nil {
		return zero, err
	}
	if actual != key {
		return zero, InvalidSelection("key")
	}
	if check {
		identifier := s.targets[key]
		if err := resource.checkReadIdentifier(ctx, &record, &identifier); err != nil {
			return zero, err
		}
	}

	return record, resource.AuthorizeView(ctx, &record)
}

func bulkStatus(err error) string {
	if err == nil {
		return "completed"
	}
	// A rollback or commit error can wrap an otherwise conclusive handler error.
	response, wrapped := errors.AsType[*web.Error](err)
	if uncertainActionError(err) || (wrapped && response.Status >= http.StatusInternalServerError) {
		return "unknown"
	}
	switch web.StatusOf(err) {
	case http.StatusUnauthorized, http.StatusForbidden, http.StatusNotFound, http.StatusUnprocessableEntity:
		return "rejected"
	}
	_, denied := errors.AsType[*auth.Denial](err)
	_, outOfScope := errors.AsType[InvalidSelection](err)
	switch {
	case denied, outOfScope, db.IsNotFound(err), errors.Is(err, ErrStaleRecord), errors.Is(err, ErrCancel), errors.Is(err, ErrHalt):
		return "rejected"
	case errors.Is(err, ErrActionFailed):
		return "failed"
	default:
		return "unknown"
	}
}
