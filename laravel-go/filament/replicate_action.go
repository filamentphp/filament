package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type replicateSettings struct {
	excluded     []string
	excludeUsing func(*Context) ([]string, error)
	beforeSaved  any
}

// AuthorizeReplicateUsing restricts copies of a record, independently of read and create access.
func (r *Resource[T]) AuthorizeReplicateUsing(authorize func(context.Context, *T) error) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeReplicateUsing takes a callback, not nil")
	}
	r.authorizeReplicate = authorize

	return r
}

// AuthorizeReplicate returns the replicate policy's original denial or failure for a loaded record.
func (r *Resource[T]) AuthorizeReplicate(ctx context.Context, record *T) error {
	if r.source != nil {
		return auth.Allow(false)
	}
	if r.authorizeReplicate == nil {
		return nil
	}

	return r.authorizeReplicate(ctx, record)
}

// CanReplicate reports whether a loaded record passes the replicate policy.
func (r *Resource[T]) CanReplicate(ctx context.Context, record *T) (bool, error) {
	return resourceAllowed(r.AuthorizeReplicate(ctx, record))
}

// NewReplicateAction copies the current record, after an optional form, and saves the copy as a new record.
func NewReplicateAction() *Action {
	action := NewAction("replicate").Label(translated("filament-actions::replicate.single.label")).
		SuccessNotificationTitle(translated("filament-actions::replicate.single.notifications.replicated.title")).
		Icon(func(ctx *Context) (string, error) {
			if ctx.where.inMenu {
				return HeroiconSquare2Stack, nil
			}

			return "", nil
		})
	action.save = &saveSettings{}
	action.replicate = &replicateSettings{}
	action.requiresRecordLock = true
	action.resourceAction = &resourceAction{
		failure: "filament-actions::create.single.failure",
		builtIn: "actions.NewReplicateAction",
		ability: abilityReplicate,
	}

	return action
}

// ReplicaSource returns the original record throughout a replicate action,
// including after its subject becomes the saved copy. It returns nil outside replication.
func ReplicaSource[T any](ctx *Context) (*T, error) {
	return replicaSourceContext(ctx).Subject[T]()
}

// ExcludeAttributes leaves columns out of the copy and its form, so the new record gets their database defaults.
// The callback reads the source record as its subject.
func (a *Action) ExcludeAttributes[V []string | func(*Context) ([]string, error)](attributes V) *Action {
	settings := a.replicateSettings()
	columns, _ := any(attributes).([]string)
	settings.excluded = slices.Clone(columns)
	settings.excludeUsing, _ = any(attributes).(func(*Context) ([]string, error))

	return a
}

// BeforeReplicaSaved changes the unsaved copy after the form's values replace its attributes.
// The context's subject is the source record.
func (a *Action) BeforeReplicaSaved[T any](hook func(ctx *Context, replica *T) error) *Action {
	if a.isRegistered != nil {
		panic("filament: set BeforeReplicaSaved on the replicate action definition")
	}
	a.replicateSettings().beforeSaved = hook

	return a
}

// WithoutBeforeReplicaSaved saves the copy without the hook.
func (a *Action) WithoutBeforeReplicaSaved() *Action {
	if a.isRegistered != nil {
		panic("filament: set WithoutBeforeReplicaSaved on the replicate action definition")
	}
	a.replicateSettings().beforeSaved = nil

	return a
}

func (a *Action) replicateSettings() *replicateSettings {
	if a.replicate == nil {
		panic("filament: this setting requires a replicate action")
	}
	// A placement shares its original settings until it customizes them.
	a.replicate = new(*a.replicate)

	return a.replicate
}

func (s *replicateSettings) excludedAttributes(ctx *Context) ([]string, error) {
	if s.excludeUsing == nil {
		return s.excluded, nil
	}

	return s.excludeUsing(ctx)
}

func (r *modelRecords[T]) bindReplicate(template *Action) registeredAction {
	if r.host != nil && r.host.source != nil {
		panic("filament: a replicate action requires a model-backed resource")
	}
	if template.approval != nil || template.retryable || template.api != nil {
		panic("filament: replicate actions cannot require approval, be retryable or be shared with the API")
	}
	if err := template.replicaSchemaLinkProblem(); err != nil {
		panic(err)
	}
	if _, ok := template.replicate.beforeSaved.(func(*Context, *T) error); !ok && template.replicate.beforeSaved != nil {
		panic("filament: BeforeReplicaSaved must match the resource's model type")
	}
	for _, column := range template.replicate.excluded {
		if _, err := persistenceColumn[T](column); err != nil {
			panic(err)
		}
	}
	template.resourceAction.heading = NewProp[string](func(ctx *Context) (string, error) {
		label, err := r.recordTitle(ctx)
		if err != nil {
			return "", err
		}

		return localization.Get(ctx, "filament-actions::replicate.single.modal.heading", "label", label), nil
	})

	return r.bindSave(template)
}

// The form loads the source like an edit form. Saving creates the copy, so it
// checks the replicate policy against the source again.
func (r *modelRecords[T]) authorizeReplicaWrite(ctx *Context, operation PersistenceOperation, action *resourceAction) error {
	switch operation {
	case PersistenceOperationRead:
		return action.authorize(ctx)
	case PersistenceOperationCreate:
		source, err := ReplicaSource[T](ctx)
		if err != nil || source == nil {
			return cmp.Or(err, auth.DenyAsNotFound())
		}

		return action.authorize(replicaSourceContext(ctx))
	default:
		return auth.Allow(false)
	}
}

func (r *modelRecords[T]) replicateWith(mapping *ModelPersistence[T], template *Action, form *formSettings, using func(*Context, *T) error) {
	mapping.editResource = r
	button := template
	withForm := false
	if form != nil {
		mapping.schema = form.schema.children()
		button = form.saveAction
		withForm = len(mapping.schema) != 0
		if button.fill == nil && button.fillUsing == nil {
			mapping.mutateFill = func(ctx *Context, data map[string]any) (map[string]any, error) {
				return button.replicaFill(ctx, data, withForm, mapping)
			}
		}
	}
	settings := button.replicate
	hook, _ := settings.beforeSaved.(func(*Context, *T) error)
	mapping.replicate = func(ctx *Context, source, record *T, attributes db.Values) error {
		here := replicaSourceContext(ctx)
		replica := model.Replicate(*source)
		value := reflect.ValueOf(&replica).Elem()
		excluded, err := settings.excludedAttributes(here)
		if err != nil {
			return err
		}
		for _, column := range excluded {
			field, err := persistenceColumn[T](column)
			if err != nil {
				return err
			}
			field.Value(value).SetZero()
		}
		// The form's values replace the copied attributes.
		mapped := reflect.ValueOf(record).Elem()
		for column := range attributes {
			field, err := persistenceColumn[T](column)
			if err != nil {
				return err
			}
			field.Value(value).Set(field.Value(mapped))
		}
		if !withForm && button.mutateRecordDataUsing != nil {
			if err := applyReplicaChanges(here, button.mutateRecordDataUsing, source, value, excluded); err != nil {
				return err
			}
		}
		if hook != nil && using == nil {
			if err := hook(here, &replica); err != nil {
				return err
			}
		}
		*record = replica

		return nil
	}
	if using != nil {
		mapping.CreateUsing(func(ctx *Context, record *T, _ db.Values) error {
			if err := using(replicaSourceContext(ctx), record); err != nil {
				return err
			}
			_, err := r.actionSubjectKey(recordContext(ctx, record))
			if err != nil && ctx.actionFeedback != nil && ctx.actionFeedback.outcome == "failure" {
				return resourceActionFailure{cause: err}
			}

			return err
		})
	}
}

func rememberReplicaSource(ctx *Context) {
	if ctx.subject == nil {
		ctx.replicaSource = nil

		return
	}
	source := *ctx.subject
	source.instance = ctx.subjectInstance()
	ctx.replicaSource = &source
}

func replicaSourceContext(ctx *Context) *Context {
	here := *ctx
	here.subject = ctx.replicaSource
	here.replacements = nil

	return &here
}

// The form fills from the source, without excluded attributes and with new
// owned related records.
func (a *Action) replicaFill[T any](ctx *Context, data map[string]any, mutate bool, mapping *ModelPersistence[T]) (map[string]any, error) {
	excluded, err := a.replicate.excludedAttributes(ctx)
	if err != nil {
		return nil, err
	}
	if mutate && len(excluded) != 0 {
		state := NewFormState(data)
		here := newContext(ctx, state)
		source, err := ctx.Subject[T]()
		if err != nil {
			return nil, err
		}
		configured, err := mapping.configured(here, source, state)
		if err != nil {
			return nil, err
		}
		// Only root mappings apply: related records can have the same columns.
		// Keep an explicit nil so filling cannot fall back to the source.
		for _, attribute := range configured.attributes {
			if attribute.path != "" && slices.Contains(excluded, attribute.column) {
				state.Set(attribute.path, nil)
			}
		}
		for _, association := range configured.associations {
			if slices.Contains(excluded, association.ForeignKey) {
				state.Set(association.path, nil)
			}
		}
		data = state.All()
	}
	// Without a form, the callback changes the copy when it is saved.
	if !mutate {
		return data, nil
	}
	if a.mutateRecordDataUsing != nil {
		data, err = a.mutateRecordDataUsing(ctx, data)
		if err != nil {
			return nil, err
		}
	}
	// Exclusions and mutation can reveal a dynamic linked layout.
	state := NewFormState(data)
	source, err := ctx.Subject[T]()
	if err != nil {
		return nil, err
	}
	if _, err := mapping.configured(newContext(ctx, state), source, state); err != nil {
		return nil, err
	}

	return data, nil
}

// An item without a record selector saves as a new related record of the copy,
// so each owned record the filled form lists is copied.
func copyOwnedRecords(resolved *tree, state *FormState) {
	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		if entry.itemSchema() == nil || entry.field.ItemIdentity() != "_record" {
			continue
		}
		items, _ := state.Get(entry.path).(Items)
		for _, item := range items {
			state.Set(join(join(entry.path, item.Key), "_record"), nil)
		}
	}
}

// A fixed form's linked layouts are known when the action is bound.
func (a *Action) replicaSchemaLinkProblem() error {
	if a.actionSchema == nil {
		return nil
	}
	schema, fixed := a.actionSchema.Value()
	if !fixed {
		return nil
	}

	return replicaLinkProblem(schema.children())
}

// Only the values the callback changes apply to the copy, so it never takes the source's key.
func applyReplicaChanges[T any](ctx *Context, mutate func(*Context, map[string]any) (map[string]any, error), source *T, replica reflect.Value, excluded []string) error {
	data := map[string]any{}
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		if slices.Contains(excluded, field.Column) {
			continue
		}
		value, err := normalize(field.Value(reflect.ValueOf(source).Elem()).Interface())
		if err != nil {
			return err
		}
		data[field.Column] = value
	}
	changed, err := mutate(ctx, cloneValue(data).(map[string]any))
	if err != nil {
		return err
	}
	for _, column := range slices.Sorted(maps.Keys(changed)) {
		value := changed[column]
		if original, present := data[column]; present && reflect.DeepEqual(original, value) {
			continue
		}
		field, err := persistenceColumn[T](column)
		if err != nil {
			return err
		}
		destination := reflect.New(field.Value(replica).Type())
		raw, err := json.Marshal(value)
		if err != nil {
			return err
		}
		if err := json.Unmarshal(raw, destination.Interface()); err != nil {
			return fmt.Errorf("filament: MutateRecordDataUsing set %q to a value its column can't hold: %w", column, err)
		}
		field.Value(replica).Set(destination.Elem())
	}

	return nil
}

// A linked record, such as a project's client, is independent of the copy,
// which keeps the same link, at any depth of the form.
func replicaLinkProblem(components []Component) error {
	for _, component := range components {
		var relationship *relationshipSetting
		var nested []Component
		if field, ok := component.(Field); ok {
			settings := field.base()
			relationship = settings.relationship
			if items := field.ItemSchema(); items != nil {
				schema, _ := items.Value()
				nested = append(nested, schema.children()...)
			}
			for _, child := range settings.contentSlots {
				nested = append(nested, child)
			}
		} else if settings := settingsOf(component); settings != nil {
			relationship = settings.relationship
			schema, _ := settings.schema.Value()
			nested = append(nested, schema.children()...)
			for _, child := range settings.slots {
				nested = append(nested, child)
			}
		}
		if relationship != nil && relationship.link != nil {
			return errReplicaLink(relationship)
		}
		if err := replicaLinkProblem(nested); err != nil {
			return err
		}
	}

	return nil
}

type replicaFormKey struct{}

func errReplicaLink(relationship *relationshipSetting) error {
	return fmt.Errorf("filament: a replicate form cannot edit the linked [%s] record, since the copy keeps the same link", relationship.name)
}

func replicateModal(modal *modalSettings, confirmation *Prop[bool]) {
	modal.defaultSubmitActionLabel = "filament-actions::replicate.single.modal.actions.replicate.label"
	if confirmation == nil || modal.description != nil {
		return
	}
	required := *confirmation
	modal.description = NewProp[*string](func(ctx *Context) (*string, error) {
		if enabled, err := required.Resolve(ctx); err != nil || !enabled {
			return nil, err
		}

		return new(localization.Get(ctx, "filament-actions::modal.confirmation")), nil
	})
}

// From a record page header, the copy opens on its own edit page when the user may edit it.
func (a *Action) replicaRedirect(page *Page, keys []string, resource ResourceReader) *Action {
	if a.replicate == nil || page == nil || len(keys) == 0 || keys[0] != "headerActions" || !strings.Contains(page.slug, "{record}") || a.options["successRedirectUrl"] != nil {
		return a
	}

	return a.snapshot().SuccessRedirectURL(func(ctx *Context) (string, error) {
		if !resource.HasPage("edit") {
			return "", nil
		}
		key, err := resource.recordPageKey(ctx, "edit")
		if err != nil || key == "" {
			return "", err
		}

		return resource.URL().Page("edit").Record(ctx.subjectInstance()).Build(ctx)
	})
}
