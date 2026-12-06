# Pages and navigation

[Specification index](README.md) · **Status: Draft**

## Introduction

A **page** is an accessible UI destination with application context and a schema-based presentation. Resource pages and custom pages belong in every implementation; a dedicated page class is not required.

## Panel-level custom pages

Custom pages may belong directly to a panel without a resource or model. They can support dashboards, settings, or work spanning several resources.

These pages use the same schema composition and page-access rules as resource pages. Reads and actions used by the page retain their own access checks and application safeguards.

## Standard resource pages

Implementations must supply usable defaults for these page roles without requiring developers to rebuild their normal behavior.

| Page | Conventional purpose |
| --- | --- |
| List | Browse the resource's records through a configured table. |
| Create | Collect input and run the resource's creation behavior. |
| View | Present an individual record's details. |
| Edit | Collect changes and run the resource's update behavior. |

A resource may offer only a subset. Separate pages are not compulsory where an application instead uses actions or dialogs for creating, viewing, or editing records.

## Whole-page composition and behavior

Schemas compose the page's header, title, action areas, and footer as well as its main content. Conventional pages provide useful defaults that applications can change or replace. This does not require the whole page to be one large schema.

| Responsibility | Owner |
| --- | --- |
| UI interaction | The responsible component or UI action, such as opening a dialog, submitting a form, or changing table filters. |
| Page destination, access, and context | The page, including establishing the relevant record or application context. |
| Shared application behavior | Reads and actions, including authorized data access, application rules, and shared execution. |

Moving a control between areas of a page must not require reimplementing the behavior it invokes. For example, a save control in a form action area or page header may invoke the same submission behavior.

## Panel navigation

Navigation is part of a panel's UI. Navigation destinations are pages and custom links, not resources themselves. A resource's navigation entry targets one of its pages.

| Capability | Boundary |
| --- | --- |
| Destinations | Include resource pages, custom pages, and custom links. Applications can customize generated navigation. |
| Organization | Support configurable labels, icons, ordering, grouping, and badges. Navigation grouping does not establish resource relationships. |
| Visibility | Allow items to be conditionally shown or omitted. Hiding an item does not prevent direct access; page authorization remains separate. |
| Presentation | No required sidebar, top bar, menu layout, or registration API. Navigation does not define the capabilities available through APIs or agents. |

---

Related: [Panels and resources](panels-and-resources.md) · [Schema composition](schemas-and-components.md#schemas) · [Saving data](actions.md#saving-data)

[Back to the specification index](README.md)
