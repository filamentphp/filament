# Reading data

[Specification index](README.md) · **Status: Draft**

## Introduction

A **read** retrieves one record or a list of records. A resource may offer a default read, additional named reads, both, or neither.

Named reads select and represent the resource's records for different uses. How an interface exposes or presents them is not specified.

Representations may include relationships, calculated values, and supporting information. This does not make unrelated kinds of records additional record sets within the resource.

Named reads describe different uses of the resource's records, not independent record sources. How those records are assembled is up to the implementation. This does not limit per-action saving customization.

A record returned within a collection may have a different representation from the same record retrieved individually.

## Read identifiers

A **read identifier** identifies returned data and the context it came from, so an action can check whether the caller is relying on outdated information. Its format and storage are not specified.

Supplying a read identifier is optional by default. An action may require one as a condition of execution.

| Identifier | Execution rule |
| --- | --- |
| Current and valid | Proceed through the action's normal safeguards. |
| Stale or invalid | Reject before performing the action's effects. Never silently proceed without protection. |
| Missing | Proceed only if the action does not require an identifier. |

Each interface owns how it presents a rejection. An agent receiving a stale-context rejection must fetch updated context and reconsider its decision, rather than automatically retrying that decision with a substituted identifier.

Applications define what makes a read stale. Freshness checks do not replace execution-time authorization or application rules.

This is a limited stale-context safeguard, not a general system for tracking dependencies or collection freshness.

## Record access

**A resource defines baseline read access to its records.** All reads of those records must enforce it, regardless of interface. Named reads, interface restrictions, and caller-selected filters may narrow the returned records but must not bypass that access boundary.

The purpose of a read and the caller's filters are distinct from authorization. Omitting a record from one list does not itself determine whether the caller may retrieve it individually.

List access and individual-record access may use different implementations. Lists must support efficient access scoping at the data source, rather than requiring all records to be loaded and checked in memory. Individual-record reads may use per-record checks. Both must uphold the resource's baseline access rules.

## Field access and representation

**Where a resource's data is subject to field-level access restrictions, every read and interface must respect them.** Access to a record does not imply access to every value on it.

A representation may return less data, but must not grant access to restricted values. Hiding a UI component is a presentation choice, not field-access enforcement.

Implementations may reuse existing application policies and access rules. This guarantee does not require a dedicated field-permission system or manually declaring every model field.

## List selection capabilities

**Each list defines its supported filters, sorting, grouping, and pagination.** These capabilities may differ between lists, including lists within the same resource. Definitions may be reused where useful; a shared resource does not require identical selection capabilities.

Interfaces may infer or explicitly configure how those capabilities are exposed and remain independently customizable. All selection behavior must respect applicable record and field-access restrictions.

Pagination modes and response details are implementation-owned and may follow the host framework and data source.

## Filtering boundaries

**Search is a filtering capability, not a separate required shared mechanism.** An interface may provide general or targeted search by applying list filtering. General search may match against several configured values; targeted search may match a particular value. Filter definitions may be reused across interfaces where useful.

Filters must be able to compound their restrictions on a list while preserving resource-level access rules. The base specification does not prescribe other interactions between filters, their execution order, or a default Boolean composition rule.

An interface chooses how to present filters. A table may attach a filter to a column without making that column part of an API or agent contract. A condition-builder UI is another way to configure a filter, not a separate shared concept.

## Sorting and pagination order

**A list determines which orderings callers may request.** An ordering does not have to correspond directly to a displayed column or stored field.

A paginated list must have a default ordering and produce a consistent order for unchanged data and the same selection inputs, including when records share a requested sort value. An implementation may supply the default automatically.

Consistent ordering prevents ambiguous page boundaries when sort values match. It does not freeze results while the underlying data changes.

## List grouping

Lists may define supported groupings, such as orders grouped by status. Individual lists are not required to offer grouping.

A grouping defines which records belong together, subject to applicable record and field-access restrictions. It is a shared read capability that configured UI, API, and agent interfaces may expose.

Each interface owns how groups are presented. Collapsible sections, pagination mechanics, calculation mechanisms, and response formats remain implementation-owned.

## List summaries

**Lists may define optional shared summaries, independently of displayed table columns.** Examples include counts, totals, and averages over the resource's records.

Summaries may also apply to individual groups, such as an order count and total value for each status. These use the same summary concept rather than a separate aggregation system.

Summaries must respect applicable access restrictions and the list's filtering. Their scope must be clear, such as the entire matching list, the current page, or an individual group.

Each interface owns how summaries are presented. Calculation mechanisms and response formats belong to the implementation; no particular set of aggregate functions is required.

Reads remain distinct from actions. Retrieving data does not need to use an action's execution and outcome model.

---

Related: [Resources](panels-and-resources.md#resources) · [Bulk-action selection](actions.md#bulk-action-selection) · [Tables and widgets](schemas-and-components.md)

[Back to the specification index](README.md)
