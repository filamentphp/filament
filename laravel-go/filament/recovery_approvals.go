package filament

import (
	"context"
	"crypto/hmac"
	"encoding/json"
	"maps"
	"reflect"

	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

func (r *recovery) retains(snapshot approvalSnapshot) bool {
	if snapshot.RecoveryOf == "" || snapshot.Target == nil || *snapshot.Target != r.record.key || len(snapshot.Input) == 0 {
		return false
	}
	for name := range snapshot.Input {
		if !r.retained[name] {
			return false
		}
	}

	return true
}

func (r *recovery) authorizeRequest(ctx context.Context, changes map[string]any) error {
	var input map[string]any
	if r.approval.definition.appliedByReviewer {
		input = maps.Clone(changes)
	} else {
		input = maps.Clone(r.current)
		maps.Copy(input, changes)
	}

	return r.approval.authorizeRequest(ctx, r.record.record, r.record.key, input)
}

// Only the selected values may be retained. Bind the approval to the full
// validated input without storing the other values or a guessable hash.
func recoveryFingerprint(ctx context.Context, id string, data map[string]any) (string, error) {
	encoded, err := json.Marshal(data)
	if err != nil {
		return "", err
	}

	return subjects.Digest(ctx, "recovery.input", id, string(encoded))
}

func (t *historyTarget) requestRecovery(id string, data map[string]any, expected map[string]map[string]any) error {
	ctx, r := t.ctx, t.recovery
	encoded, err := json.Marshal(data)
	if err != nil {
		return err
	}
	input := r.action.binding.input
	if json.Unmarshal(encoded, reflect.New(input).Interface()) != nil || !fits(data, input) {
		return invalidRecovery(ctx)
	}
	snapshot := approvalSnapshot{
		Target: &r.record.key, RecoveryOf: id, ReadIdentifier: r.readIdentifier(),
		Input: map[string]any{}, Original: map[string]any{},
	}
	for name, change := range expected {
		snapshot.Input[name], snapshot.Original[name] = change["after"], change["before"]
	}
	if !r.retains(snapshot) {
		return auth.DenyAsNotFound()
	}
	requestInput := data
	if r.approval.definition.appliedByReviewer {
		if err := r.approval.requireFields(ctx, r.record.record); err != nil {
			return err
		}
		requestInput = snapshot.Input
	} else {
		snapshot.Fingerprint, err = recoveryFingerprint(ctx, id, data)
		if err != nil {
			return err
		}
	}
	if err := r.approval.authorizeRequest(ctx, r.record.record, r.record.key, maps.Clone(requestInput)); err != nil {
		return err
	}
	rounds := r.approval.rounds
	previous, err := rounds.openFor(ctx, t.identity)
	if err != nil {
		return err
	}
	var replace *string
	if previous != "" {
		replace = &previous
	}
	_, err = rounds.request(ctx, snapshot, &t.identity, replace)

	return err
}

func (t *historyTarget) recoveryRound(id string, lock, deciding bool) (approvalRound, approvalSnapshot, error) {
	r := t.recovery
	if r == nil || r.approval == nil {
		return approvalRound{}, approvalSnapshot{}, auth.DenyAsNotFound()
	}
	if err := r.approval.check(t.ctx); err != nil {
		return approvalRound{}, approvalSnapshot{}, err
	}
	row, err := r.approval.rounds.get(t.ctx, id, lock)
	if db.IsNotFound(err) {
		return row, approvalSnapshot{}, auth.DenyAsNotFound()
	}
	if err != nil {
		return row, approvalSnapshot{}, err
	}
	snapshot, err := decodeApprovalSnapshot(row)
	if err != nil {
		return row, snapshot, err
	}
	if row.Target == nil || *row.Target != t.identity || !r.retains(snapshot) {
		return row, snapshot, auth.DenyAsNotFound()
	}
	access, err := r.approval.access(t.ctx, row, approvalSnapshot{Input: maps.Clone(snapshot.Input)}, []approvalRecord{r.record})
	if err != nil {
		return row, snapshot, err
	}
	if access == nil {
		return row, snapshot, auth.DenyAsNotFound()
	}
	if (deciding || r.approval.definition.appliedByReviewer) && !access.canDecide {
		return row, snapshot, auth.Allow(false)
	}
	if row.SupersededAt != nil || row.Outcome != nil {
		return row, snapshot, errApprovalUnavailable(t.ctx)
	}

	return row, snapshot, nil
}

func (h *RecordHistory[T]) decideRecovery(ctx *Context, arguments struct {
	approvalDecisionArguments
	Scope string `json:"scope"`
},
) (any, error) {
	return runActionTransaction(ctx.Context, func(transaction context.Context) (any, error) {
		here := ctx.Clone()
		here.Context = transaction
		target, err := h.target(here, true)
		if err != nil {
			return nil, err
		}
		if target == nil || !hmac.Equal([]byte(arguments.Scope), []byte(target.scope)) {
			return nil, auth.DenyAsNotFound()
		}
		if _, _, err := target.recoveryRound(arguments.ID, true, true); err != nil {
			return nil, err
		}
		decision, explanation, err := arguments.resolve(target.ctx)
		if err != nil {
			return nil, err
		}

		return nil, target.recovery.approval.recordDecision(target.ctx, arguments.ID, decision, explanation)
	})
}

func (t *historyTarget) forApproval(id, entry string, preview *recoveryPreview, lock bool) error {
	ctx, r := t.ctx, t.recovery
	row, snapshot, err := t.recoveryRound(id, lock, false)
	if err != nil {
		return err
	}
	if snapshot.RecoveryOf != entry {
		return auth.DenyAsNotFound()
	}
	if r.approval.definition.appliedByReviewer {
		if row.Decision != nil {
			return errApprovalUnavailable(ctx)
		}
		_, r.requesterID, err = participantIdentity(ctx, row.Requester)
		if err != nil {
			return err
		}
		r.mode = "apply"
	} else {
		if err := r.approval.checkRound(ctx, id, &snapshot, lock, r.record.record); err != nil {
			return err
		}
		if !reflect.DeepEqual(snapshot.ReadIdentifier, r.readIdentifier()) {
			return errApprovalUnavailable(ctx)
		}
		r.mode = "run"
	}
	selected := preview.Fields[:0]
	for _, field := range preview.Fields {
		previous, requested := snapshot.Input[field.Name]
		if !requested {
			continue
		}
		original, known := snapshot.Original[field.Name]
		if !known || changedValue(field.Previous, previous) {
			return errApprovalUnavailable(ctx)
		}
		changed := changedValue(field.Current, original)
		if r.mode == "run" && changed {
			return errApprovalUnavailable(ctx)
		}
		field.Conflict = r.mode == "apply" && (field.Conflict || changed)
		selected = append(selected, field)
	}
	if r.mode == "run" {
		if len(selected) != len(snapshot.Input) {
			return errApprovalUnavailable(ctx)
		}
		input := maps.Clone(r.current)
		maps.Copy(input, snapshot.Input)
		digest, err := recoveryFingerprint(ctx, entry, input)
		if err != nil {
			return err
		}
		if !hmac.Equal([]byte(snapshot.Fingerprint), []byte(digest)) {
			return errApprovalUnavailable(ctx)
		}
		if err := r.approval.authorizeRequest(ctx, r.record.record, r.record.key, input); err != nil {
			return err
		}
	}
	preview.Fields = selected
	r.approved = &approvedRun{approval: r.approval, id: id, snapshot: snapshot}

	return nil
}

func (r *recovery) runApproved(ctx *Context, record any, data map[string]any, explanation any, write func(*Context) error) error {
	approval, run := r.approval, r.approved
	if err := approval.check(ctx); err != nil {
		return err
	}
	if err := approval.view(ctx, record); err != nil {
		return err
	}
	if r.mode == "apply" {
		text, err := approvalExplanation(ctx, explanation)
		if err != nil {
			return err
		}
		if err := approval.requireFields(ctx, record); err != nil {
			return err
		}
		records := []approvalRecord{{key: r.record.key, record: record}}
		if err := approval.authorizeReview(ctx, approvalSnapshot{Input: maps.Clone(run.snapshot.Input)}, records); err != nil {
			return err
		}
		if err := approval.authorizeReview(ctx, approvalSnapshot{Input: maps.Clone(data)}, records); err != nil {
			return err
		}
		reviewed := map[string]any{}
		for name := range run.snapshot.Input {
			reviewed[name] = data[name]
		}
		if err := approval.rounds.decide(ctx, run.id, "approved", text, reviewed); err != nil {
			return err
		}
	} else {
		digest, err := recoveryFingerprint(ctx, run.snapshot.RecoveryOf, data)
		if err != nil {
			return err
		}
		if !hmac.Equal([]byte(run.snapshot.Fingerprint), []byte(digest)) {
			return errApprovalUnavailable(ctx)
		}
		if err := approval.authorizeRequest(ctx, record, r.record.key, maps.Clone(data)); err != nil {
			return err
		}
		if err := approval.rounds.reserve(ctx, run.id); err != nil {
			return err
		}
	}

	// A rejected write or a missing history entry rolls back the edit but not the decision and outcome.
	run.started = true
	r.failure = db.Transaction(ctx.Context, func(transaction context.Context) error {
		writing := ctx.Clone()
		writing.Context = run.mark(transaction)

		return write(writing)
	})

	return run.finish(ctx, "", r.failure)
}
