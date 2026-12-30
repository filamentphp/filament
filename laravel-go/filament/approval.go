package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/web"
)

// Approval requires a reviewer's decision before an action runs, or records a
// standalone decision. Neither of its checks authorizes the action itself.
type Approval struct {
	name                                string
	authorizeRequest, authorizeDecision approvalCallback
	authorizeView, authorizeDirectRun   approvalCallback
	requiredWhen                        approvalCondition
	appliedByReviewer                   bool
	sharedPanels                        []string
	fields                              []string
	numericFields                       []string
	reviewable                          []string
}

// ApprovalTarget is the key and the handler input that a request covers.
// Key is empty without a record.
type ApprovalTarget struct {
	Key   string
	Input map[string]any
}

type approvalCallback struct {
	record reflect.Type
	call   func(context.Context, any, ApprovalTarget) error
}

type approvalCondition struct {
	record, input reflect.Type
	call          func(context.Context, any, any) (bool, error)
}

// NewApproval returns an approval that denies every request and decision until
// AuthorizeRequestUsing and AuthorizeDecisionUsing allow them.
func NewApproval() *Approval { return &Approval{} }

// Name identifies a standalone approval. An action's approval uses the action's name.
func (a *Approval) Name(name string) *Approval {
	a.name = name

	return a
}

// SharedAcrossPanels lets panels with the same set of IDs review each other's requests.
// Only the originating panel can revise a request or run it as the requester.
func (a *Approval) SharedAcrossPanels(panels []string) *Approval {
	a.sharedPanels = slices.Clone(panels)
	slices.Sort(a.sharedPanels)
	a.sharedPanels = slices.Compact(a.sharedPanels)

	return a
}

// WithoutSharedPanels keeps requests in the panel where they were made.
func (a *Approval) WithoutSharedPanels() *Approval {
	a.sharedPanels = nil

	return a
}

// AuthorizeRequestUsing checks the requester for each record a request covers.
// The record is nil without a resource record.
func (a *Approval) AuthorizeRequestUsing[T any](authorize func(ctx context.Context, record *T, target ApprovalTarget) error) *Approval {
	a.authorizeRequest = newApprovalCallback(authorize, "AuthorizeRequestUsing")

	return a
}

// AuthorizeDecisionUsing checks the reviewer for each record a request covers.
func (a *Approval) AuthorizeDecisionUsing[T any](authorize func(ctx context.Context, record *T, target ApprovalTarget) error) *Approval {
	a.authorizeDecision = newApprovalCallback(authorize, "AuthorizeDecisionUsing")

	return a
}

// AppliedByReviewer lets the reviewer edit and apply the requested changes in one decision.
func (a *Approval) AppliedByReviewer(enabled bool) *Approval {
	a.appliedByReviewer = enabled

	return a
}

// AuthorizeViewUsing lets additional users see a request without deciding it.
func (a *Approval) AuthorizeViewUsing[T any](authorize func(ctx context.Context, record *T, target ApprovalTarget) error) *Approval {
	a.authorizeView = newApprovalCallback(authorize, "AuthorizeViewUsing")

	return a
}

// WithoutAuthorizeViewUsing removes additional access to view requests.
func (a *Approval) WithoutAuthorizeViewUsing() *Approval {
	a.authorizeView = approvalCallback{}

	return a
}

// AuthorizeDirectRunUsing allows a run without a request. A supplied approval is always checked.
func (a *Approval) AuthorizeDirectRunUsing[T any](authorize func(ctx context.Context, record *T, target ApprovalTarget) error) *Approval {
	a.authorizeDirectRun = newApprovalCallback(authorize, "AuthorizeDirectRunUsing")

	return a
}

// WithoutAuthorizeDirectRunUsing requires approval for every run again.
func (a *Approval) WithoutAuthorizeDirectRunUsing() *Approval {
	a.authorizeDirectRun = approvalCallback{}

	return a
}

// RequiredWhen requires review of submitted input even when direct access is allowed.
func (a *Approval) RequiredWhen[T, Input any](condition func(context.Context, *T, Input) (bool, error)) *Approval {
	if condition == nil {
		panic("filament: use WithoutRequiredWhen to remove the condition")
	}
	a.requiredWhen = approvalCondition{
		record: reflect.TypeFor[T](), input: reflect.TypeFor[Input](),
		call: func(ctx context.Context, record, input any) (bool, error) {
			typed, _ := record.(*T)
			data, ok := cloneValue(input).(Input)
			if !ok {
				return false, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.input_object"))
			}

			return condition(ctx, typed, data)
		},
	}

	return a
}

// WithoutRequiredWhen restores the direct run permission alone.
func (a *Approval) WithoutRequiredWhen() *Approval {
	a.requiredWhen = approvalCondition{}

	return a
}

// ReviewableInputs lists inputs that aren't resource attributes but reviewers may see.
func (a *Approval) ReviewableInputs(inputs []string) *Approval {
	a.reviewable = slices.Clone(inputs)

	return a
}

// Request records a standalone request for a decision on key and input.
func (a *Approval) Request(ctx context.Context, key any, input map[string]any) (*ApprovalRequest, error) {
	return a.request(ctx, key, input, nil)
}

// Revise starts another round for the same key, keeping the previous decision on record.
func (a *Approval) Revise(ctx context.Context, key any, input map[string]any, previous *ApprovalRequest) (*ApprovalRequest, error) {
	if previous == nil {
		return nil, errApprovalUnavailable(ctx)
	}

	return a.request(ctx, key, input, &previous.ID)
}

// Find returns a standalone request by ID without reading it.
func (a *Approval) Find(id string) *ApprovalRequest {
	return &ApprovalRequest{ID: id, approval: a.standalone()}
}

func (a *Approval) request(ctx context.Context, key any, input map[string]any, previousID *string) (*ApprovalRequest, error) {
	snapshot := approvalSnapshot{Input: input}
	if snapshot.Input == nil {
		snapshot.Input = map[string]any{}
	}
	if key == nil {
		return nil, errors.New("filament: a standalone approval request needs a key")
	}
	target, err := keys.Model(key)
	if err != nil {
		return nil, err
	}
	if strings.TrimSpace(target) == "" {
		return nil, errors.New("filament: a standalone approval request needs a key")
	}
	snapshot.Target = &target

	return a.standalone().request(ctx, snapshot, previousID)
}

func (a *Approval) standalone() *boundApproval {
	return &boundApproval{definition: a, rounds: approvalRounds{name: "review:" + a.name, sharedPanels: a.sharedPanels}, check: func(context.Context) error {
		if a.appliedByReviewer {
			return errors.New("filament: AppliedByReviewer requires a record action")
		}
		if a.name == "" {
			return errors.New("filament: a standalone approval needs a name")
		}

		return nil
	}}
}

func newApprovalCallback[T any](authorize func(context.Context, *T, ApprovalTarget) error, method string) approvalCallback {
	if authorize == nil {
		panic(fmt.Sprintf("filament: %s takes a callback, not nil", method))
	}

	return approvalCallback{record: reflect.TypeFor[T](), call: func(ctx context.Context, record any, target ApprovalTarget) error {
		typed, _ := record.(*T)

		return authorize(ctx, typed, target)
	}}
}

func (c approvalCallback) authorize(ctx context.Context, record any, target ApprovalTarget) error {
	if auth.ID(ctx) == "" {
		return auth.ErrUnauthenticated
	}
	if c.call == nil {
		return auth.Allow(false)
	}

	return c.call(ctx, record, target)
}

// ApprovalRequest is one round of review. A revision starts a new one.
type ApprovalRequest struct {
	ID        string
	approval  *boundApproval
	parentKey any
}

// Approve records the current user's approval. Only the first decision counts.
func (r *ApprovalRequest) Approve(ctx context.Context) error {
	return r.decide(ctx, "approved", nil)
}

// ApproveWithExplanation also records why.
func (r *ApprovalRequest) ApproveWithExplanation(ctx context.Context, explanation string) error {
	return r.decide(ctx, "approved", &explanation)
}

// Reject records the current user's rejection.
func (r *ApprovalRequest) Reject(ctx context.Context) error {
	return r.decide(ctx, "rejected", nil)
}

// RejectWithExplanation also records why.
func (r *ApprovalRequest) RejectWithExplanation(ctx context.Context, explanation string) error {
	return r.decide(ctx, "rejected", &explanation)
}

// RequestChanges asks the requester to revise the request.
func (r *ApprovalRequest) RequestChanges(ctx context.Context) error {
	return r.decide(ctx, "changesRequested", nil)
}

// RequestChangesWithExplanation also records what to change.
func (r *ApprovalRequest) RequestChangesWithExplanation(ctx context.Context, explanation string) error {
	return r.decide(ctx, "changesRequested", &explanation)
}

// Input returns the input the current reviewer may see. Inputs matching a
// resource attribute follow the reviewer's read access for every record.
// Other inputs are hidden unless ReviewableInputs lists them.
// In the originating panel, the requester may read their own input without the decision permission.
func (r *ApprovalRequest) Input(ctx context.Context) (map[string]any, error) {
	_, snapshot, records, err := r.load(ctx, true)
	if err != nil {
		return nil, err
	}

	return r.approval.visibleInput(ctx, snapshot, records, false)
}

// visibleInput filters the snapshot's input for the current user. Viewed
// records have already passed the resource's view checks.
func (b *boundApproval) visibleInput(ctx context.Context, snapshot approvalSnapshot, records []approvalRecord, viewed bool) (map[string]any, error) {
	visible := map[string]any{}
	attributes := map[string]bool{}
	if b.attributes != nil && len(records) > 0 && records[0].record != nil {
		names, err := b.attributes(ctx)
		if err != nil {
			return nil, err
		}
		for _, name := range names {
			attributes[name] = true
		}
		var readable []string
		for name := range snapshot.Input {
			if attributes[name] && (!b.definition.appliedByReviewer || slices.Contains(b.definition.fields, name)) {
				readable = append(readable, name)
			}
		}
		for _, record := range records {
			if readable, err = b.readable(ctx, record.record, readable, viewed); err != nil {
				return nil, err
			}
		}
		for _, name := range readable {
			visible[name] = snapshot.Input[name]
		}
	}
	if b.definition.appliedByReviewer {
		return visible, nil
	}
	for _, name := range b.definition.reviewable {
		if value, ok := snapshot.Input[name]; ok && !attributes[name] {
			visible[name] = value
		}
	}

	return visible, nil
}

// ApprovalStatus is where a round's review stands.
type ApprovalStatus string

// A round starts pending and takes one decision.
const (
	ApprovalPending          ApprovalStatus = "pending"
	ApprovalApproved         ApprovalStatus = "approved"
	ApprovalRejected         ApprovalStatus = "rejected"
	ApprovalChangesRequested ApprovalStatus = "changesRequested"
)

// ApprovalDecision is the decision on one round.
type ApprovalDecision struct {
	RequesterID string
	ReviewerID  *string
	Status      ApprovalStatus
	Explanation *string
	DecidedAt   *time.Time
	// Superseded reports whether a later round replaced this one.
	Superseded bool
}

// Decision returns the round's decision to anyone who can see the request.
func (r *ApprovalRequest) Decision(ctx context.Context) (ApprovalDecision, error) {
	row, _, _, err := r.load(ctx, true)
	if err != nil {
		return ApprovalDecision{}, err
	}
	_, requester, err := participantIdentity(ctx, row.Requester)
	if err != nil {
		return ApprovalDecision{}, err
	}
	var reviewer *string
	if row.Reviewer != nil {
		_, id, err := participantIdentity(ctx, *row.Reviewer)
		if err != nil {
			return ApprovalDecision{}, err
		}
		reviewer = &id
	}

	return ApprovalDecision{
		RequesterID: requester, ReviewerID: reviewer,
		Status: ApprovalStatus(*cmp.Or(row.Decision, new("pending"))), Explanation: row.Explanation, DecidedAt: row.DecidedAt,
		Superseded: row.SupersededAt != nil,
	}, nil
}

func (r *ApprovalRequest) decide(ctx context.Context, decision string, explanation *string) error {
	if _, _, _, err := r.load(ctx, false); err != nil {
		return err
	}

	return r.approval.recordDecision(r.context(ctx), r.ID, decision, explanation)
}

func (r *ApprovalRequest) context(ctx context.Context) context.Context {
	if r.parentKey != nil {
		return context.WithValue(ctx, r.approval.rounds.parent, r.parentKey)
	}

	return ctx
}

func (b *boundApproval) recordDecision(ctx context.Context, id, decision string, explanation *string) error {
	if decision == "approved" && b.definition.appliedByReviewer {
		return errApprovalUnavailable(ctx)
	}

	return b.rounds.decide(ctx, id, decision, explanation, nil)
}

// load reads the round and its records. Deciding needs someone other than the
// requester with the decision permission. Only in the originating panel can
// the requester read the input without view or decision permission.
func (r *ApprovalRequest) load(ctx context.Context, reading bool) (approvalRound, approvalSnapshot, []approvalRecord, error) {
	if r.approval == nil {
		return approvalRound{}, approvalSnapshot{}, nil, errors.New("filament: this action does not require approval")
	}
	ctx = r.context(ctx)
	if err := r.approval.check(ctx); err != nil {
		return approvalRound{}, approvalSnapshot{}, nil, err
	}
	row, err := r.approval.rounds.get(ctx, r.ID, false)
	if err != nil {
		return row, approvalSnapshot{}, nil, err
	}
	snapshot, err := decodeApprovalSnapshot(row)
	if err != nil {
		return row, snapshot, nil, err
	}
	requester, err := isRequester(ctx, row)
	if err != nil {
		return row, snapshot, nil, err
	}
	// A request needs someone other than the requester to decide it, even when they could do both.
	if requester && !reading {
		return row, snapshot, nil, auth.Deny(localization.Get(ctx, "filament-actions::approval.errors.self_review"))
	}
	records, err := r.approval.records(ctx, snapshot)
	if err != nil {
		return row, snapshot, nil, err
	}
	if err := r.approval.checkTarget(ctx, row, snapshot, records[0].record); err != nil {
		return row, snapshot, nil, err
	}
	if requester && row.Origin == approvalOrigin(ctx) {
		return row, snapshot, records, nil
	}

	err = r.approval.authorizeReview(ctx, snapshot, records)
	if reading && err != nil && r.approval.definition.authorizeView.call != nil {
		if _, denied := errors.AsType[*auth.Denial](err); denied {
			err = r.approval.authorizeView(ctx, snapshot, records)
		}
	}

	return row, snapshot, records, err
}

func (b *boundApproval) authorizeView(ctx context.Context, snapshot approvalSnapshot, records []approvalRecord) error {
	for _, record := range records {
		if err := b.definition.authorizeView.authorize(ctx, record.record, ApprovalTarget{Key: record.key, Input: snapshot.Input}); err != nil {
			return err
		}
	}

	return nil
}

func (b *boundApproval) authorizeReview(ctx context.Context, snapshot approvalSnapshot, records []approvalRecord) error {
	for _, record := range records {
		if err := b.definition.authorizeDecision.authorize(ctx, record.record, ApprovalTarget{Key: record.key, Input: snapshot.Input}); err != nil {
			return err
		}
	}

	return nil
}

// RequiresApproval requires an approved round unless direct access is explicitly granted. Set it on the
// definition before the handler.
func (a *Action) RequiresApproval(approval *Approval) *Action {
	if a.isRegistered != nil || approval == nil {
		panic("filament: set RequiresApproval on the action definition with an approval")
	}
	if approval.name != "" {
		panic("filament: an action's approval uses the action's name, so remove `Name()` from the approval.")
	}
	a.approval = new(*approval)
	a.approval.reviewable = slices.Clone(approval.reviewable)

	return a
}

// approvalInputLabel returns the label of the action form's field named name
// at the top level of its input, if it has one.
func (a *Action) approvalInputLabel(ctx *Context, name string) (string, bool, error) {
	schema := a.getActionSchema()
	if schema == nil || schema.dynamic() {
		return "", false, nil
	}

	for _, field := range inputFields(schema.value) {
		if field.base().name == name {
			label, err := field.base().label.resolve(ctx, nil)

			return label, err == nil, err
		}
	}

	return "", false, nil
}

// inputFields returns the fields at the top level of a form's input, in order.
func inputFields(schema *Schema) []Field {
	if schema == nil {
		return nil
	}
	var fields []Field
	for _, component := range schema.components {
		if field, ok := component.(Field); ok {
			fields = append(fields, field)

			continue
		}
		// Layout components such as sections and grids don't add to the input's path.
		settings := settingsOf(component)
		if settings == nil || settings.statePath != "" || settings.schema.dynamic() {
			continue
		}
		child, _ := settings.schema.Value()
		fields = append(fields, inputFields(child)...)
	}

	return fields
}

// WithoutApproval removes the approval requirement.
func (a *Action) WithoutApproval() *Action {
	if a.isRegistered != nil {
		panic("filament: set WithoutApproval on the action definition, not a copy from actions.Lookup")
	}
	a.approval = nil

	return a
}

// boundApproval is an approval in the scope of one registered action and resource.
type boundApproval struct {
	definition *Approval
	template   *Action
	rounds     approvalRounds
	check      func(context.Context) error
	// find resolves a key through the scoped query and its view check. It is nil without records.
	find func(ctx context.Context, key string) (any, error)
	// view checks that the current user may still view a locked record. It is nil without records.
	view func(ctx context.Context, record any) error
	// identity is the shared record identity that a single-record round stores as its target.
	identity func(ctx context.Context, record any) (string, error)
	// panels are those the source is registered on, for attributing a run outside a panel.
	panels     func() []*Panel
	attributes func(context.Context) ([]string, error)
	// readable keeps the names the current user may read on record, after its view checks unless viewed.
	readable func(ctx context.Context, record any, names []string, viewed bool) ([]string, error)
}

type approvalRecord struct {
	key    string
	record any
}

func bindApproval[T any](template *Action, resource *Resource[T]) *boundApproval {
	approval := template.approval
	if approval == nil {
		return nil
	}
	for _, callback := range []approvalCallback{approval.authorizeRequest, approval.authorizeDecision, approval.authorizeView, approval.authorizeDirectRun} {
		if callback.record != nil && callback.record != reflect.TypeFor[T]() {
			panic(fmt.Sprintf("filament: approval callbacks for %q must take %v", template.GetKey(), reflect.TypeFor[T]()))
		}
	}
	if condition := approval.requiredWhen; condition.record != nil && condition.record != reflect.TypeFor[T]() {
		panic(fmt.Sprintf("filament: RequiredWhen for %q must take %v", template.GetKey(), reflect.TypeFor[T]()))
	}

	prefix := "action:"
	if approval.appliedByReviewer {
		prefix = "edit:"
	} else if template.bulkHandler != "" {
		prefix = "bulk:"
	}

	return &boundApproval{
		definition: approval,
		template:   template,
		rounds:     approvalRounds{name: prefix + template.GetKey(), source: resource, sharedPanels: approval.sharedPanels, parent: template.parentRelationship()},
		check:      func(ctx context.Context) error { return checkAction(ctx, resource, template) },
		identity:   func(ctx context.Context, record any) (string, error) { return history.Identity(ctx, record.(*T)) },
		panels:     resource.resourcePanels,
		find: func(ctx context.Context, key string) (any, error) {
			if err := resource.AuthorizeViewAny(ctx); err != nil {
				return nil, err
			}
			record, err := resource.findModel(ctx, key, false)
			if err != nil {
				return nil, err
			}
			if parent := template.parentRelationship(); parent != nil {
				if err := parent.check(ctx, &record, false); err != nil {
					return nil, err
				}
			}

			return &record, resource.AuthorizeView(ctx, &record)
		},
		view: func(ctx context.Context, record any) error {
			if err := resource.AuthorizeViewAny(ctx); err != nil {
				return err
			}
			if typed, _ := record.(*T); typed != nil {
				return resource.AuthorizeView(ctx, typed)
			}

			return nil
		},
		attributes: func(ctx context.Context) ([]string, error) {
			var names []string
			var definitions []ResourceAttribute
			if resource.attributes != nil {
				var err error
				if definitions, err = resource.attributes(ctx); err != nil {
					return nil, err
				}
			} else if resource.table != nil {
				definitions = resource.table.boundAttributes()
			}
			for _, definition := range definitions {
				members, _, err := definition.members(ctx, true)
				if err != nil {
					return nil, err
				}
				for _, attribute := range members {
					names = append(names, attribute.name)
				}
			}

			return names, nil
		},
		readable: func(ctx context.Context, record any, names []string, viewed bool) ([]string, error) {
			if len(names) == 0 {
				return nil, nil
			}
			if !viewed {
				if allowed, err := resource.CanViewAny(ctx); err != nil || !allowed {
					return nil, err
				}
				if allowed, err := resource.CanView(ctx, record.(*T)); err != nil || !allowed {
					return nil, err
				}
			}
			attributes, err := resource.readableAttributes(ctx, names)
			readable := make([]string, 0, len(attributes))
			for _, attribute := range attributes {
				if allowed, err := resourceAllowed(attribute.ViewAuthorization(ctx, record)); err != nil {
					return nil, err
				} else if !allowed {
					continue
				}
				readable = append(readable, attribute.name)
			}

			return readable, err
		},
	}
}

func bindKeylessApproval(template *Action, source ActionSource) *boundApproval {
	if template.approval == nil {
		return nil
	}
	panels := func() []*Panel { return nil }
	switch source := source.(type) {
	case ResourceReader:
		panels = source.resourcePanels
	case *Panel:
		panels = func() []*Panel { return []*Panel{source} }
	}

	return &boundApproval{
		definition: template.approval,
		template:   template,
		rounds:     approvalRounds{name: "action:" + template.GetKey(), source: source, sharedPanels: template.approval.sharedPanels, keyless: true},
		check:      func(ctx context.Context) error { return checkAction(ctx, source, template) },
		panels:     panels,
	}
}

// prepare checks an approved, current round outside the write. A refusal consumes nothing.
func (b *boundApproval) prepare(ctx context.Context, id string, snapshot approvalSnapshot) (*approvedRun, error) {
	if b.definition.appliedByReviewer {
		return nil, errApprovalUnavailable(ctx)
	}
	if err := b.check(ctx); err != nil {
		return nil, err
	}
	if id == "" {
		return nil, errApprovalRequired(ctx)
	}
	if err := b.checkRound(ctx, id, &snapshot, false, nil); err != nil {
		return nil, err
	}

	return &approvedRun{approval: b, id: id, snapshot: snapshot}, nil
}

// prepareTarget checks the round for one target. Without input, the API input
// is compared after it is mapped under the lock.
func (b *boundApproval) prepareTarget(ctx context.Context, id string, target *string, input any, identifier *string) (*approvedRun, error) {
	snapshot := approvalSnapshot{Target: target, ReadIdentifier: identifier}
	if input == nil {
		stored, err := b.rounds.snapshot(ctx, id)
		if err != nil {
			return nil, err
		}
		snapshot.Input = stored.Input
		if identifier == nil {
			snapshot.ReadIdentifier = stored.ReadIdentifier
		}
	} else {
		var err error
		if snapshot.Input, err = approvalInput(ctx, input); err != nil {
			return nil, err
		}
	}

	return b.prepare(ctx, id, snapshot)
}

// recheck confirms that a stored result's round still authorizes the requester.
func (b *boundApproval) recheck(ctx context.Context, id, key string) error {
	if id == "" {
		return b.checkDirect(ctx, key)
	}
	if err := b.checkRound(ctx, id, nil, false, nil); err != nil {
		return err
	}
	snapshot, err := b.rounds.snapshot(ctx, id)
	if err != nil {
		return err
	}
	record, err := b.target(ctx, key)
	if err != nil {
		return err
	}

	return b.authorizeRequest(ctx, record, key, snapshot.Input)
}

func (b *boundApproval) target(ctx context.Context, key string) (any, error) {
	if b.find == nil || key == "" {
		return nil, nil
	}

	return b.find(ctx, key)
}

func (b *boundApproval) records(ctx context.Context, snapshot approvalSnapshot) ([]approvalRecord, error) {
	var targets []string
	switch {
	case snapshot.Targets != nil:
		// Every check loops over the records, so an empty selection would pass them all.
		if len(snapshot.Targets) == 0 {
			return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.no_records"))
		}
		for _, target := range snapshot.Targets {
			targets = append(targets, *target[0])
		}
	case snapshot.Target != nil:
		targets = []string{*snapshot.Target}
	default:
		return []approvalRecord{{}}, nil
	}
	records := make([]approvalRecord, 0, len(targets))
	for _, key := range targets {
		record, err := b.target(ctx, key)
		if err != nil {
			return nil, err
		}
		records = append(records, approvalRecord{key: key, record: record})
	}

	return records, nil
}

// openRequest returns the ID of the requester's open round for the record with key, or "" without a record.
func (b *boundApproval) openRequest(ctx context.Context, key any) (string, error) {
	if key == nil || b.find == nil {
		return "", nil
	}
	target, err := keys.Model(key)
	if err != nil {
		return "", err
	}
	record, err := b.find(ctx, target)
	if err != nil {
		return "", err
	}
	identity, err := b.identity(ctx, record)
	if err != nil {
		return "", err
	}

	return b.rounds.openFor(ctx, identity)
}

func (b *boundApproval) authorizeRequest(ctx context.Context, record any, key string, input map[string]any) error {
	return b.definition.authorizeRequest.authorize(ctx, record, ApprovalTarget{Key: key, Input: input})
}

func (b *boundApproval) request(ctx context.Context, snapshot approvalSnapshot, previousID *string) (*ApprovalRequest, error) {
	if err := b.check(ctx); err != nil {
		return nil, err
	}
	records, err := b.records(ctx, snapshot)
	if err != nil {
		return nil, err
	}
	if b.definition.appliedByReviewer {
		if snapshot.Target == nil || snapshot.ReadIdentifier != nil || records[0].record == nil {
			return nil, errApprovalUnavailable(ctx)
		}
		if err := b.captureChanges(ctx, records[0].record, &snapshot); err != nil {
			return nil, err
		}
	}
	for _, record := range records {
		if err := b.authorizeRequest(ctx, record.record, record.key, snapshot.Input); err != nil {
			return nil, err
		}
	}
	target, err := b.roundTarget(ctx, snapshot, records[0].record)
	if err != nil {
		return nil, err
	}
	id, err := b.rounds.request(ctx, snapshot, target, previousID)
	if err != nil {
		return nil, err
	}

	request := &ApprovalRequest{ID: id, approval: b}
	if b.rounds.parent != nil {
		request.parentKey = ctx.Value(b.rounds.parent)
	}

	return request, nil
}

// A bulk round has no single target, and a standalone round uses the supplied key.
func (b *boundApproval) roundTarget(ctx context.Context, snapshot approvalSnapshot, record any) (*string, error) {
	if snapshot.Targets != nil {
		return nil, nil
	}
	if b.identity == nil || snapshot.Target == nil {
		return snapshot.Target, nil
	}
	if record == nil {
		return nil, auth.DenyAsNotFound()
	}
	identity, err := b.identity(ctx, record)

	return &identity, err
}

func (b *boundApproval) checkTarget(ctx context.Context, row approvalRound, snapshot approvalSnapshot, record any) error {
	target, err := b.roundTarget(ctx, snapshot, record)
	if err != nil {
		return err
	}
	if !reflect.DeepEqual(target, row.Target) {
		return auth.DenyAsNotFound()
	}

	return nil
}

// A handler can also return a conflict, without implying that approval stopped the run.
var errApprovalConflict = errors.New("filament: approval conflict")

func approvalConflict(message string) error {
	return &web.Error{Status: http.StatusConflict, Message: message, Err: errApprovalConflict}
}

func errApprovalRequired(ctx context.Context) error {
	return approvalConflict(localization.Get(ctx, "filament-actions::approval.errors.required"))
}

func errApprovalUnavailable(ctx context.Context) error {
	return approvalConflict(localization.Get(ctx, "filament-actions::approval.errors.unavailable"))
}

func errApprovalNotRequired(ctx context.Context) error {
	return web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-actions::approval.errors.not_required"))
}
