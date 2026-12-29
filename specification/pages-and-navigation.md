# Pages and navigation

[Specification index](README.md) · **Status: Draft**

## Introduction

A page determines who can visit and establishes the context for what they see. On an order's edit page, for example, the page identifies the order. The form collects changes, and the [action](actions.md) decides whether the order can still be changed.

## Standard resource pages

Filament provides four pages you can use as they are or customize:

| Page | Purpose |
| --- | --- |
| List | Browse the resource's records in a [table](tables-and-infolists.md). |
| Create | Collect input and create a record. |
| View | Show the details of one record. |
| Edit | Collect and save changes to a record. |

Pick the pages that make sense for the resource. A list of tags might be the only page you need if you can create, inspect, and rename a tag in a dialog without leaving the list.

## Panel-level custom pages

A dashboard that draws on orders, shipments, and returns can belong directly to the panel, without a resource or model of its own. Such a custom page uses the same access rules and [schemas](schemas-and-components.md#schemas) as a resource page. Permission to visit either kind of page doesn't replace the checks on its reads and actions.

## Whole-page composition and behavior

Schemas can compose the header, title, action areas, and footer as well as the main content. You can replace any of these areas without having to describe the whole page in one schema.

You can compose a form's own header and footer separately from the page around it. Moving Save from the form footer to the page header doesn't change which form it submits. On a page with two forms, saving an address still runs that form's [pending reactions](schemas-and-components.md#reactions) and validation without submitting the unfinished payment form.

Likewise, components and UI actions handle interactions such as opening a dialog or changing table filters wherever you place them.

## Panel navigation

A resource's navigation entry points to one of its pages. You can customize the entries Filament generates, add custom pages and links, and choose labels, icons, badges, order, and grouping. Grouping two entries together doesn't establish a relationship between their resources.

Hiding an entry conditionally only changes the menu. Someone with a bookmark can still try to visit the page, so the page must check access directly. Navigation has no bearing on what an API client or agent can do.

### Clusters

Use a **cluster** to give several resources and custom pages one entry in the panel and their own sub-navigation. For example, Catalogue can sit alongside Orders in the Shop navigation group. Inside Catalogue, users switch between Products, Categories, Brands, and Settings. Each member's navigation label, group, and order apply within Catalogue.

When you add a resource to a cluster, all its pages belong to that cluster. The cluster's slug prefixes its members' page URLs. For example, the Products list moves from `/admin/products` to `/admin/catalogue/products`. The resource's API and agent tools stay unchanged. Grouping or nesting entries in the panel menu alone doesn't change URLs or add sub-navigation.

The cluster's sub-navigation includes only visible entries the user can visit for the [current tenant](panels-and-resources.md#tenancy). A [nested resource](panels-and-resources.md#nested-resources) also needs a known, accessible parent. Joining a cluster never grants access or changes a resource's tenant scope.

Opening `/admin/catalogue` redirects to the first of those entries in menu order. If none remain, Filament hides the cluster and denies direct visits to its URL.

You can set the cluster's navigation label, breadcrumb, and slug independently. Filament adds the cluster once to the start of an existing default breadcrumb trail, as in “Catalogue › Products › List”. The breadcrumb links to the cluster when it has a destination. Custom and hidden trails, page titles, and headings stay unchanged.

Custom panel pages and resource lists show the cluster's sub-navigation, even on small screens. It appears at the start of the page by default. You can move it to the end, show it as tabs above the content, or hide it without changing where the cluster opens.

A page's own sub-navigation replaces the cluster's. Resource pages other than lists show only their own sub-navigation, if any. For example, users editing a product switch between Edit and History for that product. Where the panel menu shows Catalogue, it stays active on its members' pages and gives users a way back even when the breadcrumbs are hidden.

---

[Back to the specification index](README.md)
