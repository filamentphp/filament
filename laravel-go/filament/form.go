package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"sync"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// Form is the form builder shared by forms.NewForm and account pages.
type Form struct{ FormBase[*Form] }

// NewForm returns a form addressed by key in the surrounding schema.
func NewForm(key string) *Form {
	form := &Form{}
	form.FormBase = NewFormBase(form, key)

	return form
}

// FormBase lets a custom builder add settings to a form while keeping the
// built-in form renderer, state and submission methods.
type FormBase[Self any] struct {
	formSettings
	self Self
}

// NewFormBase binds a form component to its key in the surrounding schema.
func NewFormBase[Self any](self Self, key string) FormBase[Self] {
	return FormBase[Self]{
		self: self,
		formSettings: formSettings{
			key:                   key,
			submitActionLabel:     NewProp[string](translated("filament-forms::components.form.actions.save.label")),
			maxItemsForProcessing: fixed(DefaultFormMaxItemsForProcessing),
		},
	}
}

type formComponent interface {
	Component
	formBase() *formSettings
}

func (f *FormBase[Self]) formBase() *formSettings { return &f.formSettings }

type formSettings struct {
	surfaces                surfaceSet
	key                     string
	id                      Prop[string]
	placement               gridPlacement
	schema                  *Schema
	childLayout             layoutSettings
	header                  *slot
	footer                  *slot
	submitActionLabel       Prop[string]
	submitAction            func(*Action) *Action
	submitActionRemoved     bool
	submitActionSlot        func() *slot
	successNotification     formNotification
	failureNotification     formNotification
	submitDirectly          bool
	refreshPage             func(*Context, *methodResponse) error
	throttlesSubmission     bool
	fillUsing               func(ctx *Context) (any, error)
	beforeFill              func(*Context) error
	prepareView             func(*Context) error
	afterFill               func(*Context) error
	submitUsing             func(ctx *Context) (any, error)
	maxItemsForProcessing   Prop[int]
	subject                 subjectSetting
	subjectKey              *Prop[string]
	persistence             *persistentForm
	saveAction              *Action
	savedRecord             func(any)
	protectAgainstConflicts bool
	conflictProtectionSet   bool
	realtime                Prop[bool]
	hidden                  Prop[bool]
	grow                    *Prop[bool]
	disabled                Prop[bool]
	extraAttributes         []Prop[map[string]string]
	afterUpdated            func(ctx *Context) error

	// openedFrom holds the stored baseline and draft a protected form opens with.
	openedFrom      *[2]map[string]any
	openingArgument string
	// A protected action form hands the reconciled values to its modal instead of saving them first.
	submittedByAction bool
	// A create page starts the next draft from the refilled defaults, and a
	// retryable one sends a request ID with each submission.
	usesFreshDefaults, requiresRequestID bool
}

// Key replaces the key that addresses the form and, after it, the components
// inside it.
func (f *FormBase[Self]) Key(key string) Self {
	f.key = key

	return f.self
}

// Hidden sets whether the form and everything inside it are hidden: a bool, a
// callback that works it out from ctx each time the page renders or the form
// runs a method, or an [Expression]. A hidden form keeps its place, and its
// methods respond with a 404.
func (f *FormBase[Self]) Hidden[V bool | func(ctx *Context) (bool, error) | Expression[bool]](hidden V) Self {
	f.hidden = NewProp[bool](hidden)

	return f.self
}

// Grow controls whether this child fills the available space in a Flex layout.
func (f *FormBase[Self]) Grow[V bool | func(ctx *Context) (bool, error) | Expression[bool]](condition V) Self {
	f.grow = new(NewProp[bool](condition))

	return f.self
}

// WithoutGrow restores the parent layout's default growth.
func (f *FormBase[Self]) WithoutGrow() Self {
	f.grow = nil

	return f.self
}

// Visible sets whether the form shows, the opposite of [FormBase.Hidden].
func (f *FormBase[Self]) Visible[V bool | func(ctx *Context) (bool, error) | Expression[bool]](visible V) Self {
	f.hidden = not(NewProp[bool](visible))

	return f.self
}

// Disabled sets whether every field inside the form is disabled, and takes
// what Hidden takes. A disabled form can't be submitted, and its writing
// methods respond with a 403.
func (f *FormBase[Self]) Disabled[V bool | func(ctx *Context) (bool, error) | Expression[bool]](disabled V) Self {
	f.disabled = NewProp[bool](disabled)

	return f.self
}

// ID sets the HTML ID of the form element independently of the form key.
func (f *FormBase[Self]) ID[V string | func(ctx *Context) (string, error)](id V) Self {
	f.id = NewProp[string](id)

	return f.self
}

// WithoutID removes the ID setting, leaving any ID in ExtraAttributes intact.
func (f *FormBase[Self]) WithoutID() Self {
	return f.ID("")
}

// ExtraAttributes sets HTML attributes for the form element, replacing those
// set before: a map, or a callback that works it out from ctx.
func (f *FormBase[Self]) ExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraAttributes = []Prop[map[string]string]{attributeSetting(attributes)}

	return f.self
}

// MergeExtraAttributes adds HTML attributes for the form element to those set
// before, as [FormBase.ExtraAttributes] takes them. A later class joins an
// earlier one, and other names replace earlier values.
func (f *FormBase[Self]) MergeExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraAttributes = append(f.extraAttributes, attributeSetting(attributes))

	return f.self
}

// AfterStateUpdated runs hook after a field inside the form changes, once a
// request, after the hooks of the components inside it. Each call adds a hook,
// which runs after those added before.
func (f *FormBase[Self]) AfterStateUpdated(hook func(ctx *Context) error) Self {
	f.afterUpdated = chainHooks(f.afterUpdated, hook)

	return f.self
}

// ClearAfterStateUpdatedHooks removes all hooks added to this form with AfterStateUpdated.
func (f *FormBase[Self]) ClearAfterStateUpdatedHooks() Self {
	f.afterUpdated = nil

	return f.self
}

// Surface registers a surface owned by the whole form's draft.
func (f *FormBase[Self]) Surface(name string, modal Surface) Self {
	f.surfaces.set(name, modal)
	return f.self
}

// WithoutSurface removes a named surface from the form.
func (f *FormBase[Self]) WithoutSurface(name string) Self {
	f.surfaces.remove(name)
	return f.self
}

// Subject binds a trusted subject without filling or persisting values.
// Every form starts a fresh boundary, even inside another bound component.
func (f *FormBase[Self]) Subject(subject *Subject) Self {
	f.subject = subjectSetting{set: true, value: requireSubject(subject)}

	return f.self
}

// SubjectKey identifies the existing subject of a manually saved edit across
// requests. The key must stay the same when the subject's values change.
func (f *FormBase[Self]) SubjectKey[V string | func(ctx *Context) (string, error)](key V) Self {
	f.subjectKey = new(NewProp[string](key))

	return f.self
}

// WithoutSubjectKey removes the manual edit identity.
func (f *FormBase[Self]) WithoutSubjectKey() Self {
	f.subjectKey = nil

	return f.self
}

// Persistence loads and saves the mapped root and owned related records in
// one transaction. Each form remains independent. The form's Subject supplies
// an existing root record, whose read access the persistence authorizes;
// without one, or with a type-only subject, the form creates a record.
// FillUsing and SubmitUsing remain available for manual and data-only forms.
func (f *FormBase[Self]) Persistence[T any](persistence *ModelPersistence[T]) Self {
	f.persistence = persistence.form()

	return f.self
}

// WithoutPersistence removes a form's model mapping, for example before
// replacing the registration handler with SubmitUsing.
func (f *FormBase[Self]) WithoutPersistence() Self {
	f.persistence = nil

	return f.self
}

// ProtectAgainstConflicts checks for concurrent changes to an existing record
// or manually saved subject. With SubmitUsing, also set SubjectKey and FillUsing
// and check the subject's version atomically when saving. See [ErrEditConflict].
func (f *FormBase[Self]) ProtectAgainstConflicts(condition bool) Self {
	f.protectAgainstConflicts = condition
	f.conflictProtectionSet = true

	return f.self
}

// Realtime refreshes untouched values when the protected form's subject changes.
func (f *FormBase[Self]) Realtime[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	f.realtime = NewProp[bool](condition)

	return f.self
}

func (f *formSettings) checkConflictProtection() error {
	if f.submitDirectly {
		return errors.New("filament: ProtectAgainstConflicts cannot be combined with SubmitDirectly")
	}
	if f.persistence != nil {
		return nil
	}
	subject := f.subject.value
	if subject == nil || subject.resolve == nil || subject.fixed || f.subjectKey == nil || f.fillUsing == nil || (f.submitUsing == nil && !f.submittedByAction) {
		return errors.New("filament: ProtectAgainstConflicts requires model persistence or a subject with ResolveUsing, SubjectKey, FillUsing and SubmitUsing")
	}
	if key, fixed := f.subjectKey.Value(); fixed && strings.TrimSpace(key) == "" {
		return errors.New("filament: SubjectKey must not be blank")
	}

	return nil
}

func (f *formSettings) checkHandlers() error {
	if f.persistence != nil && (f.fillUsing != nil || f.submitUsing != nil) {
		return errors.New("filament: Persistence cannot be combined with a form's FillUsing or SubmitUsing")
	}

	return nil
}

func (f *formSettings) bound(ctx context.Context, key string) (*Context, error) {
	bound, err := f.bindSubject(ctx, key)
	if err != nil {
		return nil, err
	}
	// Reconstructed forms need the same display data, even without locked fields.
	if f.prepareView != nil {
		if err := f.prepareView(newContext(bound, nil)); err != nil {
			return nil, err
		}
	}

	return bound, nil
}

func (f *formSettings) bindSubject(ctx context.Context, key string) (*Context, error) {
	here := rootPersistenceContext(newContext(ctx, nil))
	here.collections = memoOf(ctx).collectionsOf(key)
	if f.persistence != nil {
		if err := f.checkHandlers(); err != nil {
			return nil, err
		}
		if err := f.persistence.check(); err != nil {
			return nil, err
		}

		setting := subjectSetting{set: true, value: f.persistence.subject}
		if f.subject.set {
			if f.subject.value == nil || f.subject.value.subjectType != f.persistence.subject.subjectType {
				return nil, errors.New("filament: a persistent form's subject must have the persistence model's type")
			}
			setting = f.subject
		}
		setting.authorize = f.persistence.authorizeRead

		bound, err := setting.context(here, key)
		if err != nil {
			return nil, err
		}
		if f.saveAction != nil && f.saveAction.replicate != nil {
			if parent := f.saveAction.resourceAction.parent; parent != nil {
				owner, err := parent.resolve(bound, false)
				if err != nil {
					return nil, err
				}
				parent.bindScope(bound, owner)
			}
			rememberReplicaSource(bound)
		}

		return bound, f.bindPivotOwner(bound)
	}

	return f.subject.context(here, key)
}

// ColumnSpan updates the form's span in its parent schema, as
// [ComponentBase.ColumnSpan] does for other components.
func (f *FormBase[Self]) ColumnSpan[V spanSetting](span V) Self {
	f.placement.span = f.placement.span.add("columnSpan", span)

	return f.self
}

// ColumnSpanFull spans every column by default, retaining larger breakpoints.
func (f *FormBase[Self]) ColumnSpanFull() Self {
	return f.ColumnSpan(ColumnSpans{"default": {Full: true}})
}

// ColumnStart sets the first grid column, counting from one.
func (f *FormBase[Self]) ColumnStart[V columnSetting](start V) Self {
	f.placement.start = f.placement.start.add("columnStart", start)

	return f.self
}

// ColumnOrder changes visual order without changing keyboard or reading order.
func (f *FormBase[Self]) ColumnOrder[V columnSetting](order V) Self {
	f.placement.order = f.placement.order.add("columnOrder", order)

	return f.self
}

// GridContainer makes the form a container for responsive grid queries.
func (f *FormBase[Self]) GridContainer[V bool | func(*Context) (bool, error)](condition V) Self {
	f.placement.container = NewProp[bool](condition)

	return f.self
}

// Columns overrides [Schema.Columns] inside the form, even when Schema is set later.
func (f *FormBase[Self]) Columns[V columnSetting](columns V) Self {
	f.childLayout.columns = f.childLayout.columns.add("columns", columns)

	return f.self
}

// Gap overrides [Schema.Gap] inside the form, independently of Columns.
func (f *FormBase[Self]) Gap[V spacingSetting](gap V) Self {
	f.childLayout.gap = newSpacing(gap)

	return f.self
}

// WithoutGap restores the form schema's gap setting.
func (f *FormBase[Self]) WithoutGap() Self {
	f.childLayout.gap = nil

	return f.self
}

// Dense overrides [Schema.Dense] inside the form.
func (f *FormBase[Self]) Dense[V spacingSetting](dense V) Self {
	f.childLayout.dense = newSpacing(dense)

	return f.self
}

// WithoutDense restores the form schema's density setting.
func (f *FormBase[Self]) WithoutDense() Self {
	f.childLayout.dense = nil

	return f.self
}

// Schema sets the fields and other components inside the form.
func (f *FormBase[Self]) Schema[V fixedSchemaContent](components V) Self {
	f.schema = fixedSchema(components)

	return f.self
}

// Header sets content above the form body. Its fields use the header state path.
func (f *FormBase[Self]) Header[V SlotContent](content V) Self {
	f.header = newContentSlot("header", content)

	return f.self
}

// WithoutHeader removes the content above the form body.
func (f *FormBase[Self]) WithoutHeader() Self {
	f.header = nil

	return f.self
}

// Footer sets content below the form body. Its fields use the footer state path.
func (f *FormBase[Self]) Footer[V SlotContent](content V) Self {
	f.footer = newContentSlot("footer", content)

	return f.self
}

// WithoutFooter removes the content below the form body.
func (f *FormBase[Self]) WithoutFooter() Self {
	f.footer = nil

	return f.self
}

// DefaultFormMaxItemsForProcessing is the most items a form's fields with items hold
// together from a request, unless [FormBase.MaxItemsForProcessing] sets another.
const DefaultFormMaxItemsForProcessing = 500

// MaxItemsForProcessing sets the most items the form's fields with items, such as
// nested repeaters, hold together from a request, [DefaultFormMaxItemsForProcessing] until
// it's set: an int, or a callback that works it out from ctx each time a
// request needs it. The callback gets the request but no form state, since
// the limit applies while the browser's values are read. A request with
// more fails with a 422. Each field's own [FieldBase.MaxItemsForProcessing] applies too.
func (f *FormBase[Self]) MaxItemsForProcessing[V int | func(ctx *Context) (int, error)](count V) Self {
	f.maxItemsForProcessing = NewProp[int](count)

	return f.self
}

// SubmitActionLabel sets the submit button's label from a string, a callback
// or an expression. An empty string hides the button.
func (f *FormBase[Self]) SubmitActionLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	f.submitActionLabel = NewProp[string](label)
	f.prepareSubmitAction()

	return f.self
}

// SubmitAction customizes a fresh submit action with the form's label.
// The callback may return a replacement or nil to keep the modified action.
// Pass false to remove the button or true to restore the default.
func (f *FormBase[Self]) SubmitAction[V func(*Action) *Action | bool](action V) Self {
	f.submitAction, _ = any(action).(func(*Action) *Action)
	f.submitActionRemoved = any(action) == false
	f.prepareSubmitAction()

	return f.self
}

// SuccessNotification shows a popup after a successful submission, replacing
// any title-only setting. Callbacks read the initial form state.
func (f *FormBase[Self]) SuccessNotification[V notificationSetting](notification V) Self {
	f.successNotification = newFormNotification(notificationProp(notification))

	return f.self
}

// SuccessNotificationTitle shows just this title after a successful
// submission, replacing the default "Saved" of ordinary forms. Callbacks and
// expressions read the initial form state. Blank text shows no popup.
func (f *FormBase[Self]) SuccessNotificationTitle[V textSetting](title V) Self {
	f.successNotification = newFormNotification(titleNotification(NewProp[string](title)))

	return f.self
}

// WithoutSuccessNotification shows no popup after a successful submission.
func (f *FormBase[Self]) WithoutSuccessNotification() Self {
	f.successNotification = formNotification{set: true}

	return f.self
}

// FailureNotification shows a popup when validation fails or a failure has no
// reason, replacing any title-only setting. An explicit reason from
// [Context.Failure] takes precedence.
func (f *FormBase[Self]) FailureNotification[V notificationSetting](notification V) Self {
	f.failureNotification = newFormNotification(notificationProp(notification))

	return f.self
}

// FailureNotificationTitle shows just this title when validation fails or a
// failure has no reason. Blank text shows no popup.
func (f *FormBase[Self]) FailureNotificationTitle[V textSetting](title V) Self {
	f.failureNotification = newFormNotification(titleNotification(NewProp[string](title)))

	return f.self
}

// formNotification is a form's popup for one submission outcome. An unset
// one shows the outcome's default, and a set one without a prop shows none.
type formNotification struct {
	prop *Prop[popup]
	set  bool
}

func newFormNotification(prop Prop[popup]) formNotification {
	return formNotification{prop: &prop, set: true}
}

func titleNotification(title Prop[string]) Prop[popup] {
	return NewProp[popup](func(ctx *Context) (popup, error) {
		text, err := title.Resolve(ctx)
		if err != nil || strings.TrimSpace(text) == "" {
			return popup{}, err
		}

		return popup{notificationContent: notificationContent{Title: text}}, nil
	})
}

func (n formNotification) resolve(ctx *Context, defaultTitle string) (*popup, error) {
	if !n.set {
		n = newFormNotification(titleNotification(NewProp[string](defaultTitle)))
	}
	if n.prop == nil {
		return nil, nil
	}
	value, err := n.prop.Resolve(ctx)
	if err != nil || value.Title == nil {
		return nil, err
	}

	return &value, nil
}

// SubmitDirectly posts a page form's fields only on submission, without
// component methods or live updates. Use Persistence or SubmitUsing for the
// operation. Forms in mounted surfaces must use ordinary submission.
func (f *FormBase[Self]) SubmitDirectly(condition bool) Self {
	f.submitDirectly = condition

	return f.self
}

// FillUsing loads the form's initial values each time the page renders,
// such as a record's attributes. fillUsing returns a value that encodes to a JSON
// object, or nil; fields without a value there use their defaults. Each field
// applies its FillUsing callback before converting its value to the type the
// frontend sends, so a select's numbers, such as integer IDs, become text.
// Calling it again replaces the callback.
func (f *FormBase[Self]) FillUsing[T any](fillUsing func(ctx *Context) (T, error)) Self {
	f.fillUsing = nil
	if fillUsing != nil {
		f.fillUsing = func(ctx *Context) (any, error) { return fillUsing(ctx) }
	}

	return f.self
}

// SubmitUsing handles a valid submission. values receives the values of the
// form's enabled, visible fields that are submitted, nested by state path,
// each after its SubmitUsing callback, and each repeater's as a
// list of its items, decoded into T, such as a struct with a json-tagged
// field for each one; so does ctx.State, as a [FormState]. The form then
// shows the values that [FormBase.FillUsing] loads. Calling it again replaces the handler.
//
// An empty text input, single select or single file upload submits null,
// so it needs a pointer in T unless it's required. A field that isn't
// submitted, such as a disabled or hidden one, is missing, so its field in T
// needs a pointer or the omitempty or omitzero tag option, as a method's
// arguments do with [NewMethod]. Otherwise, or when the values don't decode
// into T, the request fails with a 500 that names the field, since T doesn't
// fit the form.
//
// An error that submitUsing returns reaches web.Fail unchanged, so a web.Errorf
// error sets the response's status, except a *web.InputError, whose
// messages use the submitted values' paths. Repeater indexes refer to the
// submitted order. Messages without a reliable item match stay on the form.
func (f *FormBase[Self]) SubmitUsing[T any](submitUsing func(ctx *Context, values T) error) Self {
	return f.SubmitResultUsing(func(ctx *Context, values T) (any, error) { return nil, submitUsing(ctx, values) })
}

// SubmitResultUsing replaces SubmitUsing and returns a result for a surface's
// ApplyUsing callback or, without a handoff, the surface response.
func (f *FormBase[Self]) SubmitResultUsing[T, Result any](submitUsing func(ctx *Context, values T) (Result, error)) Self {
	f.throttlesSubmission = false
	f.submitUsing = func(ctx *Context) (any, error) {
		var values T
		if err := ctx.State.decode(&values); err != nil {
			return nil, fmt.Errorf("filament: the form's state doesn't fit its submit handler's type: %w", err)
		}

		return submitUsing(ctx, values)
	}

	return f.self
}

// Node returns the form's type. Its page renders it with its values from
// [FormBase.FillUsing].
func (f *FormBase[Self]) Node() Node {
	return Node{Type: "form"}
}

// formProps are the props of a form, as `FormProps` in `ui/core/contract.ts`
// types them.
type formProps struct {
	ExtraAttributes     map[string]any        `json:"extraAttributes,omitempty"`
	State               map[string]any        `json:"state"`
	EditBaseline        string                `json:"editBaseline,omitempty"`
	BaselineState       map[string]any        `json:"baselineState,omitempty"`
	Realtime            *realtimeSubscription `json:"realtime,omitempty"`
	SubmitActionLabel   any                   `json:"submitActionLabel"`
	SuccessNotification *popup                `json:"successNotification,omitempty"`
	FailureNotification *popup                `json:"failureNotification,omitempty"`
	SubmitDirectly      bool                  `json:"submitDirectly,omitzero"`
	RefreshPage         bool                  `json:"refreshPage,omitzero"`
	RequiresRequestID   bool                  `json:"requiresRequestId,omitzero"`
	UsesFreshDefaults   bool                  `json:"usesFreshDefaults,omitzero"`
	LocalItems          *localItems           `json:"localItems,omitempty"`
}

func (f *formSettings) prepareSubmitAction() {
	label, configure := f.submitActionLabel, f.submitAction
	f.submitActionSlot = nil
	if text, fixed := label.Value(); configure == nil || (fixed && text == "") {
		return
	}
	// Only configure the final declaration, once across all resolutions of this form.
	f.submitActionSlot = sync.OnceValue(func() *slot {
		action := NewAction("submit").Submit()
		action.label = label

		return footerSlot("submitAction", NewSchema(configureFooterAction(action, configure)))
	})
}

func (f *formSettings) schemaWithActions() *Schema {
	if f.header == nil && f.footer == nil && f.submitActionSlot == nil {
		return f.schema
	}
	schema := f.schema.snapshot()
	if f.header != nil {
		schema.components = append([]Component{f.header}, schema.components...)
	}
	if f.footer != nil {
		schema.components = append(schema.components, f.footer)
	}
	if f.submitActionSlot != nil {
		schema.components = append(schema.components, f.submitActionSlot())
	}

	return schema
}

func (f *formSettings) isViewForm() bool {
	return f.subject.value != nil && f.subject.value.view != nil
}

// tree returns the form's components resolved for state, the values of the
// form whose absolute key is key. Two components with the same key, which
// only a [ComponentBase.Schema] callback can make once the app started, fail the request.
func (f *formSettings) tree(ctx context.Context, key string, state *FormState) (*tree, error) {
	return f.treeForEdits(ctx, key, state, nil)
}

func (f *formSettings) treeForEdits(ctx context.Context, key string, state *FormState, edits map[string]draftEdit) (*tree, error) {
	if resolved := memoOf(ctx).tree(key, state); resolved != nil {
		resolved.forget()

		return resolved, nil
	}

	mode := resolveMode{live: true, viewing: f.isViewForm(), direct: f.submitDirectly, ctx: ctx, state: state, draftEdits: edits}
	if f.persistence != nil {
		mode.owner = ctx.(*Context).subject
		mode.canRead = f.persistence.canRead
	}
	resolved, err := resolveTree(f.schemaWithActions(), levels(key), mode)
	if err != nil {
		return nil, err
	}
	if err := f.checkPivotFields(resolved); err != nil {
		return nil, err
	}

	memoOf(ctx).keepTree(key, resolved)

	return resolved, nil
}

func (f *formSettings) openingState(ctx context.Context, key string, opened bool) (*FormState, error) {
	if f.beforeFill != nil {
		if err := f.beforeFill(newContext(ctx, nil)); err != nil {
			return nil, err
		}
	}
	if f.prepareView != nil {
		if err := f.prepareView(newContext(ctx, nil)); err != nil {
			return nil, err
		}
	}
	var state *FormState
	var err error
	if opened {
		state, err = f.initialStateFrom(ctx, key, f.openedFrom[0])
	} else {
		state, err = f.initialState(ctx, key)
	}
	if err != nil {
		return nil, err
	}
	if f.afterFill != nil {
		if err := f.afterFill(at(ctx, whereOf(ctx), state)); err != nil {
			return nil, err
		}
	}

	return state, nil
}

// render returns the form as its page sends it, at the absolute key key, with
// its initial values from [FormBase.FillUsing]. The state of any form around
// it is ignored.
func (f *formSettings) render(ctx context.Context, key string, fill map[string]any) (wireNode, error) {
	// Opening prepares display data after the before-fill hook.
	bound, err := f.bindSubject(ctx, key)
	if err != nil {
		return wireNode{}, err
	}
	ctx = bound

	// A protected form opened from stored values compares the draft with the
	// baseline. After a save, the form reloads its subject's values instead.
	opened := f.openedFrom != nil && f.protectAgainstConflicts && bound.subjectInstance() != nil
	state, err := f.openingState(ctx, key, opened)
	if err != nil {
		return wireNode{}, err
	}
	if f.openingArgument != "" && !bound.where.disabled {
		// Field conversions expect the same JSON numbers as a normal form fill.
		input, err := wire.Object(bound.mount[f.openingArgument])
		if err != nil {
			return wireNode{}, badSurfaceArguments(ctx)
		}
		if len(input) > 0 {
			// Keep only server values as the baseline for protected fields.
			memoOf(ctx).keepFill(key, state)
			state, err = f.restoreState(ctx, key, true, argumentSource(ctx, input))
			if err != nil {
				return wireNode{}, err
			}
		}
	}

	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return wireNode{}, err
	}

	if err := resolved.checkFill(at(ctx, whereOf(ctx), state), fill); err != nil {
		return wireNode{}, err
	}
	children, err := resolved.renderRoots(ctx, state)
	if err != nil {
		return wireNode{}, err
	}

	// Form settings read the initial state as the fields' settings do.
	around := whereOf(ctx)
	around.tree = resolved
	settings := at(ctx, around, state)

	var submitActionLabel string
	if !f.submitActionRemoved && f.submitAction == nil {
		submitActionLabel, err = f.submitActionLabel.Resolve(settings)
		if err != nil {
			return wireNode{}, err
		}
	}
	successTitle := localization.Get(ctx, "filament-forms::components.form.notifications.saved.title")
	if f.submitDirectly {
		successTitle = ""
	}
	successNotification, err := f.successNotification.resolve(settings, successTitle)
	if err != nil {
		return wireNode{}, err
	}
	failureNotification, err := f.failureNotification.resolve(settings, "")
	if err != nil {
		return wireNode{}, err
	}

	held, err := flat(ctx, resolved, state)
	if err != nil {
		return wireNode{}, err
	}

	attributes, err := resolveAttributesWithID(settings, f.extraAttributes, f.id)
	if err != nil {
		return wireNode{}, err
	}

	baseline, updates, err := f.editBaseline(bound, key, state, resolved, held, nil, nil)
	if err != nil {
		return wireNode{}, err
	}
	var baselineState map[string]any
	if opened {
		draft, err := f.initialStateFrom(ctx, key, f.openedFrom[1])
		if err != nil {
			return wireNode{}, err
		}
		drafted, err := f.tree(ctx, key, draft)
		if err != nil {
			return wireNode{}, err
		}
		baselineState = held
		if held, err = flat(ctx, drafted, draft); err != nil {
			return wireNode{}, err
		}
	}
	placement, err := f.placement.resolve(settings)
	if err != nil {
		return wireNode{}, err
	}
	layout, err := f.childLayout.apply(f.schema).resolve(settings)
	if err != nil {
		return wireNode{}, err
	}
	surfaces, err := f.surfaces.render(settings)

	return wireNode{
		Type:              "form",
		Key:               key,
		wireGridPlacement: placement,
		Props: formProps{
			ExtraAttributes: attributes, State: held, EditBaseline: baseline, BaselineState: baselineState, Realtime: updates,
			SubmitActionLabel: wire.TextOrNull(submitActionLabel), SubmitDirectly: f.submitDirectly,
			RefreshPage:         f.refreshPage != nil,
			RequiresRequestID:   f.requiresRequestID,
			UsesFreshDefaults:   f.usesFreshDefaults,
			SuccessNotification: successNotification, FailureNotification: failureNotification,
			LocalItems: f.localItems(ctx, resolved, children),
		},
		Schema:       children,
		SchemaLayout: layout,
		Surfaces:     surfaces,
	}, err
}

// A direct POST validates and submits without draft updates or a reload.
func (f *formSettings) submitOnce(ctx context.Context, key string, input map[string]any) error {
	bound, state, _, err := f.requestTree(ctx, key, input, f.submittedSource(ctx, input, true))
	if err != nil {
		return err
	}

	failure, err := f.handleSubmit(bound, key, state, NewFormState(nil), &methodRequest{State: input}, nil, nil, nil)
	if failure != nil {
		return failure.inputError(key)
	}

	return err
}

// changedValue reports whether the value the browser sent differs from the
// form's, comparing them as JSON so a number's Go type doesn't matter.
func changedValue(sent, held any) bool {
	sent, sentErr := normalize(sent)
	held, heldErr := normalize(held)

	return sentErr != nil || heldErr != nil || !reflect.DeepEqual(sent, held)
}

// handleSubmit validates state and passes the values of the enabled, visible
// fields that are submitted, and of the hidden or disabled ones that opt in,
// nested by state path, to the submit handler, each after its
// SubmitUsing callback, and each repeater's as a list of its
// items. It returns the validation messages, or nil once the handler succeeded.
//
// An item scope collects just one item's values. A component scope checks
// the component and its descendants, keeping normalized siblings for comparisons.
func (f *formSettings) handleSubmit(ctx context.Context, key string, state, values *FormState, request *methodRequest, surface *surfaceCall, response *methodResponse, only *submissionScope) (*submissionErrors, error) {
	// Direct posts submit without a method response. Parent validation only collects values.
	submitting := response != nil || f.submitDirectly
	if f.saveAction != nil && f.saveAction.save.beforeValidate != nil && submitting {
		if err := f.saveAction.save.beforeValidate(at(ctx, whereOf(ctx), state)); err != nil {
			if response == nil {
				return nil, err
			}
			result, err := resolveActionOutcome(nil, err)
			response.setResult(result, request.Method)

			return nil, err
		}
	}
	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return nil, err
	}
	owner := -1
	if only != nil && only.path == "" {
		owner = resolved.indexOf(only.component)
		// A hook may remove its own component. Keep its accepted fields in
		// that case, but evaluate their settings against the changed draft.
		if owner < 0 && only.writingTree != nil {
			resolved = only.writingTree
			resolved.forget()
			owner = resolved.indexOf(only.component)
		}
		if err := resolved.checkScope(ctx, owner, submitting); err != nil {
			return nil, err
		}
		if only.validatedPaths == nil {
			only.validatedPaths = []string{}
		}
	}

	invalid := map[string]any{}
	// Membership means the field participates. The value distinguishes an
	// explicit submission (including null) from a restored or defaulted value.
	persisted := map[int]bool{}
	paths := submittedLists{}

	// Rules see SubmittedState even for fields that aren't submitted, and
	// the protected value of each hidden or disabled field.
	validating := copyState(state)
	converted := map[int]any{}
	var initial initialValues
	resolveInitialValue := func(here *Context, entry *entry) (any, error) {
		value, found, err := f.initialValue(ctx, key, resolved, &initial, state, entry.path)
		if err != nil || found {
			return cloneValue(value), err
		}
		if entry.field.hasDefault && entry.hasFixedDefault(ctx) {
			return entry.field.defaultValue(here, state)
		}

		return nil, nil
	}

	type ruled struct {
		index    int
		here     *Context
		resolved ResolvedField
	}

	var checks []ruled

	var leftOut, unvalidated, skipped, repeaters, pending []int
	repeaterPositions := map[string]int{}
	transforms := map[string][]int{}
	saving := submitting && (f.submitUsing != nil || f.persistence != nil)

	submitField := func(index int, here *Context) error {
		entry := &resolved.entries[index]
		value, err := entry.field.SubmitValue(newContext(here, state), converted[index])
		if err != nil {
			return err
		}
		// A validating action needs the draft's references, not permanent copies.
		if field, ok := entry.component.(uploadStorage); ok && saving {
			store, move, save, err := field.FileStorage(here)
			if err != nil {
				return err
			}
			if store {
				canStore := owner < 0 || f.persistence != nil || f.fillUsing != nil
				value, err = here.CurrentUpload().storeSubmitted(value, move, save, &request.moves, canStore)
				if err != nil {
					return err
				}
			}
		}
		if field, ok := entry.component.(attachmentStorage); ok && saving && entry.upload != nil {
			value, err = field.SaveFileAttachments(newContext(here, state), value)
			if err != nil {
				return err
			}
		}
		submittedValue, err := entry.field.applySubmitUsing(newContext(here, state), value)
		if err != nil {
			return err
		}
		values.Set(entry.path, submittedValue)

		return nil
	}

	inside := func(index int, outers []int) bool {
		for parent := resolved.entries[index].parent; parent >= 0; parent = resolved.entries[parent].parent {
			if slices.Contains(outers, parent) {
				return true
			}
		}

		return false
	}

	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		field := entry.field
		if only != nil && only.path != "" && !strings.HasPrefix(entry.path, only.path+".") {
			continue
		}
		inScope := owner < 0 || resolved.inComponent(index, owner)
		if owner >= 0 && inScope && !only.seen[entry.path] {
			hidden, err := resolved.schemaHidden(ctx, index, state)
			if err != nil {
				return nil, err
			}
			if !hidden {
				only.seen[entry.path] = true
				only.validatedPaths = append(only.validatedPaths, entry.path)
			}
		}
		if entry.itemSchema() != nil {
			// Even a numeric item key isn't a position in an omitted list.
			paths[entry.path] = submittedItems{}
		}

		// A field's slots and items cannot opt back into a skipped subtree.
		if inside(index, skipped) {
			continue
		}

		if field.linksUnavailable {
			skipped = append(skipped, index)

			continue
		}

		// Loading a newly revealed collection doesn't mean the browser
		// submitted it. Only an explicit list can replace the stored rows.
		if _, sent := request.State[entry.path].([]any); !sent && f.persistence != nil && field.relationship != nil {
			skipped = append(skipped, index)

			continue
		}

		here, err := resolved.contextAround(ctx, index, state)
		if err != nil {
			return nil, err
		}

		fieldResolved, err := field.resolve(here, state)
		if err != nil {
			return nil, err
		}

		// The form keeps the stored value, but a request that changes it is refused rather than ignored.
		if inScope && fieldResolved.updateDenied {
			sent, ok := getPath(request.State, entry.path)
			if !ok {
				// The browser sends each field's value under its state path.
				sent, ok = request.State[entry.path]
			}
			held := state.Get(entry.path)
			// The browser holds a collection as its item keys.
			if field.itemSchema != nil {
				ok = ok && !slices.Equal(itemKeys(sent), itemKeys(held))
			} else {
				ok = ok && changedValue(sent, held)
			}
			if ok {
				denial, err := componentAttributeDenial(here, field.attributeCase, true)
				if err != nil {
					return nil, err
				}
				if denial != nil {
					invalid[entry.path] = attributeDenialMessage(here, denial)
					skipped = append(skipped, index)

					continue
				}
			}
		}

		if fieldResolved.disabled || fieldResolved.hidden {
			anyway, err := resolved.submittedAnyway(ctx, index, state, fieldResolved)
			if err != nil {
				return nil, err
			}

			if !anyway {
				skipped = append(skipped, index)

				continue
			}
		}

		// Derived values may depend on user input. A reference restored from
		// the server may no longer be available. Both still need validation.
		fromServer := false
		if fieldResolved.disabled || fieldResolved.hidden {
			if fromServer, err = resolved.pathLocked(ctx, entry.path, state); err != nil {
				return nil, err
			}
		}

		// Submission follows the component tree, even for slots that share sibling paths.
		withinLeftOut := inside(index, leftOut)

		// A read-only draft may have become editable since it was opened.
		// Validate null against the current links, but only an explicit list can replace them.
		value := state.Get(entry.path)
		submitted := false
		if value == nil && field.linkedKeys != nil {
			value, err = field.toBrowser(here, state, value)
			if err != nil {
				return nil, err
			}
		} else if !withinLeftOut {
			if submitted, err = field.submitted.resolve(here, state); err != nil {
				return nil, err
			}
		}

		// Opting out of validation also excludes fields inside the owner.
		optedOut := inside(index, unvalidated)
		if !submitted && !optedOut {
			validated, err := field.validated.resolve(here, state)
			if err != nil {
				return nil, err
			}

			optedOut = !validated
		}

		value, err = field.normalizeState(here, value)
		if err != nil {
			return nil, err
		}

		validate := inScope && !optedOut && (!fromServer || field.deriveUsing != nil || submitted && field.ValidatesProtectedState()) && (only == nil || only.validate)

		if validate {
			here.where.validationValues = validating
			here.where.validatingItem = only != nil && only.path != "" && only.path == here.repeater.itemDataPath()
			if err := field.resolveValidation(here, state, &fieldResolved); err != nil {
				return nil, err
			}
			if fieldResolved.nestedRules, err = field.NestedRecursiveValidationRules(here); err != nil {
				return nil, err
			}

			if f.schema == nil || !f.schema.editsDraft {
				fieldResolved.ResolveInitialValue = func() (any, error) { return resolveInitialValue(here, entry) }
			}
			message, err := field.validate(here, value, state, fieldResolved)
			if err != nil {
				return nil, err
			}

			if message != "" {
				if fieldResolved.showAll {
					invalid[entry.path] = []string{message}
				} else {
					invalid[entry.path] = message
				}
				if _, text := value.(string); text {
					validating.Set(entry.path, value)
				}

				continue
			}

			checks = append(checks, ruled{index: index, here: here, resolved: fieldResolved})
		}

		if entry.itemSchema() == nil && !optedOut {
			if converted[index], err = field.toSubmitted(here, state, value); err != nil {
				return nil, err
			}

			validating.Set(entry.path, converted[index])
		} else if _, text := value.(string); text {
			validating.Set(entry.path, value)
		}

		if !submitted {
			if !withinLeftOut {
				leftOut = append(leftOut, index)
			}

			if optedOut {
				unvalidated = append(unvalidated, index)
			}

			continue
		}

		if !inScope || owner >= 0 && !submitting {
			continue
		}

		_, persisted[index] = request.State[entry.path]
		if entry.itemSchema() != nil {
			// Check the attribute only if its own repeater submits, before the
			// relationship takes over the shared list's selectors below.
			if edit := editing(ctx); edit != nil && resolved.collectionSource(index) != index {
				binding := resolved.editListAttribute(index, state)
				if before, known := edit.original.Fields[binding]; known {
					if before.Stored != entry.storedAttribute() {
						return nil, errEditStructure
					}
				} else if entry.owner != nil && entry.owner.instance != nil && edit.original.Records[resolved.editOwner(index, state)] != recordFingerprint(entry.owner.instance) {
					return nil, errEditStructure
				}
			}
			// Keep the parent's position before its nested lists, but let a
			// submitting relationship supply the shared list's record selectors.
			if position, shared := repeaterPositions[entry.path]; !shared {
				repeaterPositions[entry.path] = len(repeaters)
				repeaters = append(repeaters, index)
			} else if field.relationship != nil {
				repeaters[position] = index
			}
			if field.submitUsing != nil {
				transforms[entry.path] = append(transforms[entry.path], index)
			}

			continue
		}

		pending = append(pending, index)
	}

	// Rules read a field with items as callbacks do, when they read another
	// shape.
	ruleValues := map[string]any{}
	for _, entry := range resolved.entries {
		if entry.field == nil || entry.field.ItemSchema() == nil {
			continue
		}
		if value, found := getPath(validating, entry.path); found {
			if shaped := entry.field.CallbackState(value); !reflect.DeepEqual(shaped, value) {
				ruleValues[entry.path] = shaped
			}
		}
	}

	// Rules run once every field's value is in place, so they can read the
	// fields after them. A path keeps its first message, or its list of them.
	for _, check := range checks {
		entry := &resolved.entries[check.index]
		if _, failed := invalid[entry.path]; failed {
			continue
		}

		messages, err := entry.field.checkRules(check.here, state, validating, ruleValues, entry.container, check.resolved)
		if err != nil {
			return nil, err
		}

		if check.resolved.showAll && len(messages) > 0 {
			invalid[entry.path] = messages
		} else if len(messages) > 0 {
			invalid[entry.path] = messages[0]
		}
	}

	if len(invalid) > 0 {
		if owner >= 0 && !submitting {
			// Keep fields revealed by a hook editable, but not if the hook
			// removed or hid their scope. Preserve only the draft we validated.
			only.validationDraft = nil
			if resolved != only.writingTree {
				hidden, _, _, err := resolved.hiddenDisabled(ctx, owner, state)
				if err != nil {
					return nil, err
				}
				if !hidden {
					only.validationDraft = copyState(state)
					only.validationDraft.written = maps.Clone(state.written)
				}
			}
		}

		return &submissionErrors{Errors: invalid}, nil
	}
	if owner >= 0 {
		if !submitting {
			return nil, nil
		}
		seen := map[string]bool{}
		for _, index := range resolved.fields() {
			path := resolved.entries[index].path
			if persisted[index] && !seen[path] && !resolved.inItem(index) {
				only.savedPaths = append(only.savedPaths, path)
				seen[path] = true
			}
		}
		if len(only.savedPaths) == 0 {
			return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Status(ctx, http.StatusUnprocessableEntity))
		}
	}
	if submitting && f.schema != nil && f.schema.editsDraft {
		// Only the parent form submits values. Preserve its temporary uploads,
		// helper fields and nested item keys after validating the editor.
		values = collect(resolved, state, "")
		pending, repeaters = nil, nil
	}

	// A retry must not store uploads or repeat field transformations. Fingerprint
	// the browser's stable input, not the file paths or values they produce.
	var attempt *actionAttempt
	if response != nil && f.saveAction != nil && f.saveAction.retryable {
		claiming := newContext(ctx, state)
		claiming.where.tree = resolved
		if err := f.checkSaveArguments(claiming, request); err != nil {
			return nil, err
		}
		if err := f.saveAction.checkExecution(claiming); err != nil {
			return nil, err
		}
		attempt, err = f.saveAction.prepareAttempt(claiming, request.State)
		if err != nil {
			return nil, err
		}
		if attempt.previous.Outcome != "" {
			response.setResult(attempt.replay(claiming), request.Method)

			return nil, nil
		}
		markActionUncertain(claiming)
		// The database driver may still read the context used to claim the receipt.
		claimed := *claiming
		claimed.Context = context.WithValue(claiming.Context, receiptIDKey{}, attempt.id)
		ctx = &claimed
	}

	var declared []Component
	if submitting && (f.persistence != nil || surface != nil && surface.applying && surface.modal.persistsForm) {
		if err := resolved.checkRelationshipPaths(0); err != nil {
			return nil, err
		}
		declared, err = resolved.persistenceSchema(ctx, state, resolved.roots, persisted)
		if err != nil {
			return nil, err
		}
	}
	for _, index := range repeaters {
		entry := &resolved.entries[index]
		if edit := editing(ctx); edit != nil && entry.field.relationship != nil {
			if edit.blockedLists[resolved.editPath(index, state)] {
				return nil, errEditStructure
			}
			here := resolved.contextFor(ctx, index, copyState(state))
			here.subject = entry.owner
			if err := entry.field.relationship.checkMembers(here, resolved.editRelativePath(index)); err != nil {
				return nil, err
			}
		}
		value, _ := getPath(state, entry.path)
		values.Set(entry.path, entry.field.itemSkeleton(value))
	}
	for _, index := range pending {
		here, err := resolved.contextAround(ctx, index, state)
		if err != nil {
			return nil, err
		}
		if err := submitField(index, here); err != nil {
			return nil, err
		}
	}

	// Collections inside others become lists or maps first, while the outer
	// ones' items still have their keys.
	for _, index := range slices.Backward(repeaters) {
		entry := &resolved.entries[index]
		held, _ := values.Get(entry.path).(Items)
		items := make(Items, 0, len(held))
		for _, item := range held {
			if !slices.ContainsFunc(resolved.fieldsAt(entry.path), func(owner int) bool {
				_, participates := persisted[owner]

				return participates && !resolved.entries[owner].field.ShouldSubmitItem(item.Values)
			}) {
				items = append(items, item)
			}
		}

		// A simple repeater's items each become the value of the one field
		// they hold.
		simple := entry.field.SimpleItem()
		list := make([]any, 0, len(items))
		for _, item := range items {
			if simple != "" {
				value, _ := getPath(item.Values, simple)
				list = append(list, value)
			} else {
				list = append(list, item.Values)
			}
		}

		var submittedValue any = list
		var named map[string]string
		if keyName, valueName := entry.field.MapItem(); keyName != "" {
			submittedValue, named = mapItems(items, keyName, valueName)
		}
		untransformed := submittedValue
		for _, owner := range slices.Backward(transforms[entry.path]) {
			// A callback can reorder the list in place.
			here := resolved.contextFor(ctx, owner, state)
			submittedValue, err = resolved.entries[owner].field.applySubmitUsing(newContext(here, state), cloneValue(submittedValue))
			if err != nil {
				return nil, err
			}
			if !reflect.DeepEqual(untransformed, submittedValue) {
				items, named = nil, nil
			}
		}
		if edit := editing(ctx); edit != nil && entry.field.relationship != nil && edit.changedChildren[resolved.editPath(index, state)] != "" {
			if !sameEditSelectors(list, submittedValue, entry.field.ItemIdentity()) {
				return nil, errEditStructure
			}
		}

		keys := itemKeys(items)
		if simple != "" {
			for position := range keys {
				keys[position] = join(keys[position], simple)
			}
		}
		paths[entry.path] = submittedItems{keys: keys, named: named}
		values.Set(entry.path, submittedValue)
	}

	if !submitting {
		return nil, nil
	}

	// The handler's own validation errors show under the fields they name,
	// as the form's do.
	var result any
	writing := newContext(ctx, values).writing()
	writing.where.tree = resolved
	// The values already have their submitted shape.
	writing.collections = nil
	if f.saveAction != nil {
		err = f.submitSave(writing, state, declared, request, response, attempt)
		if response != nil {
			if request.saved {
				request.applied = surface != nil && surface.applying
			} else if failure := paths.validationErrors(err); failure != nil {
				return failure, nil
			}
		}

		return nil, err
	}
	if f.persistence != nil {
		err = f.persistence.save(writing, declared, f.submitDirectly)
	} else if f.submitUsing != nil {
		if len(request.Arguments) > 0 {
			arguments := make(map[string]any, len(writing.mount)+len(request.Arguments))
			maps.Copy(arguments, writing.mount)
			maps.Copy(arguments, request.Arguments)
			writing.mount = arguments
		}
		result, err = f.submitUsing(writing)
		if f.protectAgainstConflicts && errors.Is(err, ErrEditConflict) {
			response.Conflict = editFailure("")

			return nil, nil
		}
	}
	// A direct POST needs the original validation errors, including the bag
	// and every message, rather than a component method's response.
	if response == nil {
		return nil, err
	}
	// A failed handoff cannot undo a completed submission.
	request.saved = err == nil && saving && editing(ctx) == nil
	if err == nil && surface != nil && surface.applying {
		surface.owner.actionFields = declared
		if surface.modal.actionSubject != nil {
			surface.owner.State = values
			surface.owner.actionInputPaths = slices.Collect(maps.Keys(request.State))
			mount := make(map[string]any, len(surface.owner.mount)+1)
			maps.Copy(mount, surface.owner.mount)
			mount["another"] = request.Arguments["another"]
			surface.owner.mount = mount
		}
		result, err = surface.modal.apply(surface.owner, values, result)
		if err != nil {
			if request.saved {
				return nil, err
			}
			result, err = resolveActionOutcome(result, err)
		}
		if outcome, interrupted := result.(actionOutcome); interrupted {
			if request.saved {
				return nil, fmt.Errorf("filament: handoff interrupted after saving: %s", outcome.outcome)
			}
			response.setResult(outcome, request.Method)

			return nil, nil
		}
		request.applied = err == nil
	}

	if failure := paths.validationErrors(err); failure != nil {
		return failure, nil
	}

	if err == nil {
		writing.publishSubjects()
		if surface != nil {
			response.setResult(result, request.Method)
		}
	}

	return nil, err
}

type submissionScope struct {
	path            string
	validate        bool
	component       string
	writingTree     *tree
	validationDraft *FormState
	validatedPaths  []string
	savedPaths      []string
	seen            map[string]bool
}

func (t *tree) checkScope(ctx context.Context, owner int, submitting bool) error {
	if owner < 0 {
		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	if submitting && t.inItem(owner) {
		return web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Status(ctx, http.StatusUnprocessableEntity))
	}

	return nil
}

// submittedLists holds the submitted items of each collection, by its browser
// path.
type submittedLists map[string]submittedItems

// submittedItems finds the browser path of a submitted value inside its
// collection.
type submittedItems struct {
	// keys are the item keys of a list by position, including the field name
	// a simple repeater drops.
	keys []string
	// named are the paths of the values of a map by key, or nil for a list.
	named map[string]string
}

// mapItems returns the values of items by their keys, and the path of each
// value inside the collection. An unvalidated key can hold anything.
func mapItems(items Items, keyName, valueName string) (map[string]any, map[string]string) {
	values, paths := map[string]any{}, map[string]string{}
	for _, item := range items {
		var key string
		switch value, _ := getPath(item.Values, keyName); value := value.(type) {
		case string:
			key = value
		case json.Number:
			key = value.String()
		}
		if key != "" {
			values[key], _ = getPath(item.Values, valueName)
			paths[key] = join(item.Key, valueName)
		}
	}

	return values, paths
}

func (s *submissionErrors) inputError(key string) error {
	var invalid validation.Errors
	for path, messages := range s.Errors {
		switch messages := messages.(type) {
		case string:
			invalid.Add(path, messages)
		case []string:
			for _, message := range messages {
				invalid.Add(path, message)
			}
		}
	}
	for _, message := range s.FormErrors {
		invalid.Add(key, message)
	}

	return &web.InputError{Fields: invalid}
}

func (s submittedLists) validationErrors(err error) *submissionErrors {
	inputError, ok := errors.AsType[*web.InputError](err)
	if !ok || len(inputError.Fields) == 0 || web.StatusOf(err) != http.StatusUnprocessableEntity {
		return nil
	}
	if _, resolved := errors.AsType[associationInputError](err); resolved {
		s = nil
	}

	failure := &submissionErrors{}
	for path, messages := range inputError.Fields.All() {
		field, mapped := s.field(path)
		if !mapped {
			failure.FormErrors = append(failure.FormErrors, messages...)
		} else if _, seen := failure.Errors[field]; !seen && len(messages) > 0 {
			if failure.Errors == nil {
				failure.Errors = map[string]any{}
			}
			failure.Errors[field] = messages[0]
		}
	}

	return failure
}

func (s submittedLists) field(path string) (string, bool) {
	var field string
	segments := strings.Split(path, ".")
	for index, segment := range segments {
		if items, collection := s[field]; collection {
			if items.named != nil {
				// The rest of the path is one key, which can contain dots.
				value, found := items.named[strings.Join(segments[index:], ".")]

				return join(field, value), found
			}
			keys := items.keys
			position, err := strconv.Atoi(segment)
			if err != nil || position < 0 || position >= len(keys) || strconv.Itoa(position) != segment {
				return "", false
			}
			segment = keys[position]
		}
		field = join(field, segment)
	}

	return field, true
}

func (f *formSettings) requestTree(ctx context.Context, key string, input map[string]any, source fieldSource) (*Context, *FormState, *tree, error) {
	bound, err := f.bound(ctx, key)
	if err != nil {
		return nil, nil, nil, err
	}
	if f.persistence != nil {
		bound.Context = context.WithValue(bound.Context, editFillKey{}, map[relatedKey]any{})
	}
	state, err := f.restoreState(bound, key, true, source)
	if err != nil {
		return nil, nil, nil, err
	}
	// Uploads trust existing files the server fills, never values only the
	// browser sent. A surface's forms can fill from its mount arguments or a
	// parent's draft, so they trust nothing.
	if memo := memoOf(bound); memo != nil && memo.owner == nil {
		memo.filling[key] = func() (*FormState, error) { return f.filled(bound, key) }
	}
	resolved, err := f.browserTree(bound, key, state, input)

	return bound, state, resolved, err
}

// Siblings and hooks can replace the field at a path that was already filled.
// Check each resolved field while it still holds the value the browser sent.
func (f *formSettings) browserTree(ctx context.Context, key string, state *FormState, input map[string]any) (*tree, error) {
	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return nil, err
	}
	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		value := input[entry.path]
		if value == nil {
			continue
		}
		if current, ok := getPath(state, entry.path); ok && reflect.DeepEqual(current, value) {
			if err := entry.field.ValidateBrowserState(ctx, entry.path, value); err != nil {
				return nil, err
			}
		}
	}

	return resolved, nil
}

// call runs a method of the form, whose absolute key is key, or of a
// component inside it, for request, with the values the browser sent, and
// returns the response. ok is false when the form has no such component or
// method, or the component is hidden.
//
// A reading method, such as a select's search, may run alongside the form's
// other requests, so its changes to the values are dropped, and the response
// holds only its Result.
//
// The form's afterStateUpdated and submit, and the writing methods of the
// components inside it, such as a repeater's add, send the user's changes,
// which [formSettings.applyChanges] runs. The response holds the State they changed,
// by state path. submit then validates the values and returns Errors by
// state path, or runs the form's submit handler and returns Submitted with
// the form's state and schema as they load again. Otherwise the form renders
// again, as its Schema, or as Nodes by absolute key when everything that
// changed renders partially. A disabled component's writing method, before
// or after the hooks, fails with a 403.
func (f *formSettings) call(ctx context.Context, key string, request *methodRequest, surface *surfaceCall) (response methodResponse, ok bool, err error) {
	submitting := request.Component == key && request.Method == submit
	refreshing := request.Component == key && request.Method == "filament:refreshForm"
	if submitting || refreshing || request.Method == "action" || request.EditBaseline != "" {
		defer func() {
			for _, finish := range request.moves {
				finish(request.saved)
			}
			if !request.saved && errors.Is(err, errEditStructure) {
				response, ok, err = methodResponse{Conflict: editFailure("structure")}, true, nil
			}
		}()
	}

	var original *editProof
	joining := request.Component == key && request.Method == "filament:authorizeForm"
	if refreshing || joining || request.EditBaseline != "" || (f.protectAgainstConflicts && submitting) {
		bound, err := f.bound(ctx, key)
		if err != nil {
			return response, true, err
		}
		protected := f.protectAgainstConflicts && bound.subjectInstance() != nil
		if joining || refreshing {
			if !protected {
				return response, false, nil
			}
			if _, scoped := request.Arguments["scope"]; joining || scoped {
				updates, err := subscription(bound, key, "form", f.realtime, f.subjectKey, nil)
				if err != nil || !updates.matches(request) {
					return response, false, err
				}
				if joining {
					response.Result, err = updates.authorize(bound, request)

					return response, true, err
				}
			}
			if request.EditBaseline == "" {
				return response, true, wire.InvalidArguments("editBaseline", localization.Get(ctx, "filament-forms::validation.form.edit_baseline_required"))
			}
		}
		if protected {
			original, response.Conflict = openEdit(bound, request.EditBaseline, submitting || refreshing)
			if response.Conflict != nil {
				return response, true, nil
			}
			if submitting || refreshing || request.Method == "action" && original != nil {
				bound.Context = context.WithValue(bound.Context, editProofKey{}, original)
				ctx = bound
			}
		} else if request.EditBaseline != "" {
			return methodResponse{Conflict: editFailure("reload")}, true, nil
		}
	}

	input := f.submittedSource(ctx, request.State, true)
	bound, state, resolved, err := f.requestTree(ctx, key, request.State, input)
	if err != nil {
		return response, true, err
	}
	if refreshing {
		return f.refreshEdit(bound, key, state, resolved, original, request)
	}
	ctx = bound

	if request.Method == "filament:load" {
		return resolved.load(ctx, request.Component, request.Arguments, state)
	}
	if request.Method == "filament:refresh" {
		return resolved.callPolling(ctx, request, state)
	}

	var write *formWrite
	if request.Component != key || (request.Method != afterStateUpdated && request.Method != submit) {
		method, here, found, err := f.lookup(bound, key, request, resolved, copyState(state))
		if !found || err != nil {
			return response, found, err
		}
		if request.readOnly && (method.writes || method.isolated) {
			return response, true, errForbiddenSurface(ctx)
		}
		if !method.writes {
			result, err := method.call(here, request.Arguments)
			response.setResult(result, request.Method)

			return response, true, err
		}
		write = &formWrite{original: original, response: &response}
		if request.Component != key {
			index := resolved.indexOf(request.Component)
			write.identities = resolved.itemIdentities(index, state)
			write.validatesParent = resolved.validatingAction(request.Component) != nil
			if method.settlesUpdates {
				write.pendingMethod = &resolved.entries[index]
			}
		}
	} else if request.readOnly {
		return response, true, errForbiddenSurface(ctx)
	}

	if original != nil && f.persistence == nil {
		state, resolved, err = f.restoreManualDraft(bound, key, state, resolved, original, request, false)
		if err != nil {
			return response, true, err
		}
	}

	applied, ok, err := f.applyChanges(bound, key, request, resolved, state, input, write, original)
	if !ok || err != nil {
		return response, ok, err
	}

	if response.Outcome == "" {
		response.setResult(applied.result, request.Method)
	}
	if write != nil {
		response.ValidatedPaths = write.scope.validatedPaths
		if request.saved && len(write.scope.savedPaths) > 0 {
			response.SavedPaths = write.scope.savedPaths
			if f.refreshPage != nil {
				if err := f.refreshPage(bound, &response); err != nil || response.SavedWithoutReload {
					return response, true, err
				}
			}
			if f.persistence != nil || f.fillUsing != nil {
				if err := f.reloadComponent(bound, key, applied.state, original, &response); err != nil {
					return response, true, err
				}
			}
		}
	}
	if request.parentValidated && response.submissionErrors == nil && response.ValidatedPaths == nil {
		response.submissionErrors = &submissionErrors{Errors: map[string]any{}}
	}

	changes, held, err := f.changedState(ctx, key, request.State, applied.state, &applied.render)
	if err != nil {
		return response, true, err
	}

	if len(changes) > 0 {
		response.State = changes
	}

	if submitting {
		err = f.save(bound, key, applied.state, original, request, surface, &response, nil)
		if err != nil || response.Outcome != "" {
			return response, true, err
		}
		if response.Conflict != nil && response.Conflict.Reason != "" {
			return methodResponse{Conflict: response.Conflict}, true, nil
		}
		if response.submissionErrors == nil && response.Conflict == nil {
			response.Submitted, err = f.reload(bound, key, applied.state, original, surface, &response)

			return response, true, err
		}
	}

	if original != nil && f.persistence != nil && response.EditBaseline == "" {
		response.EditBaseline, err = f.extendEdit(bound, key, applied.state, *original)
		if err != nil {
			return response, true, err
		}
	}

	if len(f.surfaces) > 0 {
		current, err := f.tree(ctx, key, applied.state)
		if err != nil {
			return response, true, err
		}
		if response.Surfaces, err = f.surfaces.render(at(ctx, where{tree: current}, applied.state)); err != nil {
			return response, true, err
		}
	}

	if applied.render.any {
		err = f.renderAfter(ctx, key, held, applied.render, &response)
	}

	return response, true, err
}

// MaxHookedChanges is the most fields with hooks, their own or those of the
// components around them, that one request may say the user changed. A
// request with more fails with a 422 before any hook runs.
const MaxHookedChanges = 100

// A dynamic schema can replace a writer at the same key during pending hooks.
// Preserve the original validation requirement and item identities until execution.
type formWrite struct {
	original         *editProof
	response         *methodResponse
	identities       map[string]any
	pendingMethod    *entry
	validatesParent  bool
	convertUnchanged bool
	settleValidation func() (bool, error)
	scope            submissionScope
}

// applied is what a request's changes did to a form: its values after them,
// what renders again, and the writing method's result.
type applied struct {
	state  *FormState
	render rendering
	result any
}

// applyChanges runs the request's changes in turn, on a copy of state, the
// values the browser sent, for which resolved holds the form's components:
// the hooks of the fields in request.Updated, in order, then the component's
// writing method, if any. Ancestor hooks run once, before parent or step validation
// or otherwise after the write. Fields without a value, such as a new item's,
// get their defaults. ok is false when hooks removed or hid the writing method.
func (f *formSettings) applyChanges(ctx *Context, key string, request *methodRequest, resolved *tree, state *FormState, input fieldSource, write *formWrite, original *editProof) (applied, bool, error) {
	called := newContext(ctx, state)
	manual := original != nil && f.persistence == nil
	if f.persistence != nil || manual {
		called.State.written = map[string]bool{}
	}
	// Settling a handler's changes can reveal fields the browser never sent.
	// Keep the pre-handler input and explicit writes separate from defaults.
	var draft methodRequest
	if manual {
		visible, err := flat(ctx, resolved, state)
		if err != nil {
			return applied{}, true, err
		}
		extendProof(visible, request.State)
		draft.State, draft.Updated = visible, request.Updated
		input = f.submittedSource(ctx, draft.State, true)
	}
	settle := func(convertUnchanged bool, draft *methodRequest, scope *submissionScope) (*FormState, error) {
		written := called.State.written
		settled, err := f.stateAfterChanges(ctx, key, input, request.State, resolved, called.State, convertUnchanged, scope)
		if err != nil || !manual {
			return settled, err
		}
		current, err := f.tree(ctx, key, settled)
		if err != nil {
			return nil, err
		}
		visible, err := flat(ctx, current, settled)
		if err != nil {
			return nil, err
		}
		for path, explicit := range written {
			if _, shown := visible[path]; explicit && !shown && original.Fields[path].Definition != "" {
				draft.State[path] = called.State.Get(path)
			}
		}
		for path, value := range visible {
			if _, supplied := getPath(called.State, path); supplied && insidePaths(path, written) {
				draft.State[path] = value
			}
		}
		settled, _, err = f.restoreManualDraft(ctx, key, settled, current, original, draft, true)

		return settled, err
	}

	// A field changed more than once counts in the place of its last change.
	updated := lastChanges(resolved, request.Updated)

	// Each hook may change which fields there are, so the form resolves
	// again after each, and the browser decides how many there are.
	hooked := 0
	formHooked := f.afterUpdated != nil
	formHookRan := false

	for _, path := range updated {
		if fields := resolved.fieldsAt(path); formHooked && len(fields) > 0 || slices.ContainsFunc(fields, resolved.hasHooks) {
			hooked++
		}
	}

	if hooked > MaxHookedChanges {
		return applied{}, true, wire.InvalidArguments("updated", localization.Get(ctx, "filament-forms::validation.form.too_many_changes"))
	}

	direct := map[hookIdentity]bool{}
	if err := f.runHooks(called, key, updated, request, direct); err != nil {
		return applied{}, true, err
	}

	bubbling := make([]change, 0, len(updated)+1)
	for _, path := range updated {
		bubbling = append(bubbling, change{path: path})
	}

	// Each changed field asks for its form, or only some keys, to render
	// again.
	render := rendering{updated: updated, loadedSchemas: request.loadedSchemas}
	if write == nil && request.Method == afterStateUpdated && request.Arguments["render"] == true {
		render.add(nil)
	}

	for _, path := range updated {
		for _, index := range resolved.fieldsAt(path) {
			if resolved.entries[index].itemSchema() != nil {
				render.collectionWrite = true
				if formHooked || resolved.hasHooks(index) {
					render.add(nil)
				}
			}

			keys, err := resolved.entries[index].field.partiallyRendered(resolved.contextFor(called, index, called.State))
			if err != nil {
				return applied{}, true, err
			}

			for position, name := range keys {
				keys[position] = relative(resolved.entries[index].keys, resolved.rootKeys, name)
			}

			render.add(keys)
		}
	}

	var result any

	if write != nil {
		var (
			methodChange change
			ok           bool
			err          error
		)

		if write.pendingMethod != nil && len(bubbling) > 0 {
			// Record shared ancestors now, but don't trigger the writer's own
			// hooks until it writes. `runMethod()` resolves it again afterwards.
			bubbling = append(bubbling, change{components: []*entry{write.pendingMethod}, pendingMethod: true})
			if err := f.runBubbled(called, key, request.State, bubbling, direct, &formHookRan); err != nil {
				return applied{}, true, err
			}
			methodChange = bubbling[len(updated)]
			methodChange.pendingMethod = false
			bubbling = nil

			// A hook can reveal new fields or lock existing ones. Resolve the
			// method against the same settled draft a submission would validate.
			called.State, err = settle(false, &draft, nil)
			if err != nil {
				return applied{}, true, err
			}
			resolved, err = f.tree(ctx, key, called.State)
			if err != nil {
				return applied{}, true, err
			}
			if manual {
				visible, err := flat(ctx, resolved, called.State)
				if err != nil {
					return applied{}, true, err
				}
				maps.Copy(draft.State, visible)
			}
			if f.persistence != nil || manual {
				called.State.written = map[string]bool{}
			}
		}

		settledValues := resolved.values
		write.settleValidation = func() (bool, error) {
			if called.State.sameValues(settledValues) {
				return true, nil
			}
			// Roll back excessive writes before trying to fill their items.
			if over, err := f.overMaxItemsForProcessing(ctx, key, called.State, true); err != nil || over {
				return false, err
			}

			// A later halt can still roll back the method. Keep its edits out
			// of the manual draft until it returns, and retain the write log.
			validation := draft
			validation.State = maps.Clone(draft.State)
			written := called.State.written
			settled, err := settle(false, &validation, &write.scope)
			called.State.written = written
			if err != nil {
				return false, err
			}
			// The writing method and its step hooks share this state handle.
			called.State.root = settled.root
			settledValues = settled

			return true, nil
		}

		if result, methodChange.components, ok, err = f.runMethod(called, key, request, write, &render); !ok || err != nil {
			return applied{}, ok, err
		}
		render.writer = request.Component

		// A method that changed nothing, such as deleting an item another
		// request already deleted, runs no hooks.
		if len(methodChange.components) > 0 {
			bubbling = append(bubbling, methodChange)
		}
	}

	// A dynamic schema can remove or introduce a preview, so check both trees.
	if render.collectionWrite && resolved.hasDisplayItems() {
		render.add(nil)
	}

	if err := f.runBubbled(called, key, request.State, bubbling, direct, &formHookRan); err != nil {
		return applied{}, true, err
	}

	if write != nil || hooked > 0 || !state.sameValues(called.State) {
		settled, err := settle(write != nil && write.convertUnchanged, &draft, nil)
		if err != nil {
			return applied{}, true, err
		}
		called.State = settled
	}

	return applied{state: called.State, render: render, result: result}, true, nil
}

func (f *formSettings) stateAfterChanges(ctx context.Context, key string, input fieldSource, browser map[string]any, before *tree, after *FormState, convertUnchanged bool, scope *submissionScope) (*FormState, error) {
	written := after.written
	after.written = nil
	manual := f.persistence == nil && written != nil
	var helpers map[string]bool
	if f.persistence != nil {
		helpers = before.plainLists()
	}

	// A sibling's default may reveal a field a hook already set. Look up its
	// value when the field appears, keeping repeater rows keyed for their children.
	revealed := map[string]bool{}
	replaced := map[string]bool{}
	source := func(field *formField, path string) (any, bool, error) {
		value, ok := getPath(after, path)
		explicit, touched := written[path]
		implicit := touched && !explicit
		// A hook can reveal fields the browser still holds edits for.
		// Keep those edits unless the hook supplied a value or changed records.
		if manual && !insidePaths(path, written) {
			if !ok {
				return input(field, path)
			}
			// A leaf write creates a partial container, not a replacement list.
			// Retain the browser's order and resolve each child by its key.
			if implicit && field.ItemSchema() != nil {
				retained, sent, err := input(field, path)
				if err != nil {
					return nil, false, err
				}
				if !sent {
					return nil, false, errEditStructure
				}
				keys := itemKeys(retained)
				for name, explicit := range written {
					relative, child := strings.CutPrefix(name, path+".")
					item, _, _ := strings.Cut(relative, ".")
					if explicit && child && !slices.Contains(keys, item) {
						return nil, false, errEditStructure
					}
				}

				return retained, true, nil
			}
		}
		canReplay := f.persistence != nil && !insidePaths(path, replaced)
		if canReplay {
			if field.relationship != nil && helpers[path] && !insidePaths(path, written) {
				// Only explicit writes belong to the relationship, even when
				// conversion makes a write equal to the helper's original value.
				edits := skeleton(itemKeys(value))
				for name, explicit := range written {
					if relative, child := strings.CutPrefix(name, path+"."); child && explicit {
						edits = setIn(edits, strings.Split(relative, "."), after.Get(name)).(Items)
					}
				}
				edits = slices.DeleteFunc(edits, func(item Item) bool {
					return len(item.Values) == 0 && !written[path+"."+item.Key]
				})
				ok = len(edits) > 0
				if ok {
					after.Set(path, edits)
					value = edits
				}
			}
			if field.relationship != nil && !ok {
				revealed[path] = true
			}
			if insidePaths(path, revealed) || !ok && field.ItemSchema() == nil {
				return input(field, path)
			}
		}
		if !ok || field.ItemSchema() == nil {
			return value, ok, nil
		}

		items, keyed, err := setItems(field, value)
		if err != nil {
			return nil, false, err
		}
		if keyed {
			after.Set(path, items)
			value = items
		}

		identity := field.ItemIdentity()
		if identity == "" {
			return field.flat(value), true, nil
		}

		// The old owner's browser rows cannot be replayed. A leaf write
		// still needs the new owner's list unless the hook supplied it.
		if !canReplay && field.relationship != nil && implicit {
			return partialItems(after.itemEdits(path, identity, written)), false, nil
		}

		items = field.itemSkeleton(value)
		if canReplay && identity == "type" {
			for _, item := range items {
				branch := join(path, item.Key)
				if !sameSelector(before.values.Get(join(branch, identity)), item.Values[identity]) {
					replaced[branch] = true
				}
			}
		}
		if canReplay && field.relationship != nil && len(items) > 0 {
			previous, present := getPath(before.values, path)
			rows, _ := previous.(Items)
			var edits Items
			// Rebuilding a parent can also remove an already visible list from state.
			if !present || helpers[path] || implicit {
				retained, sent, err := input(field, path)
				if err != nil {
					return nil, false, err
				}
				rows, _ = retained.(Items)
				if implicit || !insidePaths(path, written) {
					edits = after.itemEdits(path, identity, written)
					if !sent {
						// No browser membership yet. Apply edits after the
						// authorized collection has filled, not in place of it.
						return partialItems(edits), false, nil
					}
				}
			}
			selectors := rows.selectors(identity)
			if edits != nil {
				items = field.itemSkeleton(rows.withEdits(edits, identity))
			}
			for _, item := range items {
				if selector, present := selectors[item.Key]; !present || !sameSelector(selector, item.Values[identity]) {
					replaced[path+"."+item.Key] = true
				}
			}
		}

		return items, true, nil
	}

	// Keep each write's source: a later sibling may change its conversion settings.
	originals := map[string]any{}

	for range resolveLimit {
		restored, err := f.restoreState(ctx, key, manual, source)
		if err != nil {
			return nil, err
		}

		resolved, err := f.browserTree(ctx, key, restored, browser)
		if err != nil {
			return nil, err
		}

		// A removed step still needs its fields through the after hook. Settle
		// them on every pass without replacing surviving, protected values.
		var removed []int
		if scope != nil && scope.writingTree != nil && resolved.indexOf(scope.component) < 0 {
			writing := scope.writingTree
			owner := writing.indexOf(scope.component)
			for _, index := range writing.fields() {
				entry := &writing.entries[index]
				if _, present := getPath(restored, entry.path); present || !slices.Contains(writing.ancestors(index), owner) {
					continue
				}
				value, ok := getPath(after, entry.path)
				if !ok {
					continue
				}
				if entry.itemSchema() != nil {
					value = entry.field.itemSkeleton(value)
				} else {
					removed = append(removed, index)
				}
				restored.Set(entry.path, value)
			}
			writing.forget()
		}

		converted := false
		seen := map[string]bool{}

		convert := func(resolved *tree, indexes []int) error {
			for _, index := range indexes {
				entry := &resolved.entries[index]
				if entry.itemSchema() != nil || seen[entry.path] {
					continue
				}

				seen[entry.path] = true

				// A revealed relationship can replace a helper row at the same path.
				if convertUnchanged && f.persistence != nil && !reflect.DeepEqual(after.Get(entry.path), restored.Get(entry.path)) {
					continue
				}

				value, has := originals[entry.path]
				if !has {
					value, has = getPath(after, entry.path)
					previous, had := getPath(before.values, entry.path)
					if !has || !convertUnchanged && had && reflect.DeepEqual(value, previous) {
						continue
					}
				}

				if locked, err := resolved.pathLocked(ctx, entry.path, restored); err != nil {
					return err
				} else if locked {
					continue
				}

				originals[entry.path] = value

				if value, err = normalize(value); err != nil {
					return fmt.Errorf("filament: the values a method of the form %q changed: %w", key, err)
				}

				if value, err = entry.field.toBrowser(resolved.contextFor(ctx, index, restored), restored, value); err != nil {
					return err
				}

				if !reflect.DeepEqual(value, restored.Get(entry.path)) {
					after.Set(entry.path, value)
					restored.Set(entry.path, value)
					resolved.forget()
					converted = true
				}
			}

			return nil
		}
		if err := convert(resolved, resolved.fields()); err != nil {
			return nil, err
		}
		if len(removed) > 0 {
			if err := convert(scope.writingTree, removed); err != nil {
				return nil, err
			}
		}

		if !converted {
			return restored, nil
		}
	}

	return nil, fmt.Errorf("filament: the values of the form %q kept changing as they converted to browser representation", key)
}

func (t *tree) validatingAction(key string) *entry {
	if index := t.indexOf(key); index >= 0 {
		if action, ok := t.entries[index].component.(actionComponent); ok && action.validatesParent() {
			return &t.entries[index]
		}
	}

	return nil
}

func (f *formSettings) lookup(ctx *Context, key string, request *methodRequest, resolved *tree, state *FormState) (Method, *Context, bool, error) {
	if request.Component == key {
		method, found := f.surfaces.method(request.Method)
		if found && (method.writes || method.isolated) && ctx.where.disabled {
			return Method{}, nil, true, errDisabledComponent(ctx)
		}
		here := at(ctx, ctx.where, state)
		here.where.tree = resolved

		return method, here, found, nil
	}
	index := resolved.indexOf(request.Component)
	if index < 0 && request.Table != nil {
		if err := resolved.appendRecordActions(ctx, request, state); err != nil {
			return Method{}, nil, true, err
		}
		index = resolved.indexOf(request.Component)
	}
	if index < 0 {
		return Method{}, nil, false, nil
	}
	method, found := resolved.entries[index].method(request.Method)
	if !found {
		return Method{}, nil, false, nil
	}
	if usable, _, err := resolved.usable(ctx, index, state, method.writes || method.isolated); !usable {
		return Method{}, nil, err != nil, err
	}
	if method.writes && resolved.validatingAction(request.Component) != nil {
		method = method.SettleUpdates(true)
		call := method.call
		method.call = func(here *Context, arguments map[string]any) (any, error) {
			here.parentData = NewFormState(nil)
			failure, err := f.handleSubmit(ctx, key, here.State, here.parentData, request, nil, nil, nil)
			if err != nil {
				return nil, err
			}
			if failure != nil {
				return failure, nil
			}
			request.parentValidated = true

			return call(here, arguments)
		}
	}

	return method, resolved.contextFor(ctx, index, state), true, nil
}

// runMethod runs the writing method of the component at request.Component
// with the values in ctx, once the hooks ran, and reports whether it changed
// them. It adds what renders again to render. ok is false when the hooks
// removed or hid the component, and it fails with a 403 when they disabled
// it.
func (f *formSettings) runMethod(ctx *Context, key string, request *methodRequest, write *formWrite, render *rendering) (result any, changed []*entry, ok bool, err error) {
	// The hooks may have changed the components, so the method's is found
	// again.
	after, err := f.browserTree(ctx, key, ctx.State, request.State)
	if err != nil {
		return nil, nil, true, err
	}

	method, here, found, err := f.lookup(ctx, key, request, after, ctx.State)
	if err != nil || !found || !method.writes || method.settlesUpdates != (write.pendingMethod != nil) {
		return nil, nil, err != nil, err
	}
	if (after.validatingAction(request.Component) != nil) != write.validatesParent {
		return nil, nil, false, nil
	}
	index := after.indexOf(request.Component)
	if index >= 0 && !reflect.DeepEqual(write.identities, after.itemIdentities(index, ctx.State)) {
		return nil, nil, true, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.stale_action"))
	}

	before := copyState(ctx.State)
	before.written = maps.Clone(ctx.State.written)

	var previousSubject *subjectScope
	writing := here.writing()
	writing.saveFormComponent = func(action *Context, target string) error {
		if f.submitUsing == nil && (f.persistence == nil || ctx.subjectInstance() == nil) {
			return errors.New("filament: saving a form component requires SubmitUsing or an existing record")
		}
		write.scope.component = join(key, target)
		write.scope.validate = true
		write.scope.writingTree = nil
		if write.scope.seen == nil {
			write.scope.seen = map[string]bool{}
		}
		settled, err := write.settleValidation()
		if err != nil {
			return err
		}
		if !settled {
			return ErrHalt
		}

		// Keep the form's subject and paths, but join the action's transaction.
		saving := *ctx
		saving.Context = action.Context
		if ctx.subject != nil {
			// The saver may replace the subject or update it in place before
			// the triggering action's After hook decides to roll back.
			previous := *ctx.subject
			previous.instance = cloneValue(previous.instance)
			previousSubject = &previous
		}
		response := write.response
		if err := f.save(&saving, key, ctx.State, write.original, request, nil, response, &write.scope); err != nil {
			return err
		}
		if response.submissionErrors != nil || response.Conflict != nil || response.Outcome != "" {
			response.Outcome = cmp.Or(response.Outcome, "halt")

			return ErrHalt
		}

		return nil
	}
	var scopedError error
	var scopedFailure *submissionErrors
	writing.validateSchema = func(component string) error {
		if component == "." {
			component = here.where.key
		} else if child, ok := strings.CutPrefix(component, "./"); ok {
			component = strings.TrimRight(join(here.where.key, child), ".")
		}
		if write.scope.seen == nil {
			write.scope = submissionScope{validate: true, validatedPaths: []string{}, seen: map[string]bool{}}
		}
		write.scope.writingTree = after
		write.scope.component = component
		settled, err := write.settleValidation()
		if err != nil {
			return err
		}
		if !settled {
			ctx.State.root = before.root
			ctx.State.written = maps.Clone(before.written)
		}
		failure, err := f.handleSubmit(ctx, key, ctx.State, nil, request, nil, nil, &write.scope)
		if err != nil || failure == nil {
			return err
		}
		scopedFailure, scopedError = failure, failure.inputError(key)

		return scopedError
	}
	writing.itemState = func(path string, validate bool) (map[string]any, error) {
		values := NewFormState(nil)
		failure, err := f.handleSubmit(ctx, key, copyState(ctx.State), values, request, nil, nil, &submissionScope{path: path, validate: validate})
		if err != nil {
			return nil, err
		}
		if failure != nil {
			return nil, failure.inputError(key)
		}
		item, _ := values.Get(path).(map[string]any)
		if item == nil {
			item = map[string]any{}
		}

		return item, nil
	}
	keepDraft := false
	result, err = method.call(writing, request.Arguments)
	if previousSubject != nil && !request.saved {
		*ctx.subject = *previousSubject
		memoOf(ctx).forget()
		loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any)
		clear(loaded)
	}
	if scopedError != nil && errors.Is(err, scopedError) && web.StatusOf(err) == http.StatusUnprocessableEntity {
		result = actionOutcome{errors: scopedFailure}
		if write.scope.validationDraft != nil {
			ctx.State = write.scope.validationDraft
			keepDraft = true
		}
	} else if err != nil {
		if index < 0 || request.Method != "action" {
			return nil, nil, true, err
		}
		_, action := after.entries[index].component.(actionComponent)
		_, malformed := errors.AsType[*wire.RequestError](err)
		if !action || malformed {
			return nil, nil, true, err
		}

		// A direct action works with the draft's item keys, not submitted indexes.
		failure := submittedLists(nil).validationErrors(err)
		if failure == nil {
			return nil, nil, true, err
		}
		result = actionOutcome{errors: failure}
	}
	nested, _ := result.(*methodResponse)
	_, interrupted := result.(actionOutcome)
	if (interrupted && !keepDraft) || (nested != nil && nested.Submitted == nil) {
		ctx.State = before
		render.add(nil)

		return result, nil, true, nil
	}
	subjectsChanged := false
	// Preserve the writing scope while the item check resolves the changed state.
	var rollback func()
	if !keepDraft {
		rollback = writing.publishSubjects()
	}

	// A method that adds items past the form's MaxItemsForProcessing, such as a
	// repeater's add when the form holds its most items, changes nothing,
	// as one at the field's MaxItemsForProcessing does.
	if over, err := f.overMaxItemsForProcessing(ctx, key, ctx.State, nested != nil || write.scope.seen != nil); err != nil || over {
		if rollback != nil {
			rollback()
		}
		if err != nil {
			return nil, nil, true, err
		}

		ctx.State = before
		if nested != nil {
			if request.nested.saved {
				return nil, nil, true, errors.New("filament: handoff exceeds the form item limit after saving")
			}
			nested.Schema = nested.Submitted.Schema
			nested.Result, nested.Replacement, nested.Submitted, nested.Completion = nil, nil, nil, nil
			nested.submissionErrors = &submissionErrors{FormErrors: []string{localization.Get(ctx, "filament-forms::validation.form.item_limit_exceeded")}}
		} else if !keepDraft {
			result = nil
		}
	} else {
		subjectsChanged = rollback != nil
	}

	render.collectionWrite = render.collectionWrite || index >= 0 && after.entries[index].itemSchema() != nil
	// A field's method, such as a repeater's, changes only the field, unless
	// hooks change more.
	if !subjectsChanged && index >= 0 && after.entries[index].field != nil && f.afterUpdated == nil && !after.hasHooks(index) && nested == nil {
		render.add([]string{request.Component})
	} else {
		render.add(nil)
	}

	// An action or surface handoff can change how an untouched field
	// converts. A subject replacement alone doesn't trigger state hooks.
	stateChanged := !before.sameValues(ctx.State)
	if stateChanged || subjectsChanged {
		write.convertUnchanged = nested != nil
		if nested == nil && index >= 0 {
			_, write.convertUnchanged = after.entries[index].component.(actionComponent)
		}
	}

	// A delete button can remove itself. Remember the chain from the
	// pre-write tree so hooks can start at its nearest surviving ancestor.
	if stateChanged {
		for current := index; current >= 0; current = after.entries[current].parent {
			changed = append(changed, &after.entries[current])
		}
	}

	return result, changed, true, nil
}

// Handoffs and validation drafts can replace a collection without going
// through the repeater's own add or duplicate checks.
func (f *formSettings) overMaxItemsForProcessing(ctx context.Context, key string, state *FormState, checkFields bool) (bool, error) {
	formMax, err := f.maxItemsForProcessing.resolve(ctx, nil)
	if err != nil {
		return false, err
	}

	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return false, err
	}

	total := 0
	for path, count := range resolved.itemCounts {
		total += count
		if total > formMax {
			return true, nil
		}
		if checkFields {
			maximum, err := resolved.maxItemsForProcessingAt(ctx, path)
			if err != nil || count > maximum {
				return count > maximum, err
			}
		}
	}

	return false, nil
}

func (f *formSettings) refill(ctx *Context, key string, response *methodResponse) (*FormState, error) {
	if f.persistence == nil && ctx.subject != nil && ctx.subject.revision == 0 && (f.protectAgainstConflicts || response.SavedPaths != nil) {
		if err := f.refreshEditSubject(ctx, key); err != nil {
			return nil, err
		}
	} else {
		memoOf(ctx).forget()
	}
	if f.persistence != nil {
		loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any)
		clear(loaded)
	}
	if f.usesFreshDefaults && response.ActionSuccess != nil && response.ActionSuccess.RedirectURL == "" {
		return f.openingState(ctx, key, false)
	}

	return f.initialState(ctx, key)
}

func (f *formSettings) reloadComponent(ctx *Context, key string, draft *FormState, original *editProof, response *methodResponse) error {
	fresh, err := f.refill(ctx, key, response)
	if err != nil {
		return err
	}
	for _, path := range response.SavedPaths {
		if value, present := getPath(fresh, path); present {
			draft.Set(path, value)
		}
	}
	if original == nil {
		return nil
	}
	resolved, err := f.tree(ctx, key, fresh)
	if err != nil {
		return err
	}
	visible, err := flat(ctx, resolved, fresh)
	if err != nil {
		return err
	}
	response.EditBaseline, _, err = f.editBaseline(newContext(ctx, nil), key, fresh, resolved, visible, original, response.SavedPaths)

	return err
}

func (f *formSettings) reload(ctx *Context, key string, reloaded *FormState, original *editProof, surface *surfaceCall, response *methodResponse) (*submittedForm, error) {
	var closing bool
	if surface != nil {
		response.Completion = &completion{Close: !surface.modal.keepOpen && (surface.modal.applyForm == "" || surface.applying)}
		closing = response.Completion.Close && f.saveAction != nil && f.saveAction.create == nil
	} else if f.refreshPage != nil && response.ActionSuccess != nil {
		if response.ActionSuccess.RedirectURL == "" {
			if err := f.refreshPage(ctx, response); err != nil || response.SavedWithoutReload {
				return nil, err
			}
		}
		closing = response.ActionSuccess.RedirectURL != ""
		if closing {
			response.State = nil
		}
	}
	// The edit can itself remove access. A closing editor needs no new draft.
	if closing {
		return &submittedForm{State: map[string]any{}, Schema: []wireNode{}}, nil
	}
	// An editor kept open also needs a fresh baseline for its next save.
	if surface == nil || f.persistence != nil || f.protectAgainstConflicts {
		var err error
		reloaded, err = f.refill(ctx, key, response)
		if err != nil {
			return nil, err
		}
	}

	reloadedTree, err := f.tree(ctx, key, reloaded)
	if err != nil {
		return nil, err
	}

	schema, err := f.renderSchema(ctx, reloadedTree, reloaded, response)
	if err != nil {
		return nil, err
	}

	reloadedHeld, err := flat(ctx, reloadedTree, reloaded)
	if err != nil {
		return nil, err
	}

	baseline, updates, err := f.editBaseline(newContext(ctx, nil), key, reloaded, reloadedTree, reloadedHeld, original, nil)
	if err != nil {
		return nil, err
	}
	response.Surfaces, err = f.surfaces.render(at(ctx, where{tree: reloadedTree}, reloaded))

	return &submittedForm{State: reloadedHeld, Schema: schema, EditBaseline: baseline, Realtime: updates}, err
}

func (f *formSettings) renderSchema(ctx context.Context, current *tree, state *FormState, response *methodResponse) ([]wireNode, error) {
	schema, err := current.renderRoots(ctx, state)
	if err != nil {
		return nil, err
	}

	layout := f.childLayout.apply(f.schema)
	updateLayout, updatePlacement := layout.hasCallbacks(), f.placement.hasCallbacks()
	if !updateLayout && !updatePlacement {
		return schema, nil
	}

	around := whereOf(ctx)
	around.tree = current
	settings := at(ctx, around, state)
	if updatePlacement {
		placement, err := f.placement.resolve(settings)
		if err != nil {
			return nil, err
		}
		response.GridPlacement = layoutUpdate(placement)
	}
	if updateLayout {
		resolved, err := layout.resolve(settings)
		if err != nil {
			return nil, err
		}
		response.SchemaLayout = layoutUpdate(resolved)
	}

	return schema, nil
}

// Send null to clear an earlier override. Omission leaves it untouched.
func layoutUpdate[T comparable](value T) **T {
	var empty T
	if value == empty {
		return new(*T)
	}

	return new(&value)
}

// Render from the complete post-hook projection. A newly visible collection
// may have unchanged item keys in neither the old schema nor the delta.
func (f *formSettings) renderAfter(ctx context.Context, key string, held map[string]any, render rendering, response *methodResponse) error {
	rendered, err := f.restoreState(ctx, key, false, f.submittedSource(ctx, held, false))
	if err != nil {
		return err
	}

	renderedTree, err := f.tree(ctx, key, rendered)
	if err != nil {
		return err
	}

	// Browser hints apply only to child schemas that still contain fields.
	if len(render.loadedSchemas) > 0 {
		for _, index := range renderedTree.fields() {
			hidden, err := renderedTree.schemaHidden(ctx, index, rendered)
			if err != nil {
				return err
			}
			if !hidden {
				renderedTree.revealLazyAncestors(index, render.loadedSchemas)
			}
		}
	}

	// Keep active controls mounted even if hooks rebuilt their ancestors.
	for _, path := range render.updated {
		for _, index := range renderedTree.fieldsAt(path) {
			renderedTree.revealLazyAncestors(index, nil)
		}
	}
	if index := renderedTree.indexOf(render.writer); render.writer != "" && index >= 0 {
		renderedTree.revealLazyAncestors(index, nil)
	}

	if render.collectionWrite && renderedTree.hasDisplayItems() {
		render.add(nil)
	}

	if !render.form && !slices.ContainsFunc(render.keys, func(key string) bool { return renderedTree.indexOf(key) < 0 }) {
		response.Nodes, err = renderedTree.renderKeys(ctx, render.keys, rendered)
	} else {
		response.Schema, err = f.renderSchema(ctx, renderedTree, rendered, response)
	}

	return err
}

// rendering is what a request renders again of a form. Everything in the
// request that changes the form asks for the whole form, or only some keys,
// and the requests combine: one that asks for the whole form wins, and
// otherwise the keys add up.
type rendering struct {
	any             bool
	form            bool
	collectionWrite bool
	keys            []string
	updated         []string
	loadedSchemas   map[string]bool
	writer          string
}

// add asks for keys to render again, or the whole form for nil.
func (r *rendering) add(keys []string) {
	r.any = true

	if keys == nil {
		r.form = true

		return
	}

	for _, key := range keys {
		if !slices.Contains(r.keys, key) {
			r.keys = append(r.keys, key)
		}
	}
}

// levels returns the levels of a form's absolute key key, which the keys
// inside it start from: one level, or none for a form without a key.
func levels(key string) []string {
	if key == "" {
		return nil
	}

	return []string{key}
}

// errDisabledComponent is the 403 for a writing method, or a form's change
// or submission, that a disabled component can't take.
func errDisabledComponent(ctx context.Context) error {
	return web.Errorf(http.StatusForbidden, "%s", localization.Get(ctx, "filament-schemas::errors.disabled"))
}

func attributeDenialMessage(ctx context.Context, denial error) string {
	message := denial.Error()
	if message == auth.Allow(false).Error() {
		return localization.Get(ctx, "filament-forms::validation.form.unauthorized")
	}
	if decision, ok := errors.AsType[*auth.Denial](denial); ok && decision.Message == "" && message == decision.Error() {
		return localization.Status(ctx, decision.Status)
	}

	return message
}

func errForbiddenSurface(ctx context.Context) error {
	return web.Errorf(http.StatusForbidden, "%s", localization.Get(ctx, "filament::errors.http.403"))
}
