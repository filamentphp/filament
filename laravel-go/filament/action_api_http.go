package filament

import (
	"context"
	"encoding/json"
	"errors"
	"maps"
	"net/http"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

func (a resourceAPI) run(action registeredAction) web.Handler {
	return func(r *web.Request) *web.Response {
		if !action.isRegistered(nil) {
			return localization.Abort(r.Context(), http.StatusNotFound)
		}
		mediaType, _, _ := strings.Cut(r.Header.Get("Content-Type"), ";")
		if !strings.EqualFold(strings.TrimSpace(mediaType), jsonAPIMediaType) {
			return localization.Abort(r.Context(), http.StatusUnsupportedMediaType)
		}
		var document map[string]any
		var err error
		if action.template.retryable {
			// Laravel already checked the body's limits. Fingerprint the original JSON
			// before trimming strings, converting empty strings to null or rounding IDs.
			decoder := json.NewDecoder(r.Body)
			decoder.UseNumber()
			err = decoder.Decode(&document)
		} else {
			document, err = r.Bind[map[string]any]()
		}
		meta, _ := document["meta"].(map[string]any)
		input, ok := meta["input"].(map[string]any)
		if err != nil || r.URL.RawQuery != "" || len(document) != 1 || !ok {
			return localization.Abort(r.Context(), http.StatusBadRequest)
		}
		id, requested := meta["requestId"]
		requestID, _ := id.(string)
		if requested != action.template.retryable || (requested && !validRequestID(requestID)) {
			return localization.Abort(r.Context(), http.StatusBadRequest)
		}
		delete(meta, "requestId")
		approvalID := ""
		if value, present := meta["approvalId"]; present {
			text, ok := value.(string)
			if !ok || !approvalIDPattern.MatchString(text) || action.template.approval == nil {
				return localization.Abort(r.Context(), http.StatusBadRequest)
			}
			approvalID = text
			delete(meta, "approvalId")
		}
		var identifier *string
		if value, present := meta["readIdentifier"]; present {
			text, ok := value.(string)
			if !ok || len(meta) != 2 {
				return localization.Abort(r.Context(), http.StatusBadRequest)
			}
			identifier = &text
		} else if len(meta) != 1 {
			return localization.Abort(r.Context(), http.StatusBadRequest)
		}

		ctx := a.panel.withMemo(r, nil)
		if requested {
			return a.submittedReceipt(action.binding.attemptAPI(ctx, r.PathValue("key"), input, identifier, requestID, approvalID))
		}
		result, err := action.binding.runAPI(ctx, r.PathValue("key"), input, identifier, approvalID)
		if rejectedStaleRecord(err) {
			return web.Fail(&web.Error{Status: http.StatusConflict, Err: err})
		}
		// A nested action's refusal says nothing about the outer handler's effects.
		if result.started && errors.Is(err, errApprovalConflict) && web.StatusOf(err) == http.StatusConflict {
			return localization.Abort(r.Context(), http.StatusConflict)
		}
		if err != nil {
			return web.Fail(err)
		}

		if result.receiptID != "" {
			return a.submittedReceipt(action.receipts.read(ctx, result.receiptID))
		}

		return web.JSON(map[string]any{"meta": result.meta})
	}
}

type actionAPIResult struct {
	started   bool
	receiptID string
	meta      map[string]any
	feedback  actionOutcome
}

// Project once after the write commits, before settling any approval or receipt.
func (r *actionAPIResult) project(ctx context.Context, action *Action, result any) (string, error) {
	if receipt, ok := result.(ActionReceipt); ok && receipt.Outcome == "accepted" {
		r.receiptID = receipt.ID
		return "accepted", nil
	}
	r.meta = map[string]any{"outcome": "success"}
	if project := action.api.resultUsing; project != nil {
		here := newContext(ctx, nil)
		here.actionFeedback = &r.feedback
		value, err := project(here, result)
		if err != nil {
			return "unknown", &web.Error{Status: http.StatusInternalServerError, Err: err}
		}
		if value != nil {
			r.meta["result"] = value
		}
	}
	if feedback := r.feedback; feedback.outcome != "" {
		r.meta["outcome"] = feedback.outcome
		r.meta["message"] = feedback.message

		return feedback.outcome, nil
	}

	return "success", nil
}

func (a resourceAPI) submittedReceipt(receipt ActionReceipt, err error) *web.Response {
	if err == nil && receipt.Outcome == "accepted" {
		return web.JSON(map[string]any{"meta": map[string]string{"outcome": "accepted", "requestId": receipt.ID}}).WithStatus(http.StatusAccepted)
	}

	return a.receipt(receipt, err)
}

func (a resourceAPI) result(action registeredAction) web.Handler {
	return func(r *web.Request) *web.Response {
		if !action.isRegistered(nil) {
			return localization.Abort(r.Context(), http.StatusNotFound)
		}
		id := r.PathValue("requestId")
		if r.URL.RawQuery != "" || !validRequestID(id) {
			return localization.Abort(r.Context(), http.StatusBadRequest)
		}

		return a.receipt(action.receipts.read(a.panel.withMemo(r, nil), id))
	}
}

func (a resourceAPI) receipt(receipt ActionReceipt, err error) *web.Response {
	if rejectedStaleRecord(err) {
		return web.Fail(&web.Error{Status: http.StatusConflict, Err: err})
	}
	if err != nil {
		return web.Fail(err)
	}
	meta := map[string]any{"outcome": receipt.Outcome}
	allowed := intersectAllowed(a.only, a.recordOnly)
	maps.DeleteFunc(receipt.Data, func(name string, _ any) bool {
		return !isJSONAPIAttribute(name) || (allowed != nil && !slices.Contains(allowed, name))
	})
	if len(receipt.Data) > 0 {
		meta["result"] = receipt.Data
	}

	return web.JSON(map[string]any{"meta": meta})
}

func (a *ActionAPI) response(r *web.Request, next web.Next) *web.Response {
	response := jsonAPIResponse(r, next).WithHeader("Cache-Control", "private, no-store")
	var problems []map[string]any
	outcome := "rejected"
	switch {
	case response.Status >= http.StatusInternalServerError:
		outcome = "unknown"
		problems = []map[string]any{{"status": "500", "title": localization.Get(r.Context(), "filament-actions::action.errors.unknown")}}
	case response.Status == http.StatusConflict && errors.Is(response.Cause(), ErrStaleRecord):
		problems = []map[string]any{{"status": "409", "code": "stale", "detail": localization.Get(r.Context(), "filament-actions::action.errors.stale_record")}}
	case response.Status == http.StatusConflict:
		conflict, ok := errors.AsType[*web.Error](response.Cause())
		if !ok || !errors.Is(conflict.Err, errApprovalConflict) {
			return response
		}
		problems = []map[string]any{{"status": "409", "detail": conflict.Message}}
	case response.Status == http.StatusUnprocessableEntity:
		invalid, ok := errors.AsType[*web.InputError](response.Cause())
		if !ok {
			return response
		}
		for field, messages := range invalid.Fields.All() {
			name := ""
			if a.input == nil {
				name = field
			}
			for public, internal := range a.input {
				if internal == field {
					name = public
					break
				}
			}
			pointer := "/meta/input/" + strings.ReplaceAll(strings.ReplaceAll(name, "~", "~0"), "/", "~1")
			for _, message := range messages {
				problem := map[string]any{"status": "422", "detail": message}
				if name != "" {
					problem["source"] = map[string]string{"pointer": pointer}
				}
				problems = append(problems, problem)
			}
		}
	default:
		return response
	}
	response.Body = web.JSON(map[string]any{"meta": map[string]string{"outcome": outcome}, "errors": problems}).Body

	return response
}
