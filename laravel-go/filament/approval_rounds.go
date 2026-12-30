package filament

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"reflect"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/schema"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

const approvalRoundsTable = "filament_approval_rounds"

var approvalRefusals = map[string]string{
	"rejected":         "filament-actions::approval.errors.rejected",
	"changesRequested": "filament-actions::approval.errors.changes_requested",
}

var approvalIDPattern = regexp.MustCompile(`^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$`)

// ApprovalRoundsMigration keeps every round, including superseded ones.
func ApprovalRoundsMigration() db.Migration {
	return db.Migration{Name: "2026_12_22_000000_create_filament_approval_rounds", Run: func(ctx context.Context) error {
		return schema.Create(ctx, approvalRoundsTable, func(table *schema.Blueprint) {
			table.UUID("id").Primary()
			table.Char("scope").Length(64)
			table.String("origin").Default("")
			table.String("target").Nullable()
			table.UUID("previous_id").Nullable()
			table.Text("requester")
			table.Text("agent").Nullable()
			table.LongText("snapshot")
			table.Timestamp("requested_at")
			table.Timestamp("superseded_at").Nullable()
			table.Text("reviewer").Nullable()
			table.String("decision").Nullable()
			table.Timestamp("decided_at").Nullable()
			table.Text("explanation").Nullable()
			table.LongText("reviewed").Nullable()
			table.String("outcome").Nullable()
			table.Index("scope", "target", "requested_at")
		})
	}}
}

// approvalSnapshot is what a round approves. Bulk rounds freeze each key with its read identifier.
type approvalSnapshot struct {
	Target         *string        `json:"target"`
	Targets        [][2]*string   `json:"targets"`
	Input          map[string]any `json:"input"`
	ReadIdentifier *string        `json:"readIdentifier"`
	Original       map[string]any `json:"original,omitempty"`
	RecoveryOf     string         `json:"recoveryOf,omitempty"`
	Fingerprint    string         `json:"fingerprint,omitempty"`
}

type approvalRound struct {
	ID, Origin, Requester, Snapshot string
	Agent, Target                   *string
	Reviewer, Decision              *string
	Explanation, Outcome, Reviewed  *string
	RequestedAt                     time.Time
	SupersededAt, DecidedAt         *time.Time
}

// approvalAgentKey marks the requests a delegated task makes on the requester's behalf with the agent's name.
type approvalAgentKey struct{}

// isAgentRequest reports whether an agent made the request on the requester's behalf.
func (r approvalRound) isAgentRequest() bool { return r.Agent != nil }

// approvalRounds stores the rounds of one approval within its panels, tenant and resource.
type approvalRounds struct {
	name         string
	source       ActionSource
	parent       *parentRelationship
	sharedPanels []string
	keyless      bool
}

// A handle from another panel must not bring its registration's permissions with it.
func (r approvalRounds) checkRegistration(panel *Panel) error {
	if panel == nil || r.source == nil {
		return nil
	}
	if resource, ok := r.source.(ResourceReader); ok {
		if panel.resources[resource.resourceSlug()] != resource {
			return auth.DenyAsNotFound()
		}
	} else if r.source != panel {
		return auth.DenyAsNotFound()
	}

	return nil
}

func (r approvalRounds) scope(ctx context.Context) (string, error) {
	panel := approvalPanel(ctx)
	if err := r.checkRegistration(panel); err != nil {
		return "", err
	}
	origin, tenant, err := recordScope(ctx)
	if err != nil {
		return "", err
	}
	var tenantScope []string
	if identified, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok {
		tenantScope = []string{receiptModelTable(identified.record), tenant}
	}
	var slug string
	var model []string
	resource, _ := r.source.(ResourceReader)
	if resource != nil {
		slug = resource.resourceSlug()
		// Bulk rounds store keys rather than individual logical record identities.
		model, err = subjects.ModelIdentity(ctx, resource.resourceModel(), "")
		if err != nil {
			return "", err
		}
	}
	if r.parent != nil {
		identity, err := r.parent.identity(ctx)
		if err != nil {
			return "", err
		}
		model = append(model, identity)
	}
	// Without a typed login the panel can't establish a common user identity.
	if panel == nil || !slices.Contains(r.sharedPanels, origin) || panel.auth == nil {
		return receiptHash([]any{origin, tenantScope, slug, model, r.keyless}, r.name)
	}

	if panel.HasTenancy() {
		if tenantScope == nil {
			return "", auth.DenyAsNotFound()
		}
		tenantScope = append(tenantScope, panel.tenancy.model.PkgPath(), panel.tenancy.model.Name())
	}
	principal, err := receiptRequester(ctx, panel.auth)
	if err != nil {
		return "", err
	}
	user := reflect.TypeOf(principal).Elem()
	shared := []any{r.sharedPanels, user.PkgPath(), user.Name(), receiptModelTable(principal)}

	return receiptHash([]any{shared, tenantScope, slug, model, r.keyless}, r.name)
}

func (r approvalRounds) query(ctx context.Context) (*db.Query, error) {
	scope, err := r.scope(ctx)
	if err != nil {
		return nil, err
	}

	// tenantquery:allow db.Table: Every round is scoped by panel, verified tenant and review definition.
	return db.Table(approvalRoundsTable).WhereEq("scope", scope), nil
}

func (r approvalRounds) get(ctx context.Context, id string, lock bool) (approvalRound, error) {
	if !approvalIDPattern.MatchString(id) {
		return approvalRound{}, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	query, err := r.query(ctx)
	if err != nil {
		return approvalRound{}, err
	}
	query = query.WhereEq("id", id)
	if lock {
		query = query.LockForUpdate()
	}

	return query.First[approvalRound](db.Writer(ctx))
}

// forTarget returns a target's rounds, newest first, before an optional (requested_at, id) cursor.
func (r approvalRounds) forTarget(ctx context.Context, target string, limit int, before *approvalCursor) ([]approvalRound, error) {
	query, err := r.query(ctx)
	if err != nil {
		return nil, err
	}
	query = query.WhereEq("target", target).OrderByDesc("requested_at").OrderByDesc("id").Limit(limit)
	if before != nil {
		query = query.WhereGroup(func(query *db.Query) *db.Query {
			return query.Where("requested_at", "<", before.RequestedAt).OrWhereGroup(func(query *db.Query) *db.Query {
				return query.WhereEq("requested_at", before.RequestedAt).Where("id", "<", before.ID)
			})
		})
	}

	return query.Get[approvalRound](db.Writer(ctx))
}

// pending returns the undecided rounds that no later round replaced, newest first.
func (r approvalRounds) pending(ctx context.Context) ([]approvalRound, error) {
	query, err := r.query(ctx)
	if err != nil {
		return nil, err
	}

	return query.WhereNull("decision").WhereNull("superseded_at").OrderByDesc("requested_at").OrderByDesc("id").Get[approvalRound](db.Writer(ctx))
}

// isRequester reports whether the current user requested the round.
func isRequester(ctx context.Context, row approvalRound) (bool, error) {
	if auth.ID(ctx) == "" {
		return false, nil
	}
	participant, err := approvalParticipant(ctx)

	return err == nil && row.Requester == participant, err
}

func (r approvalRounds) snapshot(ctx context.Context, id string) (approvalSnapshot, error) {
	row, err := r.get(ctx, id, false)
	if err != nil {
		return approvalSnapshot{}, err
	}

	return decodeApprovalSnapshot(row)
}

func decodeApprovalSnapshot(row approvalRound) (approvalSnapshot, error) {
	var snapshot approvalSnapshot
	decoder := json.NewDecoder(strings.NewReader(row.Snapshot))
	decoder.UseNumber()

	return snapshot, decoder.Decode(&snapshot)
}

func (r approvalRounds) request(ctx context.Context, snapshot approvalSnapshot, target, previous *string) (string, error) {
	requester, err := approvalParticipant(ctx)
	if err != nil {
		return "", err
	}
	encoded, err := canonicalJSON(snapshot)
	if err != nil {
		return "", err
	}
	scope, err := r.scope(ctx)
	if err != nil {
		return "", err
	}
	id := str.UUID()
	now := time.Now()
	var agent *string
	if name, ok := ctx.Value(approvalAgentKey{}).(string); ok {
		agent = &name
	}

	return id, db.Transaction(ctx, func(ctx context.Context) error {
		if previous != nil {
			query, err := r.query(ctx)
			if err != nil {
				return err
			}
			// Bulk rounds have no timeline target. Match the frozen keys, allowing a fresher read of each one.
			if target == nil {
				stored, err := r.snapshot(ctx, *previous)
				if err != nil {
					return err
				}
				if !slices.EqualFunc(stored.Targets, snapshot.Targets, func(old, current [2]*string) bool { return *old[0] == *current[0] }) {
					return web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-actions::approval.errors.cannot_revise"))
				}
			}
			query = query.WhereEq("id", *previous).WhereEq("origin", approvalOrigin(ctx)).WhereEq("requester", requester).WhereNull("superseded_at").WhereNull("outcome")
			if target == nil {
				query = query.WhereNull("target")
			} else {
				query = query.WhereEq("target", *target)
			}
			changed, err := query.Update(ctx, db.Values{"superseded_at": now})
			if err != nil {
				return err
			}
			if changed != 1 {
				return web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-actions::approval.errors.cannot_revise"))
			}
		}

		// tenantquery:allow db.Table: The scope column holds the verified panel, tenant and definition.
		return db.Table(approvalRoundsTable).Insert(ctx, db.Values{
			"id": id, "scope": scope, "origin": approvalOrigin(ctx), "target": target, "previous_id": previous, "requester": requester,
			"agent": agent, "snapshot": string(encoded), "requested_at": now,
		})
	})
}

// openFor returns the ID of the requester's newest round on target that hasn't run and isn't superseded, or "".
func (r approvalRounds) openFor(ctx context.Context, target string) (string, error) {
	requester, err := approvalParticipant(ctx)
	if err != nil {
		return "", err
	}
	query, err := r.query(ctx)
	if err != nil {
		return "", err
	}
	ids, err := query.WhereEq("target", target).WhereEq("origin", approvalOrigin(ctx)).WhereEq("requester", requester).WhereNull("superseded_at").WhereNull("outcome").
		OrderByDesc("requested_at").OrderByDesc("id").Limit(1).Pluck[string](db.Writer(ctx), "id")
	if err != nil || len(ids) == 0 {
		return "", err
	}

	return ids[0], nil
}

func (r approvalRounds) decide(ctx context.Context, id, decision string, explanation *string, reviewed map[string]any) error {
	reviewer, err := approvalParticipant(ctx)
	if err != nil {
		return err
	}
	query, err := r.query(ctx)
	if err != nil {
		return err
	}
	values := db.Values{
		"reviewer": reviewer, "decision": decision, "explanation": explanation, "decided_at": time.Now(),
	}
	if reviewed != nil {
		encoded, err := canonicalJSON(reviewed)
		if err != nil {
			return err
		}
		values["reviewed"], values["outcome"] = string(encoded), "unknown"
	}
	changed, err := query.WhereEq("id", id).WhereNull("superseded_at").WhereNull("decision").Update(ctx, values)
	if err == nil && changed != 1 {
		return web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-actions::approval.errors.not_awaiting_review"))
	}

	return err
}

// checkRound confirms that the requester may use an approved, current round, and
// when snapshot is set, that it covers exactly this execution.
func (b *boundApproval) checkRound(ctx context.Context, id string, snapshot *approvalSnapshot, lock bool, record any) error {
	row, err := b.rounds.get(ctx, id, lock)
	if err != nil {
		return err
	}
	requester, err := approvalParticipant(ctx)
	if err != nil {
		return err
	}
	if row.Origin != approvalOrigin(ctx) || row.Requester != requester {
		return auth.Allow(false)
	}
	if row.SupersededAt != nil {
		return approvalConflict(localization.Get(ctx, "filament-actions::approval.errors.superseded"))
	}
	if decision := cmp.Or(row.Decision, new("")); *decision != "approved" {
		return approvalConflict(localization.Get(ctx, cmp.Or(approvalRefusals[*decision], "filament-actions::approval.errors.pending")))
	}
	if snapshot == nil {
		return nil
	}
	encoded, err := canonicalJSON(*snapshot)
	if err != nil {
		return err
	}
	if string(encoded) != row.Snapshot {
		if lock && snapshot.Targets != nil {
			return auth.Deny(localization.Get(ctx, "filament-actions::approval.errors.changed"))
		}

		return approvalConflict(localization.Get(ctx, "filament-actions::approval.errors.changed"))
	}
	if lock {
		return b.checkTarget(ctx, row, *snapshot, record)
	}

	return nil
}

func (r approvalRounds) reserve(ctx context.Context, id string) error {
	requester, err := approvalParticipant(ctx)
	if err != nil {
		return err
	}
	query, err := r.query(ctx)
	if err != nil {
		return err
	}
	changed, err := query.WhereEq("id", id).WhereEq("origin", approvalOrigin(ctx)).WhereEq("requester", requester).WhereNull("superseded_at").
		WhereEq("decision", "approved").WhereNull("outcome").Update(ctx, db.Values{"outcome": "unknown"})
	if err == nil && changed != 1 {
		return errApprovalUnavailable(ctx)
	}

	return err
}

// finish records the outcome of a reserved round. A nil outcome releases a round that nothing used.
func (r approvalRounds) finish(ctx context.Context, id string, outcome *string) error {
	query, err := r.query(ctx)
	if err != nil {
		return err
	}
	_, err = query.WhereEq("id", id).WhereEq("outcome", "unknown").Update(ctx, db.Values{"outcome": outcome})

	return err
}

func approvalParticipant(ctx context.Context) (string, error) {
	id := auth.ID(ctx)
	if strings.TrimSpace(id) == "" {
		return "", auth.ErrUnauthenticated
	}
	panel := approvalPanel(ctx)
	userType := ""
	if panel != nil && panel.auth != nil {
		principal, err := receiptRequester(ctx, panel.auth)
		if err != nil {
			return "", err
		}
		userType = receiptModelTable(principal)
	}
	encoded, err := canonicalJSON([]string{userType, id})

	return string(encoded), err
}

func approvalOrigin(ctx context.Context) string {
	if panel := approvalPanel(ctx); panel != nil {
		return panel.id
	}

	return ""
}

func approvalPanel(ctx context.Context) *Panel {
	var panel *Panel
	memo := memoOf(ctx)
	for memo != nil && memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	if memo != nil {
		panel = memo.panel
	}
	if tenant, _ := ctx.Value(tenantKey{}).(*identifiedTenant); tenant != nil {
		panel = tenant.panel
	}

	return panel
}

// performer returns the signed-in user whose approved run record history attributes: the
// current panel's, or one the source is registered on. It is nil when no panel knows the user's type.
func (b *boundApproval) performer(ctx context.Context) any {
	var panels []*Panel
	if b.panels != nil {
		panels = b.panels()
	}
	if panel := approvalPanel(ctx); panel != nil {
		panels = []*Panel{panel}
	}
	for _, panel := range panels {
		if panel.auth == nil {
			continue
		}
		if user, err := receiptRequester(ctx, panel.auth); err == nil && !reflect.ValueOf(user).IsNil() {
			return user
		}
	}

	return nil
}

func participantIdentity(ctx context.Context, participant string) (table, id string, err error) {
	var identity []string
	if json.Unmarshal([]byte(participant), &identity) != nil || len(identity) != 2 || identity[1] == "" {
		return "", "", errApprovalUnavailable(ctx)
	}

	return identity[0], identity[1], nil
}

// participantName returns a stored requester's or reviewer's display name, or nil when they no longer exist.
func participantName(ctx context.Context, participant *string) *string {
	panel := approvalPanel(ctx)
	if participant == nil || panel == nil || panel.auth == nil {
		return nil
	}
	table, id, err := participantIdentity(ctx, *participant)
	if err != nil {
		return nil
	}

	return panel.auth.userName(ctx, table, id)
}

// approvalInput is the handler input as the JSON object a round stores.
func approvalInput(ctx context.Context, value any) (map[string]any, error) {
	raw, err := json.Marshal(value)
	if err != nil {
		return nil, err
	}
	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()
	var input map[string]any
	if err := decoder.Decode(&input); err != nil {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.input_object"))
	}
	if input == nil {
		input = map[string]any{}
	}

	return input, nil
}

type approvedRunKey struct{}

type approvedMark struct {
	template  *Action
	used      bool
	id        string
	performer any
}

// checkApprovedRun keeps an approval-required handler unreachable without a
// round checked inside this write. One check covers one call. The returned
// context attributes the handler's writes in record history to the round
// until end is called, unless the caller started its own change.
func checkApprovedRun(ctx context.Context, template *Action) (attributed context.Context, end func(), err error) {
	mark, _ := ctx.Value(approvedRunKey{}).(*approvedMark)
	if mark == nil || mark.template != template || mark.used {
		return ctx, func() {}, errApprovalRequired(ctx)
	}
	mark.used = true
	if mark.id == "" {
		return ctx, func() {}, nil
	}
	attributed, end = history.WithApproval(ctx, mark.performer, mark.id)

	return attributed, end, nil
}

// approvedRun is one execution that an approved round authorizes.
type approvedRun struct {
	approval *boundApproval
	id       string
	direct   bool
	snapshot approvalSnapshot
	started  bool
}

// authorize rechecks the round and the request permission inside the locked
// write, and returns the context in which the handler may run once.
func (r *approvedRun) authorize(ctx context.Context, record, input any) (context.Context, error) {
	key := ""
	if r.snapshot.Target != nil {
		key = *r.snapshot.Target
	}

	return r.authorizeKey(ctx, record, key, input)
}

func (r *approvedRun) authorizeKey(ctx context.Context, record any, key string, input any) (context.Context, error) {
	if err := r.checkKey(ctx, record, key, input); err != nil {
		return nil, err
	}
	r.started = true

	return r.mark(ctx), nil
}

// A whole-selection handler must pass every check before consuming the round.
func (r *approvedRun) checkKey(ctx context.Context, record any, key string, input any) error {
	if r.direct {
		if err := r.approval.direct(ctx, record, key); err != nil {
			return err
		}
		if r.snapshot.Input != nil {
			// An API mapper may have changed between the receipt claim and the locked read.
			mapped, err := approvalInput(ctx, input)
			if err != nil {
				return err
			}
			if !reflect.DeepEqual(mapped, r.snapshot.Input) {
				return approvalConflict(localization.Get(ctx, "filament-actions::approval.errors.changed"))
			}
		}

		return r.approval.checkInput(ctx, record, input)
	}
	// A previous bulk handler or continuation may have changed the input.
	mapped, err := approvalInput(ctx, input)
	if err != nil {
		return err
	}
	snapshot := r.snapshot
	snapshot.Input = mapped
	if err := r.approval.checkRound(ctx, r.id, &snapshot, true, record); err != nil {
		return err
	}
	// The requester must still be able to view the locked record. A refusal here leaves the round unused.
	if record != nil && r.approval.view != nil {
		if err := r.approval.view(ctx, record); err != nil {
			return err
		}
	}

	return r.approval.authorizeRequest(ctx, record, key, mapped)
}

// precheck checks the request permission before a receipt is claimed, so a refused attempt claims nothing.
func (r *approvedRun) precheck(ctx context.Context) (any, error) {
	key := ""
	if r.snapshot.Target != nil {
		key = *r.snapshot.Target
	}
	record, err := r.approval.target(ctx, key)
	if err != nil {
		return nil, err
	}
	if r.direct {
		return record, r.approval.direct(ctx, record, key)
	}

	return record, r.approval.authorizeRequest(ctx, record, key, r.snapshot.Input)
}

func (r *approvedRun) mark(ctx context.Context) context.Context {
	return context.WithValue(ctx, approvedRunKey{}, &approvedMark{template: r.approval.template, id: r.id, performer: r.approval.performer(ctx)})
}

func (r *approvedRun) reserve(ctx context.Context) error {
	if r.direct {
		return nil
	}
	// An external effect can survive a rollback. Reserve the round before the write transaction.
	if db.InTransaction(ctx) {
		return errors.New("filament: start approved actions outside a transaction")
	}

	return r.approval.rounds.reserve(ctx, r.id)
}

// settle keeps a refused attempt from consuming the round. An unknown outcome stays reserved.
func (r *approvedRun) settle(ctx context.Context, outcome string) error {
	if r.direct {
		return nil
	}
	if !r.started {
		return r.approval.rounds.finish(ctx, r.id, nil)
	}
	if outcome == "" || outcome == "unknown" {
		return nil
	}

	return r.approval.rounds.finish(ctx, r.id, &outcome)
}

// finish settles the round from the run's error, or from an outcome the handler reported.
func (r *approvedRun) finish(ctx context.Context, reported string, err error) error {
	outcome := approvalOutcome(err)
	// Even an input error from an API projection can follow a committed write.
	if reported == "unknown" || (err == nil && reported != "") {
		outcome = reported
	}

	return r.settle(ctx, outcome)
}

// run reserves the round, executes once and settles it. reported names an
// outcome the result carries, such as accepted background work.
func (r *approvedRun) run(ctx context.Context, execute func(context.Context) error, reported func() string) error {
	if err := r.reserve(ctx); err != nil {
		return err
	}
	err := execute(ctx)
	if settled := r.finish(ctx, reported(), err); settled != nil {
		return errors.Join(err, settled)
	}

	return err
}

// acceptedOutcome is "accepted" for background work the handler accepted. Its
// outcome is settled later, but it used the approval.
func acceptedOutcome(result any) string {
	switch value := result.(type) {
	case ActionReceipt:
		if value.Outcome == "accepted" {
			return "accepted"
		}
	case actionOutcome:
		if value.outcome == "accepted" {
			return "accepted"
		}
	}

	return ""
}

func approvalOutcome(err error) string {
	_, denied := errors.AsType[*auth.Denial](err)
	_, invalid := errors.AsType[*web.InputError](err)
	// A client error, such as web.Errorf(403, ...) or a missing record, confirms the run failed.
	status := web.StatusOf(err)
	switch {
	case err == nil:
		return "success"
	case uncertainActionError(err):
		return ""
	case errors.Is(err, ErrHalt):
		return "halt"
	case errors.Is(err, ErrCancel):
		return "cancel"
	case denied, invalid, errors.Is(err, ErrActionFailed), db.IsNotFound(err), status >= 400 && status < 500:
		return "failure"
	default:
		return ""
	}
}
