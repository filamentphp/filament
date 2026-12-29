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
	approval      *ApprovalRequest
}

// ContinueUsing decides whether to attempt the next record after each result.
type ContinueUsing func(BulkActionResult) bool

func (c ContinueUsing) applyBulk(options *bulkOptions) { options.continueUsing = c }

func (o ListOptions) applyBulk(options *bulkOptions) { options.list = o }

func (r *ApprovalRequest) applyBulk(options *bulkOptions) { options.approval = r }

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
	approved, err := h.bulkApproval(ctx, resource, selection, input, settings.approval)
	if err != nil {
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
				if approved != nil {
					if ctx, err = approved.authorizeKey(ctx, &record, key, input); err != nil {
						return zero, err
					}
				}

				var synchronous receiptBinding[Input, Result]

				return synchronous.invoke(ctx, nil, "", func(ctx context.Context) (Result, error) {
					ctx = context.WithValue(ctx, receiptIDKey{}, "")

					return h.invoke(context.WithValue(ctx, acceptanceKey{}, &actionAcceptance{bulk: true}), &record, input)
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
	if approved != nil {
		if err := approved.settle(ctx, bulkApprovalOutcome(results)); err != nil {
			return results, err
		}
	}

	return results, nil
}

func (h *recordHandler[T, Input, Result]) bulkApproval(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], input Input, request *ApprovalRequest) (*approvedRun, error) {
	approval := bindApproval(h.template, resource)
	switch {
	case approval == nil && request != nil:
		return nil, errApprovalNotRequired(ctx)
	case approval == nil:
		return nil, nil
	case approval.definition.appliedByReviewer:
		return nil, errApprovalUnavailable(ctx)
	case request == nil:
		return approval.directRun(ctx, nil, nil)
	}
	snapshot, err := bulkApprovalSnapshot(ctx, resource, selection, input)
	if err != nil {
		return nil, err
	}
	approved, err := approval.prepare(ctx, request.ID, snapshot)
	if err != nil {
		return nil, err
	}

	return approved, approved.reserve(ctx)
}

func bulkApprovalOutcome(results []BulkActionResult) string {
	completed := 0
	for _, result := range results {
		if result.Status == "unknown" {
			return "unknown"
		}
		if result.Status == "completed" {
			completed++
		}
	}
	switch completed {
	case len(results):
		return "success"
	case 0:
		return "failure"
	default:
		return "partialSuccess"
	}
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

	if err := resource.AuthorizeView(ctx, &record); err != nil {
		return zero, err
	}
	if s.selectable != nil {
		allowed, err := s.selectable(ctx, record)
		if err != nil {
			return zero, err
		}
		if !allowed {
			return zero, InvalidSelection("key")
		}
	}

	return record, nil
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
