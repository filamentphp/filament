package filament

import (
	"bytes"
	"cmp"
	"context"
	"crypto/hmac"
	"encoding/json"
	"maps"
	"net/http"
	"reflect"
	"strconv"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// RecordProposals is a timeline source for the proposals stored for the
// timeline's subject, a saved record of the resource's model.
type RecordProposals[T any] struct {
	resource *Resource[T]
	surfaces map[string]Surface
}

// ProposalsForRecord lists the proposals of the resource's actions for the timeline's subject.
func ProposalsForRecord[T any](resource *Resource[T]) *RecordProposals[T] {
	if resource == nil {
		panic("filament: ProposalsForRecord takes a resource, not nil")
	}
	source := &RecordProposals[T]{resource: resource}
	review := &Modal{}
	review.ModalBase = NewModalBase(review, NewAction)
	review.Heading("Review suggestion").
		SubmitActionLabel("Apply").
		Lazy(true).
		ApplyUsing("proposal", func(*Context, map[string]any, any) (any, error) { return nil, nil }).
		Schema(func(ctx *Context) ([]Component, error) {
			form, err := source.applyForm(ctx, ctx.MountArguments())
			if err != nil {
				return nil, err
			}

			return []Component{form}, nil
		})
	source.surfaces = map[string]Surface{"applyProposal": review}

	return source
}

// Key namespaces the source's methods on the timeline.
func (*RecordProposals[T]) Key() string { return "proposals" }

// Type selects the timeline's proposal renderer.
func (*RecordProposals[T]) Type() string { return "proposals" }

// Surfaces adds the review of a proposal to the timeline.
func (s *RecordProposals[T]) Surfaces() map[string]Surface { return maps.Clone(s.surfaces) }

// Page returns 25 proposals at a time, newest first, that the viewer may view.
func (s *RecordProposals[T]) Page(ctx *Context, cursor, focus *string) (*TimelinePage, error) {
	target, err := s.target(ctx)
	if err != nil || target == nil {
		return nil, err
	}
	rows, err := target.store.page(ctx, cursor, focus, 26)
	if err != nil {
		return nil, err
	}
	page := &TimelinePage{Entries: []TimelineEntry{}, Props: map[string]any{"scope": target.store.scope}}
	if focus == nil && len(rows) > 25 {
		rows = rows[:25]
		page.NextCursor = new(strconv.FormatInt(rows[24].ID, 10))
	}
	here := recordContext(ctx, target.record)
	for _, row := range rows {
		binding := s.resource.action(row.Action).proposals
		if binding == nil {
			continue
		}
		visible, err := binding.settings.allows(here, ProposalOperationView, target.record)
		if err != nil {
			return nil, err
		}
		if !visible {
			continue
		}
		data, err := s.entry(here, binding.settings, target.record, row)
		if err != nil {
			return nil, err
		}
		page.Entries = append(page.Entries, TimelineEntry{
			ID: strconv.FormatInt(row.ID, 10), OccurredAt: row.CreatedAt.UTC().Format("2006-01-02T15:04:05.000000Z"), Data: data,
		})
	}

	return page, nil
}

// Methods exposes dismissal under the source key. Each call authorizes the proposal again.
func (s *RecordProposals[T]) Methods() map[string]Method {
	return map[string]Method{
		"dismiss": NewWriteMethod(func(ctx *Context, arguments map[string]any) (any, error) {
			request, err := s.request(ctx, arguments)
			if err != nil {
				return nil, err
			}
			settings := request.binding.settings
			if err := settings.authorization(recordContext(ctx, request.record), ProposalOperationDismiss, request.record); err != nil {
				return nil, err
			}
			reviewer := settings.identity(ctx)
			if reviewer == "" {
				return nil, auth.ErrUnauthenticated
			}
			decided, err := request.store.decide(ctx, request.row.ID, "dismissed", reviewer)
			if err != nil {
				return nil, err
			}
			if !decided {
				return nil, web.Errorf(http.StatusConflict, proposalReviewed)
			}

			return nil, NewNotification().Title("Suggestion dismissed").Success().Send(ctx.Request())
		}),
	}
}

type proposalTarget[T any] struct {
	record *T
	store  proposalStore
}

// target loads the timeline's subject through the resource, or returns nil
// unless it is a saved record the viewer may view.
func (s *RecordProposals[T]) target(ctx *Context) (*proposalTarget[T], error) {
	if ctx.SubjectType() != reflect.TypeFor[T]() {
		return nil, nil
	}
	key, err := s.resource.actionSubjectKey(ctx)
	if err != nil {
		return nil, nil
	}
	record, err := s.resource.findViewableRecord(ctx, key)
	if err != nil || record == nil {
		return nil, err
	}
	scope, err := s.resource.proposalScope(ctx, record)
	if err != nil || scope == "" {
		return nil, err
	}

	return &proposalTarget[T]{record: record, store: proposalStore{scope: scope}}, nil
}

type proposalRequest[T any] struct {
	proposalTarget[T]
	row        *proposalRow
	binding    *proposalBinding
	registered registeredAction
}

func (s *RecordProposals[T]) request(ctx *Context, arguments map[string]any) (*proposalRequest[T], error) {
	target, err := s.target(ctx)
	if err != nil {
		return nil, err
	}
	scope, _ := arguments["scope"].(string)
	if target == nil || !hmac.Equal([]byte(scope), []byte(target.store.scope)) {
		return nil, web.Errorf(http.StatusNotFound, "Suggestion not found.")
	}
	id, _ := arguments["proposal"].(string)
	row, err := target.store.find(ctx, id)
	if err != nil {
		return nil, err
	}
	request := &proposalRequest[T]{proposalTarget: *target, row: row}
	if row != nil {
		request.registered = s.resource.action(row.Action)
		request.binding = request.registered.proposals
	}
	if request.binding == nil {
		return nil, web.Errorf(http.StatusNotFound, "Suggestion not found.")
	}
	visible, err := request.binding.settings.allows(recordContext(ctx, target.record), ProposalOperationView, target.record)
	if err != nil {
		return nil, err
	}
	if !visible {
		return nil, web.Errorf(http.StatusNotFound, "Suggestion not found.")
	}
	if row.Status != "open" {
		return nil, web.Errorf(http.StatusConflict, proposalReviewed)
	}

	return request, nil
}

func (s *RecordProposals[T]) entry(ctx *Context, settings *Proposals, record *T, row proposalRow) (map[string]any, error) {
	original, changes, err := row.values()
	if err != nil {
		return nil, err
	}
	current := proposalValues(record, settings.names)
	fields := []map[string]any{}
	hidden := 0
	for name := range changes {
		if settings.attributes[name] == nil {
			hidden++
		}
	}
	for _, name := range settings.names {
		suggested, changed := changes[name]
		if !changed {
			continue
		}
		readable, err := settings.canRead(ctx, record, name)
		if err != nil {
			return nil, err
		}
		if !readable {
			hidden++

			continue
		}
		label, err := settings.label(ctx, name)
		if err != nil {
			return nil, err
		}
		fields = append(fields, map[string]any{
			"name": name, "label": label, "original": original[name], "suggested": suggested, "current": current[name],
		})
	}

	open := row.Status == "open"
	proposer, err := settings.userName(ctx, row.Proposer)
	if err != nil {
		return nil, err
	}
	data := map[string]any{"proposer": proposer, "status": row.Status, "fields": fields, "hiddenFields": hidden, "canApply": false, "canDismiss": false}
	if !open {
		var decidedBy *string
		if row.DecidedBy != nil {
			if decidedBy, err = settings.userName(ctx, *row.DecidedBy); err != nil {
				return nil, err
			}
		}
		data["decidedBy"] = decidedBy

		return data, nil
	}
	// The review form shows every proposal attribute's saved value.
	readable, err := settings.canReadAll(ctx, record)
	if err != nil {
		return nil, err
	}
	// A change to an attribute removed from the proposals can't be reviewed.
	if readable && hidden == 0 {
		if data["canApply"], err = settings.allows(ctx, ProposalOperationApply, record); err != nil {
			return nil, err
		}
	}
	data["canDismiss"], err = settings.allows(ctx, ProposalOperationDismiss, record)

	return data, err
}

func (r proposalRow) values() (original, changes map[string]any, err error) {
	for target, encoded := range map[*map[string]any]string{&original: r.Original, &changes: r.Changes} {
		decoder := json.NewDecoder(bytes.NewReader([]byte(encoded)))
		decoder.UseNumber()
		if err := decoder.Decode(target); err != nil {
			return nil, nil, err
		}
	}

	return original, changes, nil
}

// applyForm opens the action's fields with the suggested values, compared
// with the values the proposer saw.
func (s *RecordProposals[T]) applyForm(ctx *Context, arguments map[string]any) (*Form, error) {
	request, err := s.request(ctx, arguments)
	if err != nil {
		return nil, err
	}
	settings, record := request.binding.settings, request.record
	here := recordContext(ctx, record)
	if err := settings.authorization(here, ProposalOperationApply, record); err != nil {
		return nil, err
	}
	if readable, err := settings.canReadAll(here, record); err != nil || !readable {
		return nil, cmp.Or(err, auth.Allow(false))
	}

	original, changes, err := request.row.values()
	if err != nil {
		return nil, err
	}
	// Compare suggested fields with what the proposer saw. Other fields start from their latest values.
	baseline, draft := proposalValues(record, settings.names), proposalValues(record, settings.names)
	for name, value := range changes {
		if saw, known := original[name]; known {
			baseline[name] = saw
		}
		draft[name] = value
	}
	key := s.resource.key.Value(reflect.ValueOf(record).Elem()).Interface()
	store, row, method := request.store, request.row, request.registered.method

	form := NewForm("proposal").
		Subject(NewSubject[T]().ResolveUsing(func(ctx *Context) (*T, error) {
			record, err := s.resource.findModel(ctx, key, false)

			return &record, err
		})).
		SubjectKey("proposals." + store.scope + "." + strconv.FormatInt(row.ID, 10)).
		FillUsing(func(ctx *Context) (map[string]any, error) {
			subject, err := ctx.Subject[T]()
			if err != nil {
				return nil, err
			}

			return proposalValues(subject, settings.names), nil
		}).
		ProtectAgainstConflicts(true).
		Schema(request.binding.schema).
		SubmitAction(false).
		SubmitUsing(func(ctx *Context, data map[string]any) error {
			subject, err := ctx.Subject[T]()
			if err != nil {
				return err
			}
			reviewer := settings.identity(ctx)
			if reviewer == "" {
				return auth.ErrUnauthenticated
			}
			err = db.Transaction(ctx, func(transaction context.Context) error {
				locked, err := s.resource.findModel(transaction, key, true)
				if err != nil {
					return err
				}
				// Filament compared the draft with the subject. Anything saved since then needs another review.
				if fingerprint(proposalValues(&locked, settings.names)) != fingerprint(proposalValues(subject, settings.names)) {
					return ErrEditConflict
				}
				writing := recordContext(ctx, &locked)
				writing.Context = transaction
				if err := settings.authorization(writing, ProposalOperationApply, &locked); err != nil {
					return err
				}
				decided, err := store.decide(transaction, row.ID, "applied", reviewer)
				if err != nil {
					return err
				}
				if !decided {
					var invalid validation.Errors
					invalid.Add("proposal", proposalReviewed)

					return &web.InputError{Fields: invalid}
				}
				// Record history credits the proposer for the request and the reviewer for the write.
				proposer, _, err := settings.user(writing, row.Proposer)
				if err != nil {
					return err
				}
				// A copy, because queries may still watch the writing context.
				applying := *writing
				applying.Context = history.WithChange(transaction, history.Requested{
					Source: "proposal", RequestedBy: proposer, PerformedBy: settings.current(ctx),
				})
				_, err = method.call(&applying, data)

				return err
			})
			if err != nil {
				return err
			}

			return NewNotification().Title("Suggestion applied").Success().Send(ctx.Request())
		})
	form.openedFrom = &[2]map[string]any{baseline, draft}

	return form, nil
}
