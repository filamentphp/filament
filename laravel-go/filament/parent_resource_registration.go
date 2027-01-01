package filament

import "go.laravel.com/db"

// ParentResourceRegistration nests a resource under the records of a parent
// resource, through one of the parent model's has_many or belongs_to_many
// relationships.
type ParentResourceRegistration struct {
	parent       ResourceReader
	relationship string
	inverse      string
	page         string
	// pivotAttributes are the values on each record's link to the parent that the nested API reads.
	pivotAttributes []*Attribute
}

type parentResourceSource interface {
	parentResourceRegistration() *ParentResourceRegistration
}

// AsParent starts a registration that nests another resource under this one's records.
func (r *Resource[T]) AsParent() *ParentResourceRegistration {
	return &ParentResourceRegistration{parent: r}
}

func (r *Resource[T]) parentResourceRegistration() *ParentResourceRegistration { return r.AsParent() }

func (p *ParentResourceRegistration) parentResourceRegistration() *ParentResourceRegistration {
	return new(*p)
}

// Relationship names the parent model's has_many or belongs_to_many field
// that holds the nested records, such as "Lessons". It defaults to the
// nested model's name made plural.
func (p *ParentResourceRegistration) Relationship(name string) *ParentResourceRegistration {
	p.relationship = db.ColumnName(name)

	return p
}

// InverseRelationship names the nested model's relationship to the parent,
// such as "Course", which also names the parent's route parameter, {course}.
// It defaults to the parent model's name, or its plural when only that
// relationship exists.
func (p *ParentResourceRegistration) InverseRelationship(name string) *ParentResourceRegistration {
	p.inverse = db.ColumnName(name)

	return p
}

// WithoutInverseRelationship restores the inferred inverse relationship.
func (p *ParentResourceRegistration) WithoutInverseRelationship() *ParentResourceRegistration {
	return p.InverseRelationship("")
}

// Page names the parent's record page that lists the nested records. Redirects
// and back links prefer it to the nested list page. Without it, they use the
// nested list, then the parent's page named after the relationship, such as
// "lessons", then the parent's view, edit and list pages.
func (p *ParentResourceRegistration) Page(name string) *ParentResourceRegistration {
	p.page = name

	return p
}

// WithoutPage restores the page inferred from the relationship name.
func (p *ParentResourceRegistration) WithoutPage() *ParentResourceRegistration {
	return p.Page("")
}

// AllowPivotAttributes replaces the values on each nested record's link to
// the parent record that the nested API reads into meta.pivot, such as a
// member's role on a team. The relationship must be belongs_to_many and
// declare each column on its join model. Calling it without attributes
// removes them.
func (p *ParentResourceRegistration) AllowPivotAttributes(attributes ...HasAttribute) *ParentResourceRegistration {
	p.pivotAttributes = pivotAttributesFrom(attributes)

	return p
}

// ParentResource nests the resource under a parent resource, or a
// registration from [Resource.AsParent] that configures the relationship.
// Every request must then name an accessible parent record, and the
// resource only reads, counts and changes that record's related records.
// Its create, edit and delete actions create through the relationship and
// check that each record still belongs to the parent before committing.
func (r *Resource[T]) ParentResource(parent parentResourceSource) *Resource[T] {
	if nilResourceDefinition(parent) {
		panic("filament: use WithoutParentResource to remove the parent resource")
	}

	return r.setParentResource(parent.parentResourceRegistration())
}

// WithoutParentResource stops nesting the resource under a parent.
func (r *Resource[T]) WithoutParentResource() *Resource[T] {
	return r.setParentResource(nil)
}

func (r *Resource[T]) setParentResource(parent *ParentResourceRegistration) *Resource[T] {
	if len(r.panels) != 0 {
		panic("filament: set the parent resource before registering the resource on a panel")
	}
	r.parent = parent
	// Invalidate placements bound to a previous parent, including an unscoped action.
	if r.actionDefinitions != nil {
		r.actionRegistry = registerActions(r, r.actionDefinitions)
	}

	return r
}

func (r *Resource[T]) parentRegistration() *ParentResourceRegistration { return r.parent }

// parentForActions is the relationship a model-backed child's actions create
// through and check membership in. A data source's callbacks scope its writes.
func (r *Resource[T]) parentForActions() *parentRelationship {
	if r.parent == nil || r.source != nil {
		return nil
	}

	return r.parent.parent.actionRelationship(r.parent.relationshipName(r.resourceModel()))
}
