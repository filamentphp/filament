package filament

import (
	"cmp"

	"go.laravel.com/str"
)

// ParentResourceRegistration describes how a parent resource owns a child.
type ParentResourceRegistration struct {
	resource            ResourceReader
	relationship        string
	inverseRelationship string
	page                string
}

// AsParent starts a separate registration for a child resource.
func (r *Resource[T]) AsParent() *ParentResourceRegistration {
	return &ParentResourceRegistration{resource: r}
}

// Relationship selects the parent's has_many or belongs_to_many field.
func (p *ParentResourceRegistration) Relationship(name string) *ParentResourceRegistration {
	p.relationship = name

	return p
}

// InverseRelationship selects the child's field pointing to the parent.
func (p *ParentResourceRegistration) InverseRelationship(name string) *ParentResourceRegistration {
	p.inverseRelationship = name

	return p
}

// WithoutInverseRelationship restores the default inverse relationship name.
func (p *ParentResourceRegistration) WithoutInverseRelationship() *ParentResourceRegistration {
	return p.InverseRelationship("")
}

// Page selects the parent page for this relationship.
func (p *ParentResourceRegistration) Page(name string) *ParentResourceRegistration {
	p.page = name

	return p
}

// WithoutPage restores the default parent page name.
func (p *ParentResourceRegistration) WithoutPage() *ParentResourceRegistration {
	return p.Page("")
}

type parentResource interface {
	parentRegistration() *ParentResourceRegistration
}

func (r *Resource[T]) parentRegistration() *ParentResourceRegistration { return r.AsParent() }

func (p *ParentResourceRegistration) parentRegistration() *ParentResourceRegistration { return new(*p) }

// ParentResource sets the owner of related writes.
func (r *Resource[T]) ParentResource(parent parentResource) *Resource[T] {
	if nilResourceDefinition(parent) {
		panic("filament: use WithoutParentResource to remove the parent")
	}

	return r.setParentResource(parent.parentRegistration())
}

// WithoutParentResource removes the parent declaration.
func (r *Resource[T]) WithoutParentResource() *Resource[T] {
	return r.setParentResource(nil)
}

func (r *Resource[T]) setParentResource(parent *ParentResourceRegistration) *Resource[T] {
	if len(r.panels) != 0 {
		panic("filament: set the parent before adding the resource to a panel")
	}
	r.parent = parent
	// Invalidate placements bound to a previous parent, including an unscoped action.
	if r.actionDefinitions != nil {
		r.actionRegistry = registerActions(r, r.actionDefinitions)
	}

	return r
}

func (r *Resource[T]) parentForActions() *parentRelationship {
	if r.parent == nil {
		return nil
	}

	return r.parent.resource.actionRelationship(cmp.Or(r.parent.relationship, str.Plural(r.resourceModel().Name())))
}
