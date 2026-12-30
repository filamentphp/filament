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

const maxBulkRecords = 250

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

// BulkHandler runs once for all locked records in a selection.
func (a *Action) BulkHandler[T any](call func(context.Context, []*T) error) *recordOnlyHandler[T, struct{}] {
	handler := &recordOnlyHandler[T, struct{}]{&recordHandler[T, struct{}, struct{}]{template: a.snapshot()}}

	return handler.BulkHandler(call)
}

// BulkHandlerWithInput runs once for all locked records with shared input.
func (a *Action) BulkHandlerWithInput[T, Input any](call func(context.Context, []*T, Input) error) *recordHandler[T, Input, struct{}] {
	handler := &recordHandler[T, Input, struct{}]{template: a.snapshot()}

	return handler.BulkHandler(call)
}

// BulkHandler replaces per-record processing in RunBulk, without changing Run.
func (h *recordHandler[T, Input, Result]) BulkHandler(call func(context.Context, []*T, Input) error) *recordHandler[T, Input, Result] {
	if call == nil {
		panic("filament: use WithoutBulkHandler to remove the bulk handler")
	}
	h.template.checkBulkSettings()
	h.bulk = call
	h.template.bulkHandler = functionName(call)

	return h
}

// WithoutBulkHandler restores per-record processing in RunBulk.
func (h *recordHandler[T, Input, Result]) WithoutBulkHandler() *recordHandler[T, Input, Result] {
	h.template.checkBulkSettings()
	h.bulk = nil
	h.template.bulkHandler = ""

	return h
}

func (h *recordOnlyHandler[T, Result]) BulkHandler(call func(context.Context, []*T) error) *recordOnlyHandler[T, Result] {
	if call == nil {
		panic("filament: use WithoutBulkHandler to remove the bulk handler")
	}
	h.template.checkBulkSettings()
	h.bulk = func(ctx context.Context, records []*T, _ struct{}) error { return call(ctx, records) }
	h.template.bulkHandler = functionName(call)

	return h
}

func (h *recordOnlyHandler[T, Result]) WithoutBulkHandler() *recordOnlyHandler[T, Result] {
	h.recordHandler.WithoutBulkHandler()

	return h
}

func (a *Action) checkBulkSettings() {
	if a.registered || a.isRegistered != nil || a.resourceAction != nil || a.handler.call != nil || a.export != nil {
		panic("filament: configure BulkHandler on a custom action before registering it on the resource")
	}
}

// RunBulk processes selected records in key order, individually unless BulkHandler is set.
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
	if h.bulk != nil {
		if settings.continueUsing != nil {
			return nil, errors.New("filament: ContinueUsing requires a per-record handler")
		}
		if len(selection.targets) > maxBulkRecords {
			return nil, selectionLimitError(ctx, maxBulkRecords)
		}
	}
	if _, err := selection.validate(ctx, resource, settings.list); err != nil {
		return nil, err
	}
	approved, err := h.bulkApproval(ctx, resource, selection, input, settings.approval)
	if err != nil {
		return nil, err
	}

	keys := slices.Sorted(maps.Keys(selection.targets))
	var results []BulkActionResult
	if h.bulk == nil {
		results = h.runIndividually(ctx, resource, selection, keys, input, approved, settings.continueUsing)
	} else if len(keys) == 0 {
		results = []BulkActionResult{}
	} else {
		_, err := runActionTransaction(ctx, func(ctx context.Context) (struct{}, error) {
			return struct{}{}, h.runSelection(ctx, resource, selection, keys, input, approved)
		})
		status := bulkStatus(err)
		if status == "unknown" {
			laravel.Report(ctx, err)
		}
		results = make([]BulkActionResult, len(keys))
		for index, key := range keys {
			results[index] = BulkActionResult{Key: key, Status: status}
		}
	}
	if approved != nil {
		if err := approved.settle(ctx, bulkApprovalOutcome(results)); err != nil {
			return results, err
		}
	}

	return results, nil
}

func (h *recordHandler[T, Input, Result]) runSelection(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], keys []string, input Input, approved *approvedRun) error {
	records := make([]*T, 0, len(keys))
	for _, key := range keys {
		if err := checkAction(ctx, resource, h.template); err != nil {
			return err
		}
		record, err := selection.currentRecord(ctx, resource, key, resource.version != nil || selection.targets[key] != "" || h.template.requiresReadIdentifier)
		if err != nil {
			return err
		}
		if approved != nil {
			if err := approved.checkKey(ctx, &record, key, input); err != nil {
				return err
			}
		}
		if authorize := h.template.authorize; authorize != nil {
			here := recordContext(newContext(ctx, nil), &record)
			here.subject.resource = resource
			if err := authorize(here); err != nil {
				return err
			}
		}
		records = append(records, &record)
	}
	if approved != nil {
		attributed, end, err := checkApprovedRun(approved.mark(ctx), h.template)
		if err != nil {
			return err
		}
		defer end()
		ctx = attributed
		approved.started = true
	}
	ctx = context.WithValue(ctx, receiptIDKey{}, "")

	return h.bulk(context.WithValue(ctx, acceptanceKey{}, &actionAcceptance{bulk: true}), records, input)
}

func (h *recordHandler[T, Input, Result]) runIndividually(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], keys []string, input Input, approved *approvedRun, continueUsing ContinueUsing) []BulkActionResult {
	results := make([]BulkActionResult, 0, len(keys))
	proceed := true
	for _, key := range keys {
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
			if continueUsing != nil {
				proceed = continueUsing(result)
			}
		}
		results = append(results, result)
	}

	return results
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
	case denied, outOfScope, db.IsNotFound(err), errors.Is(err, errApprovalConflict), errors.Is(err, ErrStaleRecord), errors.Is(err, ErrCancel), errors.Is(err, ErrHalt):
		return "rejected"
	case errors.Is(err, ErrActionFailed):
		return "failed"
	default:
		return "unknown"
	}
}
