package filament

import (
	"context"
	"errors"
	"fmt"
	"reflect"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"
)

// Model supplies the model when no page or table supplies it.
func (a *Action) Model[T any]() *Action {
	if a.resourceAction == nil || a.isRegistered != nil {
		panic("filament: set Model on a record action definition")
	}
	a.resourceAction.model = actionRecords[T]()

	return a
}

// Record selects a saved record. Its key is looked up again before writing.
func (a *Action) Record[T any, V *T | func(*Context) (*T, error)](record V) *Action {
	if record == nil || a.resourceAction == nil || a.create != nil {
		panic("filament: Record needs an existing record action and a record or resolver")
	}
	if a.isRegistered == nil {
		a.Model[T]()
	}

	return a.Subject(NewSubject[T]().ResolveUsing(NewProp[*T](record).Resolve))
}

type actionRecordSource interface {
	resourceModel() reflect.Type
	bindRecordAction(*Action) registeredAction
}

// The model owns record lookup and persistence. Only a host can supply
// additional policies, schemas, page routes and shared registrations.
type modelRecords[T any] struct {
	key        db.Field
	keyType    reflect.Type
	host       *Resource[T]
	scope      *Prop[*model.Builder[T]]
	tableOwner *Context
}

func actionRecords[T any]() *modelRecords[T] {
	key, keyType := modelKey[T]()

	return &modelRecords[T]{key: key, keyType: keyType}
}

func (r *Resource[T]) recordsForActions() *modelRecords[T] {
	return &modelRecords[T]{key: r.key, keyType: r.keyType, host: r}
}

func (r *Resource[T]) bindRecordAction(template *Action) registeredAction {
	return r.recordsForActions().bindRecordAction(template)
}

func (r *modelRecords[T]) resourceModel() reflect.Type { return reflect.TypeFor[T]() }

func (r *modelRecords[T]) bindRecordAction(template *Action) registeredAction {
	if template.export != nil {
		return r.bindExport(template)
	}
	if template.imports != nil {
		return r.bindImport(template)
	}
	switch template.resourceAction.ability {
	case abilityCreate:
		return r.bindCreate(template)
	case abilityEdit:
		return r.bindEdit(template)
	case abilityView:
		return r.bindView(template)
	case abilityDelete:
		return r.bindDelete(template)
	case abilityReplicate:
		return r.bindReplicate(template)
	case abilityRelationship:
		parent, picker := template.resourceAction.buildPicker(template)
		return r.bindRelationshipAction(template, parent, picker)
	default:
		panic("filament: expected a record action")
	}
}

func (r *modelRecords[T]) query(ctx context.Context, key any) (*model.Builder[T], error) {
	if r.host != nil {
		return r.host.query(ctx, key, nil, PaginationModeDefault)
	}
	ownership, err := scopedOwnership[T](ctx)
	if err != nil {
		return nil, err
	}
	query := ownership.newQuery()
	if r.scope == nil {
		return query, nil
	}
	// Rebuild the table's scope with its own subject, but on the current transaction.
	owner := r.tableOwner.Clone()
	owner.Context = ctx
	scope, err := r.scope.Resolve(owner)
	if err != nil {
		return nil, err
	}
	if scope == nil || !reflect.DeepEqual(scope, scope.On(nil)) {
		return nil, errors.New("filament: record actions require a table query on the request connection")
	}

	return restrictQuery(query, scope.Reorder().Select(r.key.Column), r.key.Column, PaginationModeDefault), nil
}

func (r *modelRecords[T]) authorizeViewAny(ctx context.Context) error {
	if r.host == nil {
		return nil
	}

	return r.host.AuthorizeViewAny(ctx)
}

func (r *modelRecords[T]) authorizeView(ctx context.Context, record *T) error {
	if r.host == nil {
		return nil
	}

	return r.host.AuthorizeView(ctx, record)
}

func (r *modelRecords[T]) singularLabel() string {
	if r.host != nil {
		return r.host.singularLabel()
	}

	return strings.ReplaceAll(str.Kebab(r.resourceModel().Name()), "-", " ")
}

func (r *modelRecords[T]) titleCaseSingularLabel() string {
	if r.host != nil {
		return r.host.titleCaseSingularLabel()
	}

	return str.Title(r.singularLabel())
}

// Also promoted by the typed relationship picker builders.
func (a *Action) recordActionDefinition() *Action { return a }

func (a *Action) bindLocal(source actionRecordSource, parent *parentRelationship) (registeredAction, error) {
	if source == nil {
		return registeredAction{}, fmt.Errorf("filament: provide a model or record for action %q", a.GetKey())
	}
	if a.approval != nil || a.retryable || a.resourceAction.resultGuard != nil || a.api != nil || a.parentRun != nil {
		return registeredAction{}, fmt.Errorf("filament: register action %q to use approvals, receipts or the API", a.GetKey())
	}
	if resource, ok := source.(ResourceReader); a.requiresReadIdentifier && (!ok || !resource.hasReadIdentifier()) {
		return registeredAction{}, errors.New("filament: configure ReadIdentifierUsing on the resource")
	}
	template := a.snapshot()
	template.resourceAction = new(*a.resourceAction)
	template.resourceAction.definition = a
	template.resourceAction.local = true
	if resource, ok := source.(ResourceReader); ok && template.resourceAction.usesParent() {
		if nested := resource.parentForActions(); nested != nil {
			if template.resourceAction.parent != nil {
				return registeredAction{}, errors.New("filament: a nested action already has a parent relationship")
			}
			parent = nested
		}
	}
	if template.resourceAction.usesParent() && template.resourceAction.parent == nil {
		template.resourceAction.parent = parent
	}
	if template.replicate != nil {
		if err := template.replicaSchemaLinkProblem(); err != nil {
			return registeredAction{}, err
		}
	}

	return source.bindRecordAction(template), nil
}

func (a *Action) bindDefaults(mode resolveMode, keys []string) (*Action, error) {
	var source actionRecordSource
	var parent *parentRelationship
	page := mode.actionPage
	if table := mode.actionTable; table != nil {
		page = nil
		if table.relationship != nil {
			parent = table.relationship.parent
		}
		if parent != nil && !mode.recordActions && a.resourceAction.ability == abilityRelationship {
			// A relationship picker acts on the owner, not a child from the table.
			source = parent.resource
		} else if mode.live && table.resource != nil {
			var err error
			source, err = table.resource(newContext(mode.ctx, mode.state))
			if err != nil {
				return nil, err
			}
		} else if table.actionSource != nil {
			owner := newContext(mode.ctx, mode.state)
			if mode.recordActions {
				owner.subject = owner.subject.parent
			}
			source = table.actionSource(owner)
		}
	} else if page != nil {
		source = page.resource
	}
	if explicit := a.resourceAction.model; explicit != nil && (source == nil || explicit.resourceModel() != source.resourceModel()) {
		source = explicit
		parent = nil
	}
	if a.isRegistered == nil {
		bound, err := a.bindLocal(source, parent)
		if err != nil {
			return nil, err
		}
		a = bound.placement()
	}
	if table := mode.actionTable; table != nil && table.relationship != nil && !mode.recordActions && !a.subject.set && a.pageSubject() != nil && a.resourceAction.ability != abilityRelationship {
		// A header has no selected child. Don't fall back to the route record on a self-relationship.
		a = a.snapshot().WithoutSubject()
	}
	resource, ok := source.(ResourceReader)
	if !ok || a.lookup != nil && a.lookup.source != resource || a.url.dynamic() || a.url.value != "" {
		return a, nil
	}
	if page != nil && page.listRecords && len(keys) > 0 && keys[0] == "headerActions" && a.save != nil && a.options["successRedirectUrl"] == nil {
		a = a.snapshot().SuccessRedirectURL(func(ctx *Context) (string, error) {
			return ctx.Request().FullURL(), nil
		})
	}
	a = a.replicaRedirect(page, keys, resource)
	if a.isView() && resource.HasPage("edit") && (page == nil || !page.editRecord && page.name != "edit") {
		a = a.snapshot()
		a.linkViewEditToPage = true
	}
	if !a.canUsePageDestination() {
		return a, nil
	}
	var destination string
	switch a.resourceAction.ability {
	case abilityCreate:
		destination = "create"
	case abilityEdit:
		if a.resourceAction.source != nil || page != nil && page.editRecord {
			return a, nil
		}
		destination = "edit"
	case abilityView:
		if page != nil && page.viewRecord != nil {
			return a, nil
		}
		destination = "view"
	default:
		return a, nil
	}
	if !resource.HasPage(destination) || page != nil && page.name == destination ||
		a.lookup != nil && a.lookup.name != destination {
		return a, nil
	}

	return a.snapshot().linkToResourcePage(resource, destination), nil
}

func (a *Action) canUsePageDestination() bool {
	return a.parentRelationship() == nil && len(a.surfaces) == 0 && !a.url.dynamic() && a.url.value == ""
}

func (a *Action) linkToResourcePage(resource ResourceReader, destination string) *Action {
	a.cancelParentActions = nil
	authorize := a.authorize

	return a.AuthorizeUsing(func(ctx *Context) error {
		if authorize != nil {
			if err := authorize(ctx); err != nil {
				return err
			}
		}
		if destination == "create" {
			panel := memoOf(ctx).panel
			parents, err := parentRouteKeys(ctx, resource)
			if err != nil {
				return err
			}
			_, page, err := bindPage(ctx, panel, resourceRouteName(panel.id, resource.resourceSlug(), destination), "", parents, "", true)
			if err != nil {
				return err
			}

			return auth.Allow(page != nil)
		}
		key, err := resource.recordPageKey(ctx, destination)
		if err != nil {
			return err
		}

		return auth.Allow(key != "")
	}).URL(func(ctx *Context) (string, error) {
		url := resource.URL().Page(destination)
		if destination != "create" {
			url.Record(ctx.subjectInstance())
		}

		return url.Build(ctx)
	})
}

// RunRecord runs a standalone built-in action. T supplies the model for a create;
// other actions require Record. A view returns the fresh record without writing.
func (a *Action) RunRecord[T any](ctx context.Context, data ...map[string]any) (*T, error) {
	if a.resourceAction == nil || a.resourceAction.ability == 0 || a.isRegistered != nil || len(data) > 1 || len(data) != 0 && (a.isView() || a.resourceAction.ability == abilityDelete) {
		return nil, errors.New("filament: expected a standalone record action with at most one form submission")
	}
	if auth.ID(ctx) == "" {
		return nil, auth.ErrUnauthenticated
	}
	records := actionRecords[T]()
	if explicit := a.resourceAction.model; explicit != nil && explicit.resourceModel() != records.resourceModel() {
		return nil, errors.New("filament: RunRecord must match the action's model")
	}
	bound, err := a.bindLocal(records, nil)
	if err != nil {
		return nil, err
	}
	button := bound.placement()
	var input map[string]any
	if len(data) > 0 {
		input = data[0]
	}
	var key any
	if a.create == nil {
		here, err := a.subject.context(newContext(withActionMemo(ctx), nil), "record")
		if err != nil {
			return nil, err
		}
		key, err = records.actionSubjectKey(here)
		if err != nil {
			return nil, auth.DenyAsNotFound()
		}
	}
	if a.save != nil {
		return button.submitRecord[T](ctx, key, input, nil)
	}
	if a.isView() {
		record, err := records.findModel(ctx, key, false)
		if err != nil {
			return nil, err
		}
		if err := button.authorizer()(recordContext(newContext(ctx, nil), &record)); err != nil {
			return nil, err
		}

		return &record, nil
	}
	if a.resourceAction.ability == abilityRelationship {
		return button.submitRelationship[T](ctx, bound, key, input, nil, nil)
	}

	return runActionTransaction(ctx, func(transaction context.Context) (*T, error) {
		here := newContext(withActionMemo(transaction), nil)
		here.actionFeedback = &actionOutcome{}
		if err := button.resourceAction.prepare(here, key, nil); err != nil {
			return nil, err
		}
		if button.authorize != nil {
			if err := button.authorize(here); err != nil {
				return nil, err
			}
		}
		if _, err := button.process(here, bound.method, nil); err != nil || here.actionFeedback.outcome != "" {
			return nil, err
		}

		return here.Subject[T]()
	})
}
