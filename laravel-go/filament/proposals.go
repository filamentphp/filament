package filament

import (
	"cmp"
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"math/big"
	"net/http"
	"reflect"
	"regexp"
	"slices"
	"strings"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/str"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go/internal/audience"
)

// ProposalOperation is what a user does with a proposal.
type ProposalOperation string

const (
	// ProposalOperationSuggest stores suggested values without changing the record.
	ProposalOperationSuggest ProposalOperation = "suggest"
	// ProposalOperationView shows a stored suggestion.
	ProposalOperationView ProposalOperation = "view"
	// ProposalOperationDismiss closes a suggestion without changing the record.
	ProposalOperationDismiss ProposalOperation = "dismiss"
	// ProposalOperationApply runs the action with the reviewed values.
	ProposalOperationApply ProposalOperation = "apply"
)

const (
	proposalUnchanged = "Change at least one value to suggest."
	proposalReviewed  = "Someone already reviewed this suggestion."
)

// Proposals lets people suggest values for a resource action's fields for
// someone else to review and apply.
type Proposals struct {
	names      []string
	attributes map[string]interface{ Attribute() *Attribute }
	recordType reflect.Type
	authorize  func(ctx *Context, operation ProposalOperation, record any) error
	identity   func(ctx *Context) string
	current    func(ctx *Context) auth.Authenticatable
	// user finds the user with a stored identity. It returns nil when they no longer resolve.
	user func(ctx *Context, identity string) (auth.Authenticatable, string, error)
}

// NewProposals accepts the attributes people may suggest. The action's schema
// must hold one field for each of them and nothing else.
func NewProposals[A interface {
	~string
	Attribute() *Attribute
}](attributes ...A) *Proposals {
	if len(attributes) == 0 {
		panic("filament: proposals need at least one attribute")
	}
	proposals := &Proposals{attributes: map[string]interface{ Attribute() *Attribute }{}}
	for _, attribute := range attributes {
		name := string(attribute)
		if strings.TrimSpace(name) == "" || proposals.attributes[name] != nil {
			panic("filament: proposals require distinct, named attributes")
		}
		proposals.names = append(proposals.names, name)
		proposals.attributes[name] = attribute
	}

	return proposals
}

// AuthorizeUsing decides each operation for the signed-in user and the record.
// It is required: return a *auth.Denial to deny the operation.
func (p *Proposals) AuthorizeUsing[U auth.Authenticatable, T any](authorize func(ctx *Context, user *U, operation ProposalOperation, record *T) error) *Proposals {
	if authorize == nil {
		panic("filament: AuthorizeUsing takes a callback, not nil")
	}
	p.recordType = reflect.TypeFor[T]()
	p.authorize = func(ctx *Context, operation ProposalOperation, record any) error {
		if auth.ID(ctx) == "" {
			return auth.Allow(false)
		}
		typed, ok := record.(*T)
		if !ok {
			return fmt.Errorf("filament: proposals authorize %v records", reflect.TypeFor[T]())
		}

		return authorize(ctx.Clone(), auth.User[U](ctx), operation, typed)
	}
	p.identity = func(ctx *Context) string {
		if auth.ID(ctx) == "" {
			return ""
		}

		return audience.Identity(*auth.User[U](ctx))
	}
	p.current = func(ctx *Context) auth.Authenticatable { return *auth.User[U](ctx) }
	p.user = func(ctx *Context, identity string) (auth.Authenticatable, string, error) {
		_, id, ok := strings.Cut(identity, ":")
		if !ok || id == "" {
			return nil, "", nil
		}
		query, err := ctx.NewQuery[U]()
		if err != nil {
			return nil, "", err
		}
		user, err := query.Find(ctx, id)
		if db.IsNotFound(err) {
			return nil, "", nil
		}
		if err != nil || audience.Identity(user) != identity {
			return nil, "", err
		}

		return user, audience.DisplayName(&user), nil
	}

	return p
}

// userName returns the display name of the user with a stored identity, or nil when they no longer resolve.
func (p *Proposals) userName(ctx *Context, identity string) (*string, error) {
	user, name, err := p.user(ctx, identity)
	if user == nil || err != nil {
		return nil, err
	}

	return &name, nil
}

// Proposals stores submitted changes for someone else to apply. Configure it
// on the definition before Handler.
func (a *Action) Proposals(proposals *Proposals) *Action {
	if proposals == nil {
		panic("filament: Proposals takes proposals, not nil")
	}
	if a.registered || a.isRegistered != nil {
		panic("filament: configure proposals before registering the action")
	}
	settings := *proposals
	a.proposals = &settings

	return a
}

// Suggest returns a copy of a placed resource action with proposals that stores
// the changed values as a suggestion instead of running the action. Its form
// holds the proposal attributes' fields and asks the user to review saves made
// while it's open. The copy's key ends in Suggestion, such as
// correctSuggestion, so the action and its copy can share a schema.
func (a *Action) Suggest() *Action {
	binding := a.proposalBinding
	if binding == nil {
		panic("filament: call Suggest on a resource action with Proposals from actions.Lookup")
	}
	suggest := a.snapshot()
	// The action and its suggestion can share a schema.
	suggest.Key(binding.name + "Suggestion")
	suggest.Label("Suggest changes")
	if suggest.options["successRedirectUrl"] == nil {
		// Reload the page so its timeline shows the new suggestion.
		suggest.SuccessRedirectURL(func(ctx *Context) (string, error) {
			return ctx.Request().Root() + ctx.Request().URL.EscapedPath(), nil
		})
	}
	suggest.retryable, suggest.receipts, suggest.recordBinding, suggest.requiresReadIdentifier = false, nil, nil, false
	suggest.requiresRecordLock, suggest.transaction, suggest.before, suggest.after = false, false, nil, nil
	suggest.resourceAction, suggest.api = nil, nil
	// The suggestion's own form replaces the action's form, fill and handler.
	suggest.actionSchema, suggest.fill, suggest.fillUsing, suggest.handler = nil, nil, nil, Method{}
	// Suggesting never inherits permission to run the action.
	suggest.authorize = func(ctx *Context) error {
		subject, err := binding.subject(ctx)
		if err != nil || subject == nil {
			return cmp.Or(err, auth.Allow(false))
		}

		return binding.authorizeSuggest(subject)
	}
	modal := &Modal{}
	modal.ModalBase = NewModalBase(modal, NewAction)
	modal.SubmitActionLabel("Send suggestion").
		Lazy(true).
		ApplyUsing("suggestion", func(*Context, map[string]any, any) (any, error) { return nil, nil }).
		Schema(func(ctx *Context) ([]Component, error) {
			form, err := binding.form(ctx)
			if err != nil {
				return nil, err
			}

			return []Component{form}, nil
		})
	suggest.Modal(modal)

	return suggest
}

// A proposal binding connects an action's proposals to the resource that registered it.
type proposalBinding struct {
	name     string
	settings *Proposals
	schema   *Schema
	// subject resolves the subject through the resource, or nil when the viewer can't view it.
	subject func(ctx *Context) (*proposalSubject, error)
	// form opens the protected form that suggests changes to the subject.
	form func(ctx *Context) (*Form, error)
}

// proposalSubject is a record the viewer may view, with a context bound to it and its proposal scope.
type proposalSubject struct {
	ctx    *Context
	record any
	scope  string
}

// authorizeSuggest requires the Suggest operation and, because the form shows
// every proposal attribute's saved value, permission to view all of them.
func (b *proposalBinding) authorizeSuggest(subject *proposalSubject) error {
	readable, err := b.settings.canReadAll(subject.ctx, subject.record)
	if err != nil || !readable {
		return cmp.Or(err, auth.Allow(false))
	}

	return b.settings.authorization(subject.ctx, ProposalOperationSuggest, subject.record)
}

// suggestionForm opens the proposal attributes' fields with the subject's
// saved values. It protects against conflicts, so a suggestion can't revert a
// save made while the form is open.
func suggestionForm[T any](resource *Resource[T], binding *proposalBinding, ctx *Context) (*Form, error) {
	opened, err := binding.subject(ctx)
	if err != nil {
		return nil, err
	}
	if opened == nil || opened.scope == "" {
		return nil, web.Errorf(http.StatusNotFound, "Not Found")
	}
	if err := binding.authorizeSuggest(opened); err != nil {
		return nil, err
	}
	record, ok := opened.record.(*T)
	if !ok {
		return nil, fmt.Errorf("filament: proposals suggest changes to %v records", reflect.TypeFor[T]())
	}
	key := resource.key.Value(reflect.ValueOf(record).Elem()).Interface()
	settings, store := binding.settings, proposalStore{scope: opened.scope}

	return NewForm("suggestion").
		Subject(NewSubject[T]().ResolveUsing(func(ctx *Context) (*T, error) {
			record, err := resource.findModel(ctx, key, false)

			return &record, err
		})).
		SubjectKey("proposals." + store.scope).
		FillUsing(func(ctx *Context) (map[string]any, error) {
			subject, err := ctx.Subject[T]()
			if err != nil {
				return nil, err
			}

			return proposalValues(subject, settings.names), nil
		}).
		ProtectAgainstConflicts(true).
		Schema(binding.schema).
		SubmitAction(false).
		SubmitUsing(func(ctx *Context, data map[string]any) error {
			// The compared subject, including any saves the user reviewed.
			subject, err := ctx.Subject[T]()
			if err != nil {
				return err
			}
			if subject == nil {
				return web.Errorf(http.StatusNotFound, "Not Found")
			}
			if viewable, err := resource.canViewRecord(ctx, subject); err != nil || !viewable {
				return cmp.Or(err, web.Errorf(http.StatusNotFound, "Not Found"))
			}
			here := recordContext(ctx, subject)
			if readable, err := settings.canReadAll(here, subject); err != nil || !readable {
				return cmp.Or(err, web.Errorf(http.StatusNotFound, "Not Found"))
			}
			if err := settings.authorization(here, ProposalOperationSuggest, subject); err != nil {
				return err
			}

			return binding.store(ctx, store, proposalValues(subject, settings.names), data)
		}), nil
}

// store keeps the submitted values that differ from original as a suggestion.
func (b *proposalBinding) store(ctx *Context, store proposalStore, original, data map[string]any) error {
	changes := map[string]any{}
	for _, name := range b.settings.names {
		value, submitted := data[name]
		// The form holds field state, such as the text "89" for the saved 89.
		if submitted && !looselyEqual(value, original[name]) {
			changes[name] = value
		}
	}
	if len(changes) == 0 {
		var invalid validation.Errors
		invalid.Add(b.settings.names[0], proposalUnchanged)

		return &web.InputError{Fields: invalid}
	}

	proposer := b.settings.identity(ctx)
	if proposer == "" {
		return auth.ErrUnauthenticated
	}
	if err := store.create(ctx, b.name, proposer, original, changes); err != nil {
		return err
	}

	return NewNotification().Title("Suggestion sent").Success().Send(ctx.Request())
}

func (p *Proposals) authorization(ctx *Context, operation ProposalOperation, record any) error {
	if p.authorize == nil {
		return errors.New("filament: proposals require AuthorizeUsing")
	}

	return p.authorize(ctx, operation, record)
}

func (p *Proposals) allows(ctx *Context, operation ProposalOperation, record any) (bool, error) {
	return resourceAllowed(p.authorization(ctx, operation, record))
}

// canReadAll reports whether the viewer may view every proposal attribute.
func (p *Proposals) canReadAll(ctx *Context, record any) (bool, error) {
	for _, name := range p.names {
		if readable, err := p.canRead(ctx, record, name); err != nil || !readable {
			return false, err
		}
	}

	return true, nil
}

func (p *Proposals) canRead(ctx *Context, record any, name string) (bool, error) {
	return resourceAllowed(p.attributes[name].Attribute().ViewAuthorization(ctx, record))
}

func (p *Proposals) label(ctx *Context, name string) (string, error) {
	label, err := p.attributes[name].Attribute().GetLabel(ctx)
	if err != nil || label == nil || strings.TrimSpace(*label) == "" {
		return str.Headline(name), err
	}

	return *label, nil
}

// check panics unless the action's fixed schema holds one field for each attribute and nothing else.
func (p *Proposals) check(record reflect.Type, schema *Prop[*Schema]) *Schema {
	if p.authorize == nil {
		panic("filament: proposals require AuthorizeUsing")
	}
	if p.recordType != record {
		panic(fmt.Sprintf("filament: proposals authorize %v records, not %v", p.recordType, record))
	}
	if schema == nil || schema.dynamic() || schema.value == nil {
		panic("filament: an action with proposals needs a fixed Schema")
	}
	var names []string
	for _, component := range schema.value.components {
		field, ok := component.(Field)
		if !ok || p.attributes[field.base().name] == nil || slices.Contains(names, field.base().name) {
			panic("filament: an action with proposals needs one field for each proposal attribute and nothing else")
		}
		names = append(names, field.base().name)
	}
	if len(names) != len(p.names) {
		panic("filament: an action with proposals needs one field for each proposal attribute and nothing else")
	}

	return schema.value
}

// canViewRecord requires the resource's list and record access, as findViewableRecord does.
func (r *Resource[T]) canViewRecord(ctx context.Context, record *T) (bool, error) {
	if allowed, err := r.CanViewAny(ctx); err != nil || !allowed {
		return false, err
	}

	return r.CanView(ctx, record)
}

// proposalScope identifies the record in the current panel, tenant and resource, or is empty without one.
// Each resource authorizes its own proposals, even for the same record.
func (r *Resource[T]) proposalScope(ctx *Context, record *T) (string, error) {
	scope, err := recordContext(ctx, record).CollaborationScope(true, "proposals")
	if err != nil || scope == "" {
		return "", err
	}

	return fmt.Sprintf("%x", sha256.Sum256(fmt.Appendf(nil, "%q", []string{scope, "resource", r.slug}))), nil
}

// proposalValues reads the named columns of a model as JSON values.
func proposalValues(record any, names []string) map[string]any {
	value := reflect.Indirect(reflect.ValueOf(record))
	values := make(map[string]any, len(names))
	for _, name := range names {
		values[name] = nil
	}
	for _, field := range db.Fields(value.Type()) {
		if _, wanted := values[field.Column]; !wanted {
			continue
		}
		column := value.FieldByIndex(field.Index).Interface()
		switch typed := column.(type) {
		case time.Time:
			column = typed.Format(time.RFC3339)
		case *time.Time:
			if typed != nil {
				column = typed.Format(time.RFC3339)
			}
		}
		values[field.Column] = column
	}

	return values
}

// looselyEqual compares a submitted value with a saved one as Laravel's loose
// comparison does for scalars, so "89", "89.0" and 89 are equal. Integers and
// decimal strings compare exactly, so large integers that differ by one stay
// different. A float compares at its own precision, so "79.99" equals 79.99.
func looselyEqual(submitted, saved any) bool {
	if fingerprint(submitted) == fingerprint(saved) {
		return true
	}
	left, right := proposalNumber(submitted), proposalNumber(saved)
	if left.exact == nil || right.exact == nil {
		return proposalText(submitted) == proposalText(saved)
	}
	switch min(cmp.Or(left.bits, 64), cmp.Or(right.bits, 64)) {
	case 32:
		leftFloat, _ := left.exact.Float32()
		rightFloat, _ := right.exact.Float32()

		return leftFloat == rightFloat
	case 64:
		if left.bits == 0 && right.bits == 0 {
			return left.exact.Cmp(right.exact) == 0
		}
		leftFloat, _ := left.exact.Float64()
		rightFloat, _ := right.exact.Float64()

		return leftFloat == rightFloat
	}

	return false
}

// A proposalNumeric is the exact value of a number or numeric string, and the
// float's size in bits, or 0 when the value isn't a float.
type proposalNumeric struct {
	exact *big.Rat
	bits  int
}

// decimalNumber matches the decimal strings PHP treats as numeric, with an
// exponent short enough to keep the exact value small.
var decimalNumber = regexp.MustCompile(`^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]{1,3})?$`)

// proposalNumber returns the value of a number or numeric string, or no value.
func proposalNumber(value any) proposalNumeric {
	switch typed := value.(type) {
	case string:
		return proposalNumeric{exact: decimalNumberOf(strings.TrimSpace(typed))}
	case json.Number:
		return proposalNumeric{exact: decimalNumberOf(typed.String())}
	}
	reflected := reflect.ValueOf(value)
	switch reflected.Kind() {
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		return proposalNumeric{exact: new(big.Rat).SetInt64(reflected.Int())}
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
		return proposalNumeric{exact: new(big.Rat).SetUint64(reflected.Uint())}
	case reflect.Float32, reflect.Float64:
		// SetFloat64 returns nil for NaN and infinities.
		return proposalNumeric{exact: new(big.Rat).SetFloat64(reflected.Float()), bits: reflected.Type().Bits()}
	}

	return proposalNumeric{}
}

func decimalNumberOf(text string) *big.Rat {
	if !decimalNumber.MatchString(text) {
		return nil
	}
	number, ok := new(big.Rat).SetString(text)
	if !ok {
		return nil
	}

	return number
}

func proposalText(value any) string {
	if value == nil {
		return ""
	}

	return fmt.Sprint(value)
}
