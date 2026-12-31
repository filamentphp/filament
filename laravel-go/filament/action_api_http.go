package filament

import (
	"context"
	"encoding/json"
	"errors"
	"io"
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
		write := action.template.api == nil
		emptyDelete := r.Method == http.MethodDelete && r.ContentLength == 0
		mediaType, _, _ := strings.Cut(r.Header.Get("Content-Type"), ";")
		if !emptyDelete && !strings.EqualFold(strings.TrimSpace(mediaType), jsonAPIMediaType) {
			return localization.Abort(r.Context(), http.StatusUnsupportedMediaType)
		}
		var document map[string]any
		var err error
		switch {
		case emptyDelete:
			document = map[string]any{}
		case write || action.template.retryable:
			// Laravel already checked the body's limits. Preserve the original JSON
			// for typed attributes and receipt fingerprints, including large integers.
			decoder := json.NewDecoder(r.Body)
			decoder.UseNumber()
			err = decoder.Decode(&document)
			if err == nil && !errors.Is(decoder.Decode(new(any)), io.EOF) {
				return localization.Abort(r.Context(), http.StatusBadRequest)
			}
		default:
			document, err = r.Bind[map[string]any]()
		}
		meta, present := document["meta"]
		settings, ok := meta.(map[string]any)
		if err != nil || r.URL.RawQuery != "" || document == nil || present && !ok {
			return localization.Abort(r.Context(), http.StatusBadRequest)
		}
		delete(document, "meta")
		var input map[string]any
		var pivot *pivotInput
		if write {
			var status int
			input, pivot, status = a.writeInput(r, document, action.template.parentRelationship() != nil)
			if status != 0 {
				return localization.Abort(r.Context(), status)
			}
		} else {
			input, ok = settings["input"].(map[string]any)
			if !ok || len(document) != 0 {
				return localization.Abort(r.Context(), http.StatusBadRequest)
			}
			delete(settings, "input")
		}
		identifier, requestID, approvalID, ok := apiWriteMeta(action, settings, !write || r.Method != http.MethodPost)
		if !ok {
			return localization.Abort(r.Context(), http.StatusBadRequest)
		}

		ctx := a.actionContext(r, action)
		if pivot != nil {
			ctx = context.WithValue(ctx, pivotInputKey{}, pivot)
		}
		if write {
			return a.write(ctx, action, r.PathValue("key"), input, identifier, requestID, approvalID)
		}
		if requestID != "" {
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

// apiWriteMeta reads the request ID, approval ID and read identifier from the
// meta of an action or write, removing them from settings. It reports false
// for anything else, a missing request ID on a retryable action, or a value
// the action doesn't accept.
func apiWriteMeta(action registeredAction, settings map[string]any, acceptsIdentifier bool) (*string, string, string, bool) {
	id, requested := settings["requestId"]
	requestID, _ := id.(string)
	if requested != action.template.retryable || (requested && !validRequestID(requestID)) {
		return nil, "", "", false
	}
	delete(settings, "requestId")
	approvalID := ""
	if value, present := settings["approvalId"]; present {
		text, ok := value.(string)
		if !ok || !approvalIDPattern.MatchString(text) || action.template.approval == nil {
			return nil, "", "", false
		}
		approvalID = text
		delete(settings, "approvalId")
	}
	var identifier *string
	if value, present := settings["readIdentifier"]; present {
		text, ok := value.(string)
		if !ok || len(settings) != 1 || !acceptsIdentifier {
			return nil, "", "", false
		}
		identifier = &text
	} else if len(settings) != 0 {
		return nil, "", "", false
	}

	return identifier, requestID, approvalID, true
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

func (a resourceAPI) actionContext(r *web.Request, action registeredAction) context.Context {
	ctx := a.panel.withMemo(r, nil)
	if parent := action.template.parentRelationship(); parent != nil {
		ctx = context.WithValue(ctx, parent, r.PathValue("parent"))
	}

	return ctx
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

		return a.receipt(action.receipts.read(a.actionContext(r, action), id))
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
	return actionAPIResponse(r, next, a)
}

func writeAPIResponse(r *web.Request, next web.Next) *web.Response {
	return actionAPIResponse(r, next, nil)
}

func actionAPIResponse(r *web.Request, next web.Next, api *ActionAPI) *web.Response {
	return actionProblems(r.Context(), r.Method, serveJSONAPI(r, next, api == nil).WithHeader("Cache-Control", "private, no-store"), api)
}

// actionProblems replaces the error document of a failed action or write,
// which agent tools share with the HTTP routes.
func actionProblems(ctx context.Context, method string, response *web.Response, api *ActionAPI) *web.Response {
	var problems []map[string]any
	outcome := "rejected"
	switch {
	case response.Status >= http.StatusInternalServerError:
		outcome = "unknown"
		problems = []map[string]any{{"status": "500", "title": localization.Get(ctx, "filament-actions::action.errors.unknown")}}
	case response.Status == http.StatusConflict && errors.Is(response.Cause(), ErrStaleRecord):
		problems = []map[string]any{{"status": "409", "code": "stale", "detail": localization.Get(ctx, "filament-actions::action.errors.stale_record")}}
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
		prefix := "/data/attributes/"
		var input map[string]string
		if api != nil {
			prefix, input = "/meta/input/", api.input
		}
		for field, messages := range invalid.Fields.All() {
			name := ""
			if input == nil && method != http.MethodDelete {
				name = field
			}
			for public, internal := range input {
				if internal == field {
					name = public
					break
				}
			}
			pointer := prefix + strings.ReplaceAll(strings.ReplaceAll(name, "~", "~0"), "/", "~1")
			// A related write sends values for the link to the parent in data.meta.pivot.
			if link, found := strings.CutPrefix(name, pivotState+"."); found && input == nil {
				pointer = "/data/meta/pivot/" + strings.ReplaceAll(strings.ReplaceAll(link, "~", "~0"), "/", "~1")
			}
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
