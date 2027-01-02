package filament

import (
	"bytes"
	"cmp"
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/inbox"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

const approvalsPageSize = 20

// Approvals shows a record's approval requests in a timeline, where reviewers
// decide them and requesters run them.
type Approvals[T any] struct {
	resource *Resource[T]
	recovery *recovery
}

// ApprovalsForRecord lists the requests of the resource's approval-required
// actions for the timeline's subject.
func ApprovalsForRecord[T any](resource *Resource[T]) *Approvals[T] {
	if resource == nil {
		panic("filament: ApprovalsForRecord takes a resource, not nil")
	}

	return &Approvals[T]{resource: resource}
}

// Key identifies the source in links and component methods.
func (*Approvals[T]) Key() string { return "approvals" }

// Type selects the timeline's approvals renderer.
func (*Approvals[T]) Type() string { return "approvals" }

// Methods decide a request as a reviewer and run an approved one as its requester.
func (a *Approvals[T]) Methods() map[string]Method {
	return map[string]Method{
		"decide": NewWriteMethod(a.decide),
		"run":    NewWriteMethod(a.run),
	}
}

type approvalCursor struct {
	RequestedAt time.Time
	ID          string
}

type approvalAction struct {
	template *Action
	approval *boundApproval
	run      func(context.Context, string, *ApprovalRequest) error
}

type approvalTimelineRow struct {
	action approvalAction
	round  approvalRound
}

// Page returns the requests that the viewer made or may decide, newest first.
func (a *Approvals[T]) Page(ctx *Context, cursor, focus *string) (*TimelinePage, error) {
	record, key, target, err := a.subject(ctx)
	if err != nil || record == nil {
		return nil, err
	}
	page, err := a.page(ctx, record, key, target, cursor, focus)
	if err != nil {
		return nil, err
	}
	panel, tenant, err := recordScope(ctx)
	if err != nil {
		return nil, err
	}
	scope, err := json.Marshal([]string{panel, tenant, a.resource.resourceSlug(), key, auth.ID(ctx)})
	if err != nil {
		return nil, err
	}
	digest := sha256.Sum256(scope)
	page.Props = map[string]any{"scope": hex.EncodeToString(digest[:])}

	return page, nil
}

func (a *Approvals[T]) page(ctx *Context, record *T, key, target string, cursor, focus *string) (*TimelinePage, error) {
	var before *approvalCursor
	if cursor != nil {
		var err error
		if before, err = decodeApprovalCursor(ctx, *cursor); err != nil {
			return nil, err
		}
	}
	actions, err := a.actions(ctx, record)
	if err != nil {
		return nil, err
	}
	page := &TimelinePage{Entries: []TimelineEntry{}}
	if focus != nil {
		for _, action := range actions {
			row, err := action.approval.rounds.get(ctx, *focus, false)
			if err != nil || row.Target == nil || *row.Target != target {
				continue
			}
			entry, err := a.entry(ctx, record, key, approvalTimelineRow{action: action, round: row})
			if err != nil {
				return nil, err
			}
			if entry != nil {
				page.Entries = append(page.Entries, *entry)
			}
		}
	} else {
		// Hidden rounds don't count toward the page or its cursor, so keep reading until it's full.
		var last *approvalRound
		for {
			rows, err := a.rounds(ctx, actions, target, before)
			if err != nil {
				return nil, err
			}
			for _, row := range rows {
				entry, err := a.entry(ctx, record, key, row)
				if err != nil {
					return nil, err
				}
				if entry == nil {
					continue
				}
				if len(page.Entries) == approvalsPageSize {
					encoded, err := json.Marshal([]string{last.RequestedAt.Format(time.RFC3339Nano), last.ID})
					if err != nil {
						return nil, err
					}
					page.NextCursor = new(base64.StdEncoding.EncodeToString(encoded))

					break
				}
				page.Entries = append(page.Entries, *entry)
				last = &row.round
			}
			if page.NextCursor != nil || len(rows) <= approvalsPageSize {
				break
			}
			end := rows[len(rows)-1].round
			before = &approvalCursor{RequestedAt: end.RequestedAt, ID: end.ID}
		}
	}

	return page, nil
}

// rounds returns the next rounds of the target's approval-required actions
// before an optional cursor, newest first. Fewer than a page and one means none are left.
func (a *Approvals[T]) rounds(ctx *Context, actions []approvalAction, target string, before *approvalCursor) ([]approvalTimelineRow, error) {
	var rows []approvalTimelineRow
	for _, action := range actions {
		found, err := action.approval.rounds.forTarget(ctx, target, approvalsPageSize+1, before)
		if err != nil {
			return nil, err
		}
		for _, round := range found {
			rows = append(rows, approvalTimelineRow{action: action, round: round})
		}
	}
	slices.SortFunc(rows, func(left, right approvalTimelineRow) int {
		return cmp.Or(right.round.RequestedAt.Compare(left.round.RequestedAt), strings.Compare(right.round.ID, left.round.ID))
	})

	return rows[:min(len(rows), approvalsPageSize+1)], nil
}

type approvalAccess struct {
	ownRequest, canDecide bool
}

// The timeline has already found the record and checked that the viewer may see it.
func (b *boundApproval) access(ctx context.Context, round approvalRound, snapshot approvalSnapshot, records []approvalRecord) (*approvalAccess, error) {
	requester, err := isRequester(ctx, round)
	if err != nil {
		return nil, err
	}
	if requester && round.Origin == approvalOrigin(ctx) {
		return &approvalAccess{ownRequest: true}, nil
	}
	canDecide, err := approvalAllows(func() error { return b.authorizeReview(ctx, snapshot, records) })
	if err != nil {
		return nil, err
	}
	if !canDecide {
		if visible, err := approvalAllows(func() error { return b.authorizeView(ctx, snapshot, records) }); err != nil || !visible {
			return nil, err
		}
	}

	return &approvalAccess{canDecide: canDecide && !requester}, nil
}

func (a *Approvals[T]) entry(ctx *Context, record *T, key string, row approvalTimelineRow) (*TimelineEntry, error) {
	approval, round := row.action.approval, row.round
	snapshot, err := decodeApprovalSnapshot(round)
	if err != nil {
		return nil, err
	}
	if a.recovery != nil && !a.recovery.retains(snapshot) {
		return nil, nil
	}
	records := []approvalRecord{{key: key, record: record}}
	access, err := approval.access(ctx, round, snapshot, records)
	if err != nil || access == nil {
		return nil, err
	}
	var reviewable map[string]any
	if !approval.definition.appliedByReviewer {
		reviewable, err = approval.visibleInput(ctx, snapshot, records, true)
		if err != nil {
			return nil, err
		}
	}
	here := recordContext(ctx, record)
	input := make([]map[string]any, 0, len(reviewable))
	for _, name := range slices.Sorted(maps.Keys(reviewable)) {
		label, found, err := row.action.template.approvalInputLabel(here, name)
		if err != nil {
			return nil, err
		}
		if !found {
			label = str.Headline(name)
		}
		input = append(input, map[string]any{"name": name, "label": label, "value": reviewable[name]})
	}
	label, _, err := row.action.template.label.resolveProp(here)
	if err != nil {
		return nil, err
	}
	status := cmp.Or(round.Decision, new("pending"))
	superseded := round.SupersededAt != nil
	canRun := false
	if !approval.definition.appliedByReviewer && *status == "approved" && !superseded && round.Outcome == nil && access.ownRequest {
		if canRun, err = approvalAllows(func() error {
			if a.recovery != nil {
				if !a.recovery.writable {
					return auth.Allow(false)
				}

				return a.recovery.authorizeRequest(ctx, snapshot.Input)
			}
			if err := row.action.template.reviewGuard(here); err != nil {
				return err
			}

			return approval.authorizeRequest(ctx, record, key, snapshot.Input)
		}); err != nil {
			return nil, err
		}
	}
	var decidedAt *string
	if round.DecidedAt != nil {
		decidedAt = new(approvalTimestamp(*round.DecidedAt))
	}

	canDecide := access.canDecide && *status == "pending" && !superseded
	entry := &TimelineEntry{ID: round.ID, OccurredAt: approvalTimestamp(round.RequestedAt), Data: map[string]any{
		"action":      label,
		"requester":   participantName(ctx, &round.Requester),
		"status":      *status,
		"superseded":  superseded,
		"input":       input,
		"reviewer":    participantName(ctx, round.Reviewer),
		"decidedAt":   decidedAt,
		"explanation": round.Explanation,
		"outcome":     round.Outcome,
		"canDecide":   canDecide,
		"canRun":      canRun,
	}}
	if round.isAgentRequest() {
		entry.Data["agent"] = true
	}
	if a.recovery != nil {
		entry.Data["recoveryOf"] = snapshot.RecoveryOf
	}
	if canRun {
		entry.Data["confirmation"], err = row.action.template.approvalConfirmation(here, label)
	}
	if approval.definition.appliedByReviewer {
		err = a.reviewFields(ctx, record, row, snapshot, entry.Data, canDecide)
	}

	return entry, err
}

// The run uses the stored input, so resolve only the confirmation text and color,
// never the request form or the submit label of its page placement.
func (a *Action) approvalConfirmation(ctx *Context, label any) (map[string]any, error) {
	modal := a.modalWithHeading(fixed(label))
	if modal.defaultSubmitActionLabel != "" {
		label = localization.Get(ctx, modal.defaultSubmitActionLabel)
	}
	settings := modal.textSettings(fixed(label), "filament-actions::modal.actions.cancel.label", NewProp[string](translated("filament-actions::modal.confirmation")))
	if a.color != nil {
		color, err := ColorProp(ctx, *a.color, "action")
		if err != nil {
			return nil, err
		}
		settings["color"] = color
	}
	props, _, err := resolveProps(ctx, settings)

	return props, err
}

type approvalDecisionArguments struct {
	ID          string `json:"id"`
	Decision    string `json:"decision"`
	Explanation any    `json:"explanation,omitempty"`
}

func approvalExplanation(ctx context.Context, value any) (*string, error) {
	if value == nil {
		return nil, nil
	}
	text, ok := value.(string)
	if !ok {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.invalid_explanation"))
	}
	text = strings.TrimSpace(text)
	if text == "" {
		return nil, nil
	}
	if utf8.RuneCountInString(text) > 2000 {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.explanation_max"))
	}

	return &text, nil
}

func (a *Approvals[T]) decide(ctx *Context, arguments approvalDecisionArguments) (any, error) {
	decision, explanation, err := arguments.resolve(ctx)
	if err != nil {
		return nil, err
	}
	_, request, _, err := a.find(ctx, arguments.ID)
	if err != nil {
		return nil, err
	}

	return nil, request.decide(ctx, decision, explanation)
}

func (a approvalDecisionArguments) resolve(ctx context.Context) (string, *string, error) {
	decision := map[string]string{"approve": "approved", "reject": "rejected", "requestChanges": "changesRequested"}[a.Decision]
	if decision == "" {
		return "", nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.invalid_decision"))
	}
	explanation, err := approvalExplanation(ctx, a.Explanation)

	return decision, explanation, err
}

func (a *Approvals[T]) run(ctx *Context, arguments struct {
	ID string `json:"id"`
},
) (any, error) {
	action, request, target, err := a.find(ctx, arguments.ID)
	if err != nil {
		return nil, err
	}
	if action.run == nil || action.approval.definition.appliedByReviewer {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	if err := action.template.reviewGuard(recordContext(ctx, target.record.(*T))); err != nil {
		return nil, err
	}
	if err := action.run(ctx, target.key, request); errors.Is(err, ErrActionFailed) {
		// The decision stays approved. The timeline shows the failed outcome.
		message := localization.Get(ctx, "filament-actions::action.errors.failure")
		if resource := action.template.resourceAction; resource != nil && resource.failure != "" {
			message = localization.Get(ctx, resource.failure)
		}

		return nil, NewNotification().Title(message).Danger().Send(ctx.Request())
	} else if err != nil {
		return nil, err
	}

	if err := sendApprovedRunNotification(ctx, action.template); err != nil {
		return nil, err
	}
	if redirect, ok := action.template.options["successRedirectUrl"].(anyProp); ok {
		url, _, err := redirect.resolveProp(ctx)

		return url, err
	}
	if resource := action.template.resourceAction; resource != nil && resource.defaults != nil {
		props := map[string]any{}
		err := resource.defaults(ctx, props)

		return props["successRedirectUrl"], err
	}

	return nil, nil
}

// sendApprovedRunNotification shows the action's own success notification after running an approval outside its modal.
func sendApprovedRunNotification(ctx *Context, template *Action) error {
	setting, ok := template.options["successNotification"].(anyProp)
	if !ok {
		setting, ok = template.options["successNotificationTitle"].(anyProp)
	}
	if !ok {
		return nil
	}
	value, _, err := setting.resolveProp(ctx)
	if err != nil {
		return err
	}
	switch value := value.(type) {
	case popup:
		return (&Notification{message: value}).Send(ctx.Request())
	case string:
		return NewNotification().Title(value).Success().Send(ctx.Request())
	}

	return nil
}

func (a *Approvals[T]) find(ctx *Context, id string) (approvalAction, *ApprovalRequest, approvalRecord, error) {
	if !approvalIDPattern.MatchString(id) {
		return approvalAction{}, nil, approvalRecord{}, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.invalid_id"))
	}
	record, key, target, err := a.subject(ctx)
	if err != nil {
		return approvalAction{}, nil, approvalRecord{}, err
	}
	if record != nil {
		actions, err := a.actions(ctx, record)
		if err != nil {
			return approvalAction{}, nil, approvalRecord{}, err
		}
		for _, action := range actions {
			row, err := action.approval.rounds.get(ctx, id, false)
			if err == nil && row.Target != nil && *row.Target == target {
				return action, &ApprovalRequest{ID: id, approval: action.approval}, approvalRecord{key: key, record: record}, nil
			}
		}
	}

	return approvalAction{}, nil, approvalRecord{}, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
}

// subject returns the timeline's record, its key and the shared identity its
// rounds store as their target, while the viewer may see it.
func (a *Approvals[T]) subject(ctx *Context) (*T, string, string, error) {
	if ctx.SubjectType() != reflect.TypeFor[T]() || auth.ID(ctx) == "" {
		return nil, "", "", nil
	}
	record, err := ctx.Subject[T]()
	if err != nil || record == nil {
		return nil, "", "", err
	}
	value := a.resource.key.Value(reflect.ValueOf(record).Elem())
	if !value.IsValid() || value.IsZero() {
		return nil, "", "", nil
	}
	// The page may have loaded its subject outside the resource's query, so reload it through the scoped query once.
	record, err = a.resource.findViewableRecord(ctx, value.Interface())
	if err != nil || record == nil {
		return nil, "", "", err
	}
	if !reflect.DeepEqual(value.Interface(), a.resource.key.Value(reflect.ValueOf(record).Elem()).Interface()) {
		return nil, "", "", nil
	}
	key, err := keys.Model(value.Interface())
	if err != nil {
		return nil, "", "", err
	}
	target, err := history.Identity(ctx, record)
	if err != nil {
		return nil, "", "", err
	}

	return record, key, target, nil
}

// actions returns the resource's approval-required record actions.
func (a *Approvals[T]) actions(ctx *Context, record *T) ([]approvalAction, error) {
	if a.recovery != nil {
		return []approvalAction{{template: a.recovery.action.template, approval: a.recovery.approval}}, nil
	}
	var actions []approvalAction
	for _, name := range slices.Sorted(maps.Keys(a.resource.actionRegistry)) {
		registered := a.resource.actionRegistry[name]
		if registered.template.approval == nil || registered.approvals == nil || registered.approvals.run == nil {
			continue
		}
		if parent := registered.template.parentRelationship(); parent != nil {
			allowed, err := approvalAllows(func() error { return parent.check(ctx, record, false) })
			if err != nil {
				return nil, err
			}
			if !allowed {
				continue
			}
		}
		actions = append(actions, approvalAction{
			template: registered.template, approval: bindApproval(registered.template, a.resource), run: registered.approvals.run,
		})
	}

	return actions, nil
}

// approvalAllows reports a denial, a missing user or record as false and returns other errors.
func approvalAllows(check func() error) (bool, error) {
	err := check()
	if _, denied := errors.AsType[*auth.Denial](err); denied || errors.Is(err, auth.ErrUnauthenticated) || db.IsNotFound(err) {
		return false, nil
	}

	return err == nil, err
}

func decodeApprovalCursor(ctx context.Context, cursor string) (*approvalCursor, error) {
	invalid := web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-panels::resources/validation.invalid_cursor"))
	raw, err := base64.StdEncoding.DecodeString(cursor)
	if err != nil {
		return nil, invalid
	}
	var decoded []string
	if json.Unmarshal(raw, &decoded) != nil || len(decoded) != 2 {
		return nil, invalid
	}
	requestedAt, err := time.Parse(time.RFC3339Nano, decoded[0])
	if err != nil || !approvalIDPattern.MatchString(decoded[1]) {
		return nil, invalid
	}

	return &approvalCursor{RequestedAt: requestedAt, ID: decoded[1]}, nil
}

func approvalTimestamp(value time.Time) string {
	return value.UTC().Format("2006-01-02T15:04:05.000000Z")
}

var _ TimelineSource = (*Approvals[struct{ ID int64 }])(nil)

type pendingApproval struct {
	template *Action
	approval *boundApproval
	round    approvalRound
}

// PendingInboxItems is internal to the actions inbox source. It lists the pending
// requests for the resource's actions that the current user may decide or view, newest first.
func (a *Approvals[T]) PendingInboxItems(ctx *Context) ([]inbox.Approval, error) {
	if auth.ID(ctx) == "" {
		return nil, nil
	}
	// A nested resource's requests belong to a parent record, so only pages under it list them.
	nested := a.resource.parentRegistration() != nil
	if nested && !hasCurrentParent(ctx, a.resource) {
		return nil, nil
	}
	if allowed, err := a.resource.CanViewAny(ctx); err != nil || !allowed {
		return nil, err
	}
	var rows []pendingApproval
	for _, name := range slices.Sorted(maps.Keys(a.resource.actionRegistry)) {
		registered := a.resource.actionRegistry[name]
		// A child resource's requests belong to a parent record, which only its own pages identify.
		// A nested resource's own actions belong to the parent the request names.
		if registered.template.approval == nil || registered.approvals == nil || registered.approvals.bound == nil || registered.template.parentRelationship() != nil && !nested {
			continue
		}
		var rounds []approvalRound
		allowed, err := approvalAllows(func() (err error) {
			rounds, err = registered.approvals.bound.rounds.pending(ctx)
			return err
		})
		if err != nil {
			return nil, err
		}
		if !allowed {
			continue
		}
		for _, round := range rounds {
			rows = append(rows, pendingApproval{template: registered.template, approval: registered.approvals.bound, round: round})
		}
	}
	slices.SortFunc(rows, func(left, right pendingApproval) int {
		return cmp.Or(right.round.RequestedAt.Compare(left.round.RequestedAt), strings.Compare(right.round.ID, left.round.ID))
	})
	var items []inbox.Approval
	for _, row := range rows {
		item, err := a.inboxItem(ctx, row)
		if err != nil {
			return nil, err
		}
		if item != nil {
			items = append(items, *item)
		}
	}

	return items, nil
}

// inboxItem rechecks the round's records as deciding would, or returns nil when the user
// requested it or may neither decide nor view it.
func (a *Approvals[T]) inboxItem(ctx *Context, row pendingApproval) (*inbox.Approval, error) {
	approval, round := row.approval, row.round
	if requester, err := isRequester(ctx, round); err != nil || requester {
		return nil, err
	}
	snapshot, err := decodeApprovalSnapshot(round)
	if err != nil {
		return nil, err
	}
	var records []approvalRecord
	found, err := approvalAllows(func() (err error) {
		if records, err = approval.records(ctx, snapshot); err != nil {
			return err
		}

		return approval.checkTarget(ctx, round, snapshot, records[0].record)
	})
	if status := web.StatusOf(err); err != nil && status >= 400 && status < 500 {
		return nil, nil
	}
	if err != nil || !found {
		return nil, err
	}
	canDecide, err := inboxAllows(func() error { return approval.authorizeReview(ctx, snapshot, records) })
	if err != nil {
		return nil, err
	}
	if !canDecide {
		if visible, err := inboxAllows(func() error { return approval.authorizeView(ctx, snapshot, records) }); err != nil || !visible {
			return nil, err
		}
	}

	here := ctx
	var record *T
	if snapshot.Targets == nil {
		if record, _ = records[0].record.(*T); record != nil {
			here = recordContext(ctx, record)
		}
	}
	label := row.template.GetKey()
	value, expression, err := row.template.label.resolveProp(here)
	if err != nil {
		return nil, err
	}
	if text, ok := value.(string); ok && expression == nil {
		label = text
	}
	item := &inbox.Approval{ID: round.ID, CanDecide: canDecide, AppliedByReviewer: approval.definition.appliedByReviewer}
	switch {
	case snapshot.Targets != nil:
		item.Title = localization.Get(ctx, "filament-actions::approval.inbox.title_selection", "action", label)
	case record != nil:
		target, err := a.resource.recordTitle(here)
		if err != nil {
			return nil, err
		}
		item.Title = localization.Get(ctx, "filament-actions::approval.inbox.title", "action", label, "target", target)
	default:
		item.Title = localization.Get(ctx, "filament-actions::approval.inbox.title_without_record", "action", label)
	}
	requester := localization.Get(ctx, "filament-actions::approval.former_user")
	if name := participantName(ctx, &round.Requester); name != nil {
		requester = *name
	}
	// Name what's being decided, as the record's timeline does.
	description := "filament-actions::approval.decision_description"
	if round.isAgentRequest() {
		description = "filament-actions::approval.decision_description_agent"
	}
	item.Description = localization.Get(ctx, description, "action", label, "requester", requester)
	switch {
	case snapshot.Targets != nil:
		plural := a.resource.pluralLabel()
		if a.resource.titleCaseModelLabel {
			plural = str.Title(plural)
		}
		entry := inbox.Entry{Name: "requestRecords", Label: plural, Values: []string{}}
		for _, target := range records {
			if selected, _ := target.record.(*T); selected != nil {
				title, err := a.resource.recordTitle(recordContext(ctx, selected))
				if err != nil {
					return nil, err
				}
				entry.Values = append(entry.Values, title)
			}
		}
		item.Input = append(item.Input, entry)
	case record != nil:
		title, err := a.resource.recordTitle(here)
		if err != nil {
			return nil, err
		}
		item.Input = append(item.Input, inbox.Entry{Name: "requestRecords", Label: a.resource.titleCaseSingularLabel(), Value: title})
	}
	input, err := approval.visibleInput(ctx, snapshot, records, true)
	if err != nil {
		return nil, err
	}
	for _, name := range slices.Sorted(maps.Keys(input)) {
		label, found, err := row.template.approvalInputLabel(here, name)
		if err != nil {
			return nil, err
		}
		if !found {
			label = str.Headline(name)
		}
		value, err := approvalInboxValue(ctx, input[name])
		if err != nil {
			return nil, err
		}
		if original, changed := snapshot.Original[name]; changed {
			before, err := approvalInboxValue(ctx, original)
			if err != nil {
				return nil, err
			}
			// Isolate each value so the arrow follows the page's direction, as the timeline's `<bdi>` does.
			value = localization.Get(ctx, "filament-actions::approval.inbox.change", "original", "\u2068"+before+"\u2069", "value", "\u2068"+value+"\u2069")
		}
		item.Input = append(item.Input, inbox.Entry{Name: name, Label: label, Value: value})
	}
	if record != nil {
		if item.URL, err = a.resource.recordPageURL(ctx, record); err != nil {
			return nil, err
		}
	}
	id := round.ID
	// Decide as the record's timeline does, which rechecks self-review, the records and the decision permission.
	item.Decide = func(ctx context.Context, decision string, explanation any) error {
		status, text, err := approvalDecisionArguments{ID: id, Decision: decision, Explanation: explanation}.resolve(ctx)
		if err != nil {
			return err
		}

		return (&ApprovalRequest{ID: id, approval: approval}).decide(ctx, status, text)
	}

	return item, nil
}

// inboxAllows also treats a callback that aborts with 401, 403 or 404 as a denial, so one
// request can't break the whole inbox.
func inboxAllows(check func() error) (bool, error) {
	allowed, err := approvalAllows(check)
	if status := web.StatusOf(err); err != nil && (status == http.StatusUnauthorized || status == http.StatusForbidden || status == http.StatusNotFound) {
		return false, nil
	}

	return allowed, err
}

// approvalInboxValue shows a value as the record's timeline does. Numbers and structures
// keep their exact JSON, so the browser can't round a large integer.
func approvalInboxValue(ctx context.Context, value any) (string, error) {
	switch value := value.(type) {
	case nil:
		return localization.Get(ctx, "filament-schemas::components.timeline.values.not_set"), nil
	case string:
		if value == "" {
			return localization.Get(ctx, "filament-schemas::components.timeline.values.blank"), nil
		}

		return value, nil
	case bool:
		if value {
			return localization.Get(ctx, "filament-infolists::components.entries.icon.true"), nil
		}

		return localization.Get(ctx, "filament-infolists::components.entries.icon.false"), nil
	}
	var encoded bytes.Buffer
	encoder := json.NewEncoder(&encoded)
	encoder.SetEscapeHTML(false)
	err := encoder.Encode(value)

	return strings.TrimSuffix(encoded.String(), "\n"), err
}
