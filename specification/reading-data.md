# Reading data

[Specification index](README.md) · **Status: Draft**

## Introduction

A **read** retrieves one record or a list of records. A resource can offer a default read, named reads for particular purposes, both, or neither. Retrieving data does not require an [action](actions.md) or its execution and outcome rules.

For example, an orders resource might offer a default list of recent orders and a named list of orders ready to ship. A list might show each order's number, customer name, and calculated total, while an individual read also includes line items and delivery details.

Including a customer's name doesn't turn the orders resource into a second way to list customers. How you assemble and present those orders is independent of how an action [saves them](actions.md#saving-data).

## Record access

A resource sets the baseline for who can read its records. Every read in every interface must enforce it. Named reads, interface restrictions, and caller filters can narrow the results, never bypass that baseline.

An order missing from the shipping list might simply be awaiting payment. Its absence does not tell you whether the caller can retrieve it individually.

Lists must support restricting access at the data source so the application need not load every record to check it in memory. Individual reads can check access one record at a time.

## Field access and representation

Access to a record does not imply access to every value on it. For example, a warehouse employee might need a shipping address but have no access to the customer's billing details. Every read and interface must enforce applicable field restrictions. A representation can omit additional values, but hiding a UI component does not protect data already sent to the caller.

Implementations can reuse existing policies and access rules. They need not introduce a separate field-permission system or require developers to declare every model field. When a field's restrictions belong with its other shared facts, you can declare them on its [attribute](README.md#attributes). Those restrictions apply only where the attribute is used, so a restriction every interface must enforce also belongs in the record's access rules.

## List selection capabilities

Each list defines the filters, sorting, grouping, and pagination it supports. Two lists on the same resource can reuse definitions without offering the same choices. All selection behavior must respect record and field access.

You can choose what to offer in each interface independently, starting from [inferred defaults](README.md#definition-reuse-and-inference) or configuring it explicitly.

## Filtering boundaries

Searching a list filters that list. A general search might match an order number or customer name, while a targeted search matches only the order number. Both can use ordinary filters. [Panel-wide search](panels-and-resources.md#panel-wide-search) looks across participating resources instead.

Filters must work together to narrow results. For example, a caller can limit the shipping list to orders for one carrier placed this week. The specification leaves filter order, default Boolean logic, and other interactions open.

A filter states which records it selects, and the data source applies it. With the host framework's models, a filter can adjust the query directly. A [source of another kind](panels-and-resources.md#resources) receives a description of the selection to apply in its own way.

Interfaces can share filter definitions without sharing controls. A table can attach a filter to a column without making the column part of an API or agent contract. A condition builder is another way to configure a filter.

## Sorting and pagination order

Each list decides which orderings callers can request. An ordering need not correspond to a displayed column or a stored field.

Every paginated list needs a default order, which the implementation can supply automatically. With unchanged data and the same selection inputs, the order must be consistent even when sort values tie. For example, if several orders share a date, sorting those orders by number can keep them from shifting between pages. This guarantee does not freeze results when the data changes.

## List grouping

A list can group orders by status. The UI, API, and agent interfaces can all use the same definition of which orders belong together, even if only the table shows them in collapsible sections.

## List summaries

A list can define summaries for use across interfaces, independently of displayed columns. A count, total, or average can cover the entire matching list, the current page, or one group. For example, a list can show the average value of all matching orders and use the same calculation for each status.

Each summary must respect access restrictions and the list's filters. However you present a total, make it clear which records it covers.

## Read identifiers

A **read identifier** identifies the returned data and its context so an action can check whether the caller is relying on outdated information. For example, an application might consider an order read stale if the amount due has changed since the caller saw it.

Applications define what makes a read stale. Supplying an identifier is optional by default, but an action can require one.

| Identifier | What the action must do |
| --- | --- |
| Current and valid | Proceed with normal authorization and application checks. |
| Stale or invalid | Reject before performing any effects, even if the identifier was optional. |
| Missing | Proceed with normal checks only if the action does not require an identifier. |

Each interface decides how to present a rejection. After a stale-context rejection, an agent must fetch the updated context and reconsider its decision, not automatically retry with a new identifier.

Implementations choose how to represent and store identifiers. This safeguard does not require tracking every dependency or keeping whole collections up to date.

---

Related: [Resources](panels-and-resources.md#resources) · [Bulk-action selection](actions.md#bulk-action-selection) · [Tables](tables-and-infolists.md#tables) · [Widgets](widgets.md)

[Back to the specification index](README.md)
