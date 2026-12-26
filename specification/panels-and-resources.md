# Panels and resources

[Specification index](README.md) · **Status: Draft**

## Introduction

A customer looking up an order wants to know when it will arrive. The person packing it needs to know what to put in the box. They work with the same order, but there's little reason to give them the same view of it, let alone the same actions.

## Panels

A **panel** brings together the parts of an application that serve a particular purpose. In a customer panel you might let people cancel their own orders. In a fulfillment panel you might let warehouse staff record shipments.

Each panel can offer any combination of a browser UI, an API, and an agent interface. You can build a panel entirely for an API or an agent without defining a single page. Exposing a read or action through one interface doesn't expose it through the others. Wherever you offer it, the same application rules apply.

### Authentication and panel access

Filament uses the application's existing authentication system. The interfaces can authenticate callers differently, so an API client or agent doesn't need to use Filament's browser UI.

You decide who can enter each panel. Filament checks panel access on every UI request, including form submissions and [component server calls](schemas-and-components.md#component-server-calls). Someone who can enter the panel still needs permission to read a particular record or run an action.

### Authentication UI capabilities

Choose which parts of the account experience to offer in each panel. For instance, customers might register themselves while staff sign in with accounts you provide.

Filament supplies UI for signing in and out, registering, requesting and completing a password reset, editing a profile, and verifying new or changed email addresses. Users can also set up and manage [multi-factor authentication](#multi-factor-authentication) and complete the additional challenges when signing in. You can customize or replace any of this UI.

### Multi-factor authentication

Someone signs in to your application with just a password, then opens a staff panel that requires a second factor. Having an authenticator app set up doesn't mean they used it this time. The panel asks for a code unless your application can confirm that this account already passed an acceptable challenge in this session.

Setup is optional by default. For browser sign-in, you can require a second factor for everyone or for particular users in each panel. A panel can restrict which methods it accepts but can't relax your application's rules. If your configuration leaves no way to meet a requirement, Filament reports a configuration error. If that only becomes clear for a particular user, the panel denies access.

Your authentication system manages credentials, verifies codes and completes sign-in. Users pair an app once across panels. Your application controls the name shown in the app, code lifetimes and recovery settings.

#### Signing in

You can keep your own sign-in page or use Filament's. If the password is wrong or the user lacks panel access, Filament shows the same error and sends no code. Otherwise it challenges enrolled users even when setup is optional. The application signs them in and honors “Remember me” only after they pass and Filament rechecks access. Filament checks [tenant access](#tenancy) before returning them to the requested page.

Filament offers email codes only if your application supplies them and the panel accepts them. It never falls back to email automatically or counts address verification as a sign-in challenge. Status messages such as “Code sent” appear in [popup notifications](notifications.md). Validation errors appear beside the code field.

#### Setting up and managing methods

First-time setup needs a recent identity check, such as the password just entered, and any required email verification. Users can scan a QR code or enter a setup key and confirm their first app code without a tenant or a profile page. If setup is mandatory, the rest of that panel stays closed until they finish.

Users can add or remove methods from their personal profile. Removing the last required method sends them back to setup. If your application issues recovery codes, users can save them. In panels that accept recovery codes, each works once in place of an app code. If you allow replacement, a new set invalidates the old one.

Once enrolled, users need a second-factor code, an accepted recovery code or your application's account recovery process to add or remove methods, view recovery codes or replace them. A password alone isn't enough, even in a less restrictive panel.

If email is someone's only method, you may let them use an email code to pair an app. That makes setup depend on the security of their inbox. They still need an app code to enter an app-only panel.

### Tenancy

If a user belongs to two organizations, their access to both doesn't tell you which organization's orders to show. A tenant-aware panel establishes which tenant the caller is working in and checks they can access it. That choice follows reads and actions across the UI, API, and agent interfaces.

Your application defines what a tenant is and who belongs to it. It can also explicitly share data across tenants. For example, every organization might use the same product catalogue but keep its own orders private.

### Tenant UI capabilities

Filament provides controls for switching between tenants the user can access, registering a tenant, and editing its profile. Each panel can enable, customize, or replace these independently. Billing, subscriptions, invitations, and role management remain with the application.

### Panel-wide search

When someone enters an email address in the panel's search box, they might be looking for a customer or for an order placed with that address. Unlike [searching a list](reading-data.md#filtering-boundaries), panel-wide search can return both.

You choose which resources and values to search, how to title each result, which details to show, and which page to open. You can also expose search to API clients and agents independently. Results must respect record and field access, tenant scope, and the parent required by a [nested resource](#nested-resources).

### Branding and appearance

Each panel has its own brand name, logo, colors, typography, and choice of light and dark appearances. Stable, documented styling hooks let you go further. Styling the staff panel must leave both the customer panel and the rest of the application alone.

## Resources

A **resource** belongs to a panel. It describes one kind of record, how to identify it, who can access it, and which [reads](reading-data.md) and [actions](actions.md) are available. Two panels can define different resources for the same model.

You can register the same resource more than once, even within one panel. Each registration has its own URL and settings. For example, the admin panel can list all invoices at one URL and only unpaid invoices at another. Applying or clearing a [filter](reading-data.md#filtering-boundaries) on the unpaid list can never reveal a paid invoice.

The customer panel can use the same resource to show only the [current tenant's](#tenancy) invoices. One caller's filter values and tenant choice never become another caller's defaults.

Connecting a resource to a model in the host framework should be enough to load and save records in the usual way. You can [customize how one action saves](actions.md#saving-data) or use a different persistence layer altogether.

A resource's records can come from any data source, such as another service's API, not only the host framework's models. Each source states what it supports: finding a record by its identifier, listing records, filtering, sorting, searching, pagination with or without totals, and saving. A list can only offer [selections](reading-data.md#list-selection-capabilities) its source supports, and asking for one it doesn't is a configuration error. Record access, tenancy, and [attributes](README.md#attributes) work the same for every source. A source that can't report its own changes may only support live updates by checking periodically.

The initial scope covers resources backed by persistent records. For a calculator or a report that doesn't need records of its own, you can use a custom page, form, or table directly.

### Soft deletion

Where the persistence layer supports soft deletion, a resource can offer three separately authorized actions: soft delete, restore, and permanently delete. Restoring a record makes it available again. [Record recovery](collaboration.md#record-history-and-recovery) changes values on an existing record.

By default, reads exclude soft-deleted records, including in search results and relationships. A resource can let authorized callers include deleted records or ask for just those records.

Suppose you leave an edit form open while someone deletes and restores the record. Even if every value looks the same, you must [resolve the conflict](collaboration.md#live-editing-guarantees) before saving that draft. Restoration doesn't resume pending work or make earlier proposals or approvals current. Check the target and applicable rules again before proceeding.

## Relationships

### Relationship ownership

An order form might let you edit line items and select a customer. Removing a line item can delete it. Clearing the customer field should never, by itself, delete the customer.

The distinction comes from how you configure the relationship. When you edit owned data as part of the [parent form](forms.md#relationship-aware-forms), the parent's permissions cover that work unless you add further restrictions. Selecting an independently managed record changes the association. Putting a selector on the form doesn't give the user permission to edit that record.

### Nested resources

You can also give related records a resource of their own. For example, an invoices resource nested under customers always works with a particular customer. The list includes only that customer's invoices, individual reads and actions use the same scope, and you can create an invoice for that customer.

Every interface must supply the parent context. Without it, the nested resource can't fall back to working with all invoices. Access to the customer doesn't grant access to the invoices or their actions, even if the application also edits related data through a parent form.

### Relationship management and nested resources

A relation manager or related page lets users work with related records without requiring a nested resource. Equally, a nested resource doesn't need either as its entry point.

When you use them together, the relation manager or page reuses the nested resource's parent-scoped reads and actions. It can narrow the selection further, but it can't widen access.

### Relationship actions

You decide which relationships callers can change and which actions they can take. Each action has its own permission checks and application rules. The distinction matters most when removing something: permission to remove a user from a team doesn't imply permission to delete their account.

| Action | What changes |
| --- | --- |
| Create a related record | Create the record and establish its relationship to the parent. |
| Link an existing record | Establish the relationship without creating a record. |
| Unlink a record | Remove the relationship while keeping the record. |
| Edit or delete a record | Change or delete the record itself. |

### Relationship-specific data

Someone can be a manager on one team and a contributor on another. Their role belongs to the membership. A read can include it alongside the user's details, and an action can set it when linking the user or change it later. You can offer both through any authorized interface without defining a separate resource for memberships.

---

[Back to the specification index](README.md)
