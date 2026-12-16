# Panels and resources

[Specification index](README.md) · **Status: Draft**

## Introduction

Panels organize application capabilities across interfaces. Resources describe the records, relationships, reads, and actions available within a panel.

## Panels

A **panel** is a purpose-specific area of an application. It determines which resources and capabilities are available. Every resource belongs to a panel.

A panel may expose any chosen combination of UI, API, and agent interfaces. API-only and agent-only panels do not require page definitions. Every implementation must support the core constructs, but an individual panel need not use every construct or interface.

Exposing a capability through one interface does not automatically expose it through another. Shared access rules and application safeguards apply through every interface that exposes it.

**Example:** customer and fulfilment panels can both work with orders. Customers might request cancellation; fulfilment staff might record shipments. Sharing the underlying model does not require sharing the available actions.

### Authentication and panel access

| Boundary | Requirement |
| --- | --- |
| Identity | Integrate with the host application or framework's authentication without requiring a separate identity system. |
| Panel access | Applications determine who may access each panel. Panel access applies to every request the panel's UI makes, including submissions and component server calls, not only page loads. |
| Record and action access | Panel access does not automatically grant access to every record or action. |
| Interfaces | UI, API, and agent interfaces may authenticate differently. API and agent access must not require Filament's browser UI. |

Authentication mechanisms, including any browser-assisted login or consent, remain implementation-owned.

### Authentication UI capabilities

Implementations must provide configurable support for these authentication UI capabilities. Each panel chooses which features to enable.

| Area | Capabilities |
| --- | --- |
| Access | Sign in and sign out. |
| Registration | Create an account. |
| Recovery | Request and complete a password reset. |
| Email verification | Verify an email address, including a changed address. |
| Profile | Edit account details. |
| Multi-factor authentication | Set up, manage, and complete additional authentication challenges. |

Applications can customize or replace the UI. It uses the host authentication system so Filament does not introduce a second identity system.

### Tenancy

Panels may optionally operate within a tenant context, such as a team or organization.

| Boundary | Requirement |
| --- | --- |
| Tenant identity and access | Applications define tenants and who may access them. |
| Interfaces | UI, API, and agent interfaces must establish authorized tenant context and preserve applicable tenant restrictions through reads and actions. |
| Shared data | Applications may explicitly expose shared, non-tenant-scoped data. Not every resource must belong to a tenant. |

Tenancy describes an access boundary, not a required database arrangement or tenancy package.

### Tenant UI capabilities

Implementations must provide configurable support for these tenant UI capabilities. Panels choose which capabilities to enable, and applications can customize or replace the UI.

| Capability | Purpose |
| --- | --- |
| Tenant selection and switching | Choose among tenants the user may access. |
| Tenant registration | Create a tenant when the application permits it. |
| Tenant profile | Edit tenant details when authorized. |

This baseline does not require billing, subscriptions, invitations, or a built-in role-management system.

### Panel-wide search

Implementations must support configurable search across participating resources within a panel, distinct from filtering an individual list.

| Area | Requirement |
| --- | --- |
| Participation | Applications choose which resources participate and which values are searchable. |
| Access | Results respect record access, field restrictions, tenant scope, and any required parent context. |
| Result configuration | Applications can configure result titles, supporting details, and destination pages in the UI. |
| Interfaces | API and agent exposure is independently configurable. |

Panel-wide search must not bypass the parent-context requirement for nested resources.

Search engines, indexing, ranking, and result presentation remain implementation-owned.

### Branding and appearance

| Area | Requirement |
| --- | --- |
| Branding | Applications can configure the panel's brand name, logo, colors, and typography. |
| Appearance | Support light and dark appearance, with applications controlling which are available. |
| Custom styling | Applications can supply custom styling for each panel, targeting stable, documented styling hooks. Each panel's styling affects only that panel and stays separate from the styling of the application's other pages. |

Implementations need recognizable capabilities, not pixel-identical output.

## Resources

A **resource** describes one kind of record, how it is identified, who can access it, and what callers can do with it. Pages present that resource. Keeping its shared behavior outside pages lets APIs and agents use the same rules.

| Requirement | What this means |
| --- | --- |
| Native model integration | Connecting a resource to the host framework's model should require no custom persistence plumbing. |
| Other persistence layers | Resources must not depend on one particular ORM. |
| Per-action customization | Using a model must not force every action to use its default persistence behavior. |
| Different uses of the same data | Panels may expose different views and actions over the same underlying models. |

Resources without persistent records are deferred. Implementations may support them, but the initial specification does not require it. Alternative persistence layers remain supported; custom pages, forms, and tables can serve workflows that do not need a resource.

### Soft deletion

Where the underlying persistence layer supports soft deletion, resources can opt in. **Restoring a deleted record makes it available again.** [Record recovery](collaboration.md#record-history-and-recovery) reverses changes to values on a record.

| Capability | Required behavior |
| --- | --- |
| Reading | Exclude soft-deleted records by default, including from search and relationships. Authorized callers can include them or request only deleted records where the resource allows it. |
| Actions | Support soft deletion, restoration, and permanent deletion with separate authorization for each. |
| Pending work | Restoration does not resume pending work or make earlier proposals or approvals current. Recheck the target and applicable rules. A draft from before deletion requires [conflict resolution](collaboration.md#live-editing-guarantees) before saving, even if the restored values are unchanged. |

### Nested resources

Resources can be nested within other resources. Nesting establishes parent-record context for the child resource across UI, API, and agent interfaces; it is not merely a navigation structure.

| Behavior | Requirement |
| --- | --- |
| Lists | Restrict the child records to those belonging to the parent record. |
| Individual reads and actions | Operate within the parent-record context. |
| Creation | Allow new child records to be associated with the parent record. |
| Access | Access to the parent does not automatically grant access to its child records or their actions. The applicable access checks still apply. |

Nested resources require parent-record context across all interfaces. Missing parent context must not broaden access to an unscoped list, read, or action. Standalone exposure of the same nested resource is outside the initial specification.

Presentation and routing remain implementation-owned.

### Relationship management and nested resources

Relationship management and nested resources are independent capabilities that can be used together.

| Concept | Responsibility |
| --- | --- |
| Relationship context | Identify the parent record, which records belong to it, and how creation or linking affects the relationship. Applicable scoping and access rules apply across interfaces. |
| Nested resource | Provide the child resource's reads, actions, and optional pages within parent-record context. |
| Relation manager or related page | Present UI for managing related records, with or without a nested resource. |

A nested resource does not require a relation manager or related page as its listing or entry point. Relationship management does not require a nested resource.

When a relation manager or related page targets a nested resource, it reuses that resource's parent-scoped reads and actions. Presentation-specific customization may narrow selection but must not bypass the resource's baseline access rules.

This separation lets applications manage relationships without creating a nested resource, and use nested resources without a special UI entry point.

### Relationship actions

Relationship management supports these distinct capabilities where the application makes them available:

| Capability | Meaning |
| --- | --- |
| Create related record | Create a record and establish its relationship to the parent. |
| Link existing record | Establish a relationship without creating the record. |
| Unlink record | Remove the relationship without deleting the record. |
| Edit or delete record | Change or delete the record itself, rather than just its relationship. |

Each capability is an action subject to applicable authorization and application rules. Permission to unlink does not imply permission to delete. Applications determine which actions are available and which relationships can be changed.

The specification does not prescribe ORM-specific distinctions or action names for linking and unlinking.

### Relationship-specific data

A relationship may carry values of its own, such as a user's role within a team. These values describe the relationship rather than the related record globally.

| Capability | Requirement |
| --- | --- |
| Reading | Related-record reads can include relationship-specific values. |
| Writing | Actions can accept and change these values when establishing or updating a relationship. |
| Interfaces and access | These capabilities are available through configured UI, API, and agent interfaces, subject to applicable access rules. |

No pivot table, particular ORM, or separate resource for the relationship is required.

---

Related: [Reading data](reading-data.md) · [Actions and saving data](actions.md) · [Pages and navigation](pages-and-navigation.md)

[Back to the specification index](README.md)
