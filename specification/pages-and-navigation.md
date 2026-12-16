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

---

[Back to the specification index](README.md)
