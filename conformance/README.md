# Filament conformance cases

The [related record actions](related-record-actions.json) create, edit and delete a team's reports (has-many) and members (many-to-many). Check the link separately from the saved name. Reject edits and deletes through `otherParent` and after the link is removed. Deleting a member deletes the record itself.

The [broadcast notification cases](broadcast-notifications.json) deliver one message to the same recipient in sequence. Check the signals for each step on the recipient's private channel, fetch each popup by its signal ID and check the cumulative unread count. The signals must not include message content. Another user must not be able to join or read the recipient's channel.

The [resource write cases](api-writes.json) create, rename and delete a project in order. The resource declares a required `name`, `status` and a `budget` the caller can't update. Allow only `name` and `budget` on PATCH. Use the registered edit action to trim the name, reject `Reserved` with a general error and require the last read identifier. `original` uses the create response, `current` the last saved record. Deny the edit policy for `denied`. Assert the saved response and database state, including that rejected requests leave storage unchanged.

The [linked layout cases](linked-layouts.json) submit a parent with a belongs-to section. An `initial` name means the parent already exists and links to that record. Save the submitted `name` when filled, otherwise clear the link. Check the link and the independent record's `stored` name separately. Denied child writes must roll back the parent change too.

For `omitted` cases, submit only the parent title. Use a true condition on create and a false condition on update. Neither should change the link.

The [recovery case](recovery.json) reverses an address change through a registered action. The same write changed a code tracked without values. Each host opens the preview, changes the address during review, confirms the refreshed comparison and checks that the new history entry leaves a later phone correction and the code alone.

The [action testing cases](testing-actions.json) submit an archive dialog through each host's application testing helpers. The reason selects a reported outcome and the expected notification, if any.

The [localization cases](localization.json) request the same panel in Arabic and then English. Each host checks the dashboard title, document direction and browser controls for each request.

The [presence cases](presence.json) use two signed-in sessions on one page. Ada (1) and Ben (2) each keep one tab open. Every request returns only other participants and their visible focused fields. Native HTTP tests resolve each participant's own subscription before replaying the steps.

The [agent cases](agents.json) use each host's Laravel AI SDK fake for the `answer` to each `question`. Each new prompt is exactly the question. Fake `readContext` calls for the items in `reads` and check their returned values and answer coverage. Resolve scope, source and choice keys from the page.

Start with project 1 (Atlas), then open the same conversation on project 2 (Orion). Keep the original agent and select only Atlas's name for `resume`. Retry that send at `replay.revision`, then explicitly select both names for `compare` and neither for `detach`. Revoke access to Orion after detaching it: check `list` against `revoked.items` and both `open` and `send` against `revoked.status`. Rejected requests must not prompt the agent.

For `read`, offer a read-only tool backed by the project's shared action. Start on Atlas without selecting any tools. From Orion, reject Orion's tool, then fake a call to the selected Atlas tool. Check that the action returned `read.result` exactly once even after reopening the conversation. Removing the tool must remove access to that history.

For `views`, let the SDK request `live` and `result`, then try the `invalid` calls. Check `expected` on send and reopen. Only the live view permits a `view` read. Narrow the allowed directions and change the result to a live view. Both entries must now be unavailable, without replaying the turn.

On project 1's `edit` form, check that `source.defaults` contains only the choice keys for `draft.defaults`, even if the application also preselects the password. Send both draft values with no choices, then try selecting `secret` with the `shared` question (`invalidStatus`), then select only `name`. Only the last turn offers `readContext` for `draft.shared.item`. For `suggestion`, fake the SDK tool call with `arguments` before returning the answer. Check the suggested change from `draft.name` to `arguments.value` without saving the project.

For `edit`, allow edits to `name` and start with a null value. Only the fresh response includes its choice key in `edits`. Reopening the conversation keeps the suggestion without repeating the edit. If both tools target `name` in one turn, only the proposal remains for review.

The [record attributes](attributes.json) describe an order independently of any resource. Each host lists the fields in declaration order and checks their settings, accumulated rule count, inferred nullability and enum choices.

The [attribute component cases](attribute-components.json) build fields, table columns, an infolist entry and filters from an invoice's total, status, notes and country. Each host checks the case each component keeps, its label, whether columns sort and which options filters permit. Fields are submitted over HTTP: an override replaces the label, component rules add to the attribute's rules, and a rule group applies only when its condition holds.

The [attribute access cases](attribute-access.json) edit, display, list and read two orders through components and an API built from an `OrderAttribute::Total` attribute and a plain `note`. Guests may never view the total, and only finance staff and auditors may view a disputed order's total. Auditors may view each order's total but not without an order, so the table, the API and the OpenAPI document leave it out for them while forms and the infolist show it. Only finance staff on the `admin` panel may update it; anyone else gets `Only finance can change totals.` as the field's error. Each order has a form with the total and note, and the panel has an infolist of the disputed order, a table and the resource API with OpenAPI. The table sorts by the total by default and also has a `total` filter built from the attribute that matches the note, so only the attribute's view decision can refuse it. `selectionStatus` is the API status for sorting by the total and for that filter. A submission's `null` total resends the value the page sent. `cells` holds each row's total in the table's order, or `null` when the table leaves out the cell or column. A caller who may not view the total gets the rows in key order.

The [tenancy cases](tenancy.json) use a member of North and South visiting a tenant panel by slug. Three resources for the same project model show owned projects, sponsored projects and a shared catalogue. Each host checks membership, list keys, totals and individual lookups over HTTP. A query from the page context returns the owned projects regardless of the other resources' settings.

The [tenant menu cases](tenant-menu.json) use the same memberships. The current tenant stays out of the switcher. The other tenant's link opens its home from the dashboard or its project index from a list. Search is explicitly enabled. The menu sorts settings before the switcher, hides an item, sorts help before terms and puts the POST action in its own group.

`eagerLoads` groups projects by their owning organization in ID order, but scopes projects by sponsor. The same parent organizations appear on every request. Only the shared panel loads all three projects.

`modifierMatches` lists the keys that match `id = 11 OR id = 12` on the builder passed to the resource's query modifier. Check that builder independently of the final results: Filament also restricts the outer query after the callback. For new model-backed features, exercise the same operation in both tenants and include a deliberately shared control.

The database tests in all three packages share [resource read cases](reads.json) separately from HTTP. Staff see their tenant's projects, with budgets and closed project details reserved for managers. Blocked staff cannot access the resource. `only` narrows a lookup. The default list filters by budget and status (open or closed) and sorts by name or budget. The `active` list limits the selection to name and status, defaults to name order and offers page sizes 2 and 5. The `summary` list offers sizes 10 and 2 and defaults to 2. The `open` list adds a `cost` filter mapped to budget. Customers see only names of open projects in their tenant. Invalid list requests use non-manager staff access in tenant 7.

The [schema read cases](schema-reads.json) vary the organization name and task count on pages of 2 and 100 projects. Each host checks the first row, query count, records loaded and columns fetched with each combination.

`related` searches task titles, then sorts matching projects one per page by organization name, lowest task title or open task count. The project with the lowest title also has the highest title, so reversing the sort must keep the same representative value.

Displaying 50 projects with organization names, two task fields and a task count takes four queries on each host: the pagination count, the page of projects, the organizations and the tasks. Laravel Rust also checks this budget with related searches and sorts when both relationships are in `queryable_relationships()`.

The [resource page cases](resource-pages.json) use the [tenancy fixtures](tenancy.json). On the staff panel, blocked callers can still see the catalogue but cannot open project pages or call their components. On the app panel, the same list page shows each tenant's own projects and a shared catalogue. Use the application test helpers to check the initial table's record count and order, then send `getRecords` to the methods URL returned by the page.

The `tabs` cases use the `filtered` page. Its default `recent` tab selects the `latest` list (`id > 12`), `all` uses the default list and `first-two` adds `id = 11 OR id = 12`. Check `getTabBadges` separately from the records: `recent` can show zero, while `first-two` has no badge. Switch tabs with `getRecords` sorted by `sponsor_id`.

The `defaults` cases share forms across projects and the catalogue. Projects enable error notifications and conflict protection, the quiet page turns notifications off, and the catalogue's edit page turns them back on with its own status overrides. Check which forms receive an `editBaseline` and refresh `notes` with an unsaved draft. Only protected editors can refresh.

The [standalone query table cases](query-table.json) use the same projects with no registered resource. The query selects organization 7. The table displays name and status, sorts by name by default and offers page sizes 2 and 5. The status filter matches exactly, `activeOnly` restricts the base query and `cost` accepts inclusive integer budget bounds. The `queryBuilder` filter offers text constraints on name and status, with blank and filled checks on name only. It allows three rules and two levels of groups, including the root. Each case configures the table's `mode` (counted by default), calls `getRecords` and checks the page of keys, pagination fields and any expected indicators or the error status and optional `errorField`.

The list offers `status` and `active` as groupings, with no default. `active` isn't displayed. The [grouping case](cases/tables/grouping.json) uses the orders on `enum-presentation` with a collapsible `status` group, initially collapsed. Pass the chosen direction to the records callback and order by stored status, displaying the enum label as the title.

The status column orders by status then budget. The standalone `status_then_name` query orders both fields in the requested direction, breaking ties by key. Cursor pagination excludes both sorts. The standalone `countries` provider below also accepts `region_then_name` by name.

The [list search cases](list-search.json) use that table. Global search matches name, status and the undisplayed budget. Only name is individually searchable. Each `getRecords` call checks keys and total, or a 422 with `errorField`.

The [record reordering cases](table-reordering.json) start with a fresh table restricted to parent 7. Name is searchable and sortable, the page size is two and the reorder column is `position`. Call `getRecords` with `reordering: true` and the case's arguments, check `keys`, then submit `movedKey` and the zero-based destination `toIndex` with the same arguments and returned `reorderToken` to `reorderTable`. Check positions in ID order, including the other parent, then reload the same window and check `order`. Replaying the old token must return 409.

The [data request cases](data-requests.json) POST JSON to the `_data` routes of panel `admin` and to a standalone `countries` source, using the projects from the [resource read cases](reads.json). Unless `caller` says otherwise, the caller is member 1; member 3 is blocked by the resource. Auditor 2 may never view a budget or a country's population, nor the name of a closed project, nor the region of a country in Asia. Countries offer a `population` attribute case that the fixture rows leave out. The `projects` resource limits its query to organization 7, takes values from the name, status and budget attribute cases, labels options by name, filters by status and by a `cost` form with inclusive integer budget bounds, sorts by name or budget, pages by 2 or 5 and allows the `organization` relationship. Its data source publishes the default, `active`, `assignable` (active and open), `simple` and `cursor` lists, but not `closed`, and only name, status, budget and `organization.name`. `simple` and `cursor` inherit the default list with their respective pagination modes instead of a total. `archive` enables a data source with no attribute cases, so it serves keys only. `directory` uses the same cases and title but declares name, status, an unreadable budget and an unreadable `organization.name` as its resource attributes, pages by 2 or 5 without a default sort, and publishes a `statuses` list that selects only status, so its options and labels fall back to keys. `catalog` has none. `countries` reads the fixture's countries in memory, filters by region, sorts by name and pages by 2 or 5. Cases with `response` check the exact body; `parameter` names the input a `422` rejects. An empty JSON array reads as an empty object, since Laravel PHP can't tell them apart.

The [resource API cases](api-reads.json) use the same projects over HTTP. Unless specified, the caller is a manager in tenant 7. The `office` panel exposes the record and default list. The `staff` panel also exposes `active`, limiting project reads to name and status. Both default lists map `cost` to budget. The panel rejects outsiders and the projects resource rejects blocked callers. The `directory` resource declares name and budget, a default budget sort and a page size of two. Its API allows only name, so the list falls back to primary key order. `table-only` has no read routes. `catalog` declares searchable name and status and sortable name and budget independently of its table. Each host's database tests run these requests against its API routes.

The `catalog` list offers `status_then_name`, ordering both fields in the requested direction. For non-managers, `catalog` uses simple pagination on the default list and cursor pagination on `active`, which excludes the named sort. The shared cases check the response fields and invalid cursors. Each host's native tests follow the cursors it issues in both directions.

When an API case supplies `queryBuilder`, send the group as JSON in `filter[queryBuilder]`. The `title` constraint targets name with `equals` only. The `state` constraint targets status with all four text operators. Only managers on the `office` panel can use `cost`, which targets budget with `equals` only.

In the OpenAPI cases, `queryBuilder` lists the constraint names and operators that caller can use. The attribute access cases compare the table's constraints with those of the narrower API and check the view decision on a constraint remapped from `total` to `note`.

The `staff` panel's `catalog` resource permits name, status and budget. Its table shows name and budget, sorted by descending budget, with ten rows per page. The detail route keeps those attributes. The default API list replaces budget with status, accepts only the open status filter and offers sizes 1 and 3. The `active` route selects only name and requests sizes 2 and 3, so only 2 survives the named list's explicit sizes of 2 and 5. The `summary` modifier does not publish a route.

The API cases send `Accept: application/vnd.api+json` unless `accept` overrides it. `contentType` sets the request's `Content-Type`. Matched routes return JSON:API documents with `Vary: Accept`. `json` specifies the exact document and `field` identifies the invalid query parameter in `errors[0].source.parameter`. Cases marked `unmatched` assert only the host router's status.

The [OpenAPI cases](openapi.json) request `/api/{panel}/openapi.json` on the same panels with OpenAPI enabled. Each successful case lists all documented paths, response attributes and selections for that caller. A `null` filter has no enumerated choices. Missing filters or sorts mean none are available.

The [inspection cases](inspection.json) inspect a `staff` panel without running its actions. Its `projects` resource reads name and budget, where only managers can read budget, publishes the `active` list of names over the API, publishes its record and default list through a data source that offers its `name` attribute case, and checks a read identifier. The `overview` page places the `rename` button, the built-in delete button and the projects table, which the panel also serves for embedding. `rename` is disabled for non-managers and requires an authorized caller, a read identifier and, when `name` is `x`, an `owner` of ana or ben, with a rate limit of 5 attempts a minute on the button. `archive` is retryable and API only. History tracks name, and budget without its values, and live updates observe projects. Each host checks every `facts` path, `null` meaning absent and `$any` any value, then resolves `resolved` for a manager with that form state, and lists the `changes` paths after raising the rate limit to 10 and removing `rename` from the API. Inspection runs no record queries.

The [action description cases](action-descriptions.json) enable OpenAPI on the panel of the [shared action cases](api-actions.json) and list, for each documented action route, the required `meta` members, the `meta.input` description and the `meta.result` description (`null` for none). The `rename` action describes its result as an object with a required string `name`. Each host checks every shared action request against the request description: it matches unless the case sets `described` to `false`. Each response matches the description for its status.

The [field description cases](action-field-descriptions.json) describe a `configure` action whose form uses each kind of field. `seats` is a required integer from 1 to 50, `rate` a number of at least 0, `contact` an email of up to 120 characters, `website` a URL, `code` exactly 4 required characters, and `title` required text with a default. `summary` is a required textarea of 3 to 20 characters with a default, and `remarks` an optional textarea of 2 to 5 characters when filled. `status` is a required select of open, closed and archived that disables archived through a callback. `region` takes its options from a callback, `tags` is a multiple select of design and build, `reviewers` a required multiple select of ana, ben and cy with at most 2 items, `pair` a multiple select of x, y and z with at least 2, and `layout` a select of grid and list that decides through a callback whether it's multiple, so it accepts any value. `priority` is a radio of low and high, `billable` a toggle and `notify` a required checkbox, which defaults to unchecked. `nickname` is required through a callback and `budget` is a number whose maximum comes from a callback that reads the record. `owner` is disabled, `notes` isn't submitted and `alias` is a required hidden field. Each `valid` request succeeds and matches `input`, each `invalid` one returns `422` and doesn't, and each `unrestricted` one returns `422` but matches, because its rule comes from a callback.

The [create action cases](create-action.json) register a create action on a projects resource whose form requires `name`, and place it in the header of the resource list. Each host checks the button label, dialog heading and submit labels, then submits each case in order and compares the outcome and project count. `Paused` halts in `before()` with its message, `Rollback` fails in `after()` and leaves no record, and `another` repeats the dialog without redirecting. When the resource's create policy denies the caller, opening the dialog and submitting it both return `denied`, and no project is written.

The [edit action cases](edit-action.json) open the same project before each submission, with `name` as its required field and record title. Submit the returned edit baseline. `Paused` halts before saving and `Rollback` fails after the write. Only success shows the popup. For `concurrent`, change the name after opening and check the conflict and stored value. Revoke update access or delete the project between opening and submitting, and check both submission and reopening return not found.

The [create page cases](create-page.json) add a named create page to the list and follow the header link in two tenants. Each host checks validation, halting, preserving `status` for the next draft, notifications and the return to the list. Replaying a submission must not repeat the write or its effects. Revoking create access hides the link and blocks the page, its header action and submission.

The [edit page cases](edit-page.json) open a project by its tenant and record key. Each host checks the title and list link, rejects missing, filtered and foreign projects, and rechecks update access on the page, header action and submission. A stale rename must leave the concurrent value intact. Saving with a fresh baseline updates the title, header action and notification.

The [view page case](view-page.json) opens a record from its resource table, displays only readable values, runs an action and reloads the saved details. The infolist has no form state. The fallback form is disabled and rejects submission. Revoking view permission blocks the page and later component calls.

The [record page cases](record-pages.json) add a `statement` record page, a `contact` edit page and a `details` view page to the edit page resource. The resource form has a required `name` and an `owner`, while the contact page's form has only `owner`. The `details` page displays only an `owner` entry. All three pages reject missing, filtered and foreign projects. The statement page shows `statementText`, the record name between the resource and `statementTitle` in its breadcrumbs, and an `inspect` header action returning the record name, and every page's own access check receives the record and denies a project whose name is the `locked` value, including the statement and contact pages' component calls. A denied contact save of `lockedOwner` leaves the saved owner. Generate the statement and contact URLs with the resource's page names. Submitting the `draft` on the contact page saves only the owner. A concurrent name change leaves that save alone, while a concurrent owner change is a conflict.

The [shared schema cases](shared-schema.json) build a project resource's form, create action schema and infolist from one function that takes the operation. It disables `budget` unless creating and hides `status` when viewing. Each host opens the create, edit and view pages, then the same three dialogs from the list page of a resource without those pages, and checks each field's state.

The [rich editor import cases](rich-editor.json) check how each `RichContentRenderer` converts stored HTML to safe HTML. Browser requests use the compact document format in the [editor HTTP cases](cases/rich-editor).

Shared HTTP cases keep Filament's implementations aligned with each other and with the props `ui/core/contract.ts` describes. Laravel PHP, Laravel Rust and Laravel Go discover and run every case. Native database tests in each implementation exercise actual persistence writes, authorization, ownership and rollback separately from the shared custom-save protocol fixture.

- Laravel PHP runs them in `laravel-php/filament/tests/ConformanceTest.php` (`composer --working-dir=laravel-php/filament test -- --filter=ConformanceTest`).
- Laravel Rust runs them in `laravel-rust/filament/tests/conformance.rs` (`cargo test --all-features --test conformance`).
- Laravel Go runs them in `laravel-go/filament/conformance_test.go` (`go test -run TestEveryConformanceCasePasses`).
- All three build the same fixture panel: panel `admin` with a page, `conformance`, at `/admin/conformance`, whose methods URL is `/admin/conformance`, and supporting pages for combinations, numbers, subject, persistence and field callbacks. The main page holds a text and a form keyed `form`, which fills with its last submission, then one form per area that its cases name, such as `expressions`, whose settings are expressions the server and the browser both work out. Forms whose last component is a text keyed `received` list in it the values their submit handler last received, by path and sorted, so a case can see what was submitted. Change the fixture in all three languages together.
- PHP submit callbacks receive native arrays. Its recording fixture encodes empty item records as JSON objects, preserving the distinction from an empty item list, and the typed-submit failure explicitly constructs an application input object. The package does not automatically hydrate DTOs.
- A second panel, `navigation`, has the pages `site-settings` and `billing` in a `Settings` group, `reports` with its own label, icon and sort, `audit` left out of the navigation, `overview` with its own title, heading and subheading, and `help` with an empty subheading and navigation icon, which count as unset. Its `welcome` simple page has a centered project form and no navigation item by default.
- The `navigation` panel's `join` page combines two direct forms and an ordinary form with the same field name. The three forms use the default submit action, customize it with a disabled expression or remove it. `X-Filament-Form` selects a direct form by its URL-encoded absolute key. The invitation code requires at least five characters and the handler rejects expired invitations.
- The `staff` panel enables only login. Its cases check direct form submission on a simple page, disabled routes and guest access to protected methods. The `projects` panel disables password reveal and customizes the login layout, fields, submit action and handler. Its cases check that the same route validates the form before running the custom handler. Native tests exercise session and mail flows.
- The `plugins` panel has its own `overview` page and a plugin configured with the currency `GBP`. The plugin adds a `revenue` page whose text reads that currency from the plugin on the current panel.
- The apps have no middleware that trims text or turns empty text into `null`, so cases see Filament's own handling.
- The `validation` page holds one form, `validation`, whose fields attach application rules, a validation attribute, built-in message overrides, a rules callback, a rule inside repeater items, a rule reading an item by its key and `validated(false)`, with `received` last.
- The `lazy-entries` page loads `health`, `flag` and `rank` in one request, with `0`, `false` and `null` as results. Its `editor` form loads `report` independently when the current `period` allows it.
- The `record-updates` page has a live `summary` and a `static` sibling. The `shipment` page displays a `status` from a non-model subject with an explicit key. In method arguments, `$realtimeScope` stands for the first component's `realtime.scope` from the page visit. The `live-list` page's `open` text follows the `posts` list, which `X-Hide-Posts` hides from the viewer. The `admin` panel refreshes its navigation badges from the same list, and `$navigationScope` stands for the first `panel.realtimeNavigationBadges` scope from the last Inertia GET. Native tests cover signal publication, commit timing and per-viewer badges.
- The `lock-resolution` page exercises cyclic protection and a hidden controlling value. All three implementations reject unresolved protected state with `422`, while retaining browser edits when restoring the controlling value unlocks a field.
- The `section-collapse` page exercises independent fixed, callback and expression collapse settings, default omission and replacement. Its collapsed section retains body, header and footer fields through fill, validation and submission; browser storage and interaction are covered by the shared UI tests.
- The `tables` page has a standalone `recent` table with explicit headings for the name and custom status columns, and inferred headings for `owner.name` and `tasks_count`. Only `p7` is available, with name `Oak`, status `open` and destination `/projects/p7`. It has no filters, sorting or pagination.
- On `/admin/upload-access`, the `files.documents` and `files.receipts` components accept PNG files up to 68 bytes (the size of the fixture image) for the same member, without an existing file resolver. Each accepts only its own temporary references. The `documents` link callbacks return empty and whitespace-only strings, so neither URL appears in the metadata. `receipts` allows one upload and two metadata requests per minute. Other components cover denied, hidden, disabled and ordinary fields. Native tests exercise direct uploads, application handoff and storage.

The native database tests use [shared action cases](shared-actions.json) to rename a project directly and through two modal forms with different limits. The handler trims the name and rejects a reserved name in either placement. The model returned to a direct caller stays out of the modal response.

The [reviewer-applied approval cases](reviewer-applied.json) request a price change through a registered action. Each host stores the request without changing the product and sends the popup identified by `notifications.requestId` to refresh the timeline. After a later stock edit, the reviewer approves and applies the change. Only the price changes on approval. Submitting unchanged values fails with the `unchanged` message.

The [view action case](view-action.json) opens a stale project, checks the current title and readable values in the disabled form, and rejects a forged submission. Revoking view permission prevents the dialog from opening again.

The [record dialog cases](record-dialogs.json) register a Manage page for projects, sorted by name with one per page, and leave archived projects out of the resource query. The page has no breadcrumbs. `getRecord` renders the `linked` project's row from page 1 with view and edit actions that open from a URL, and its edit dialog opens with that row as the table key. Each `unavailable` key returns no row and its dialog doesn't open. The header create action also opens from a URL. Searching for `search.query` links to the view dialog, to the edit dialog once the table has no view action, and to nothing once editing is denied.

The [delete action cases](delete-action.json) check the confirmation dialog, the current tenant's list URL and the remaining projects after each deletion.

The [relationship action cases](relationship-actions.json) page through eligible members, reject a visible member who cannot be linked, and check that an invalid selection leaves the whole batch unchanged. Unlinking a stale selection reports that the record is no longer related.

The [background action cases](accepted-actions.json) distinguish acceptance from the result reported by a native queue worker. Check the pending receipt before running the job, then check the outcome and permitted data without repeating the action. Revoking access must prevent later reads.

The [import cases](imports.json) start with product A and submit `csv` with the supplied `mapping`, `chunkSize` and `maxRows`. Update A, create C and G, skip D and fail B during validation, E after saving and F on a database constraint. Round G's formatted amount and reject the malformed numbers in H, I and J before record lookup. Check the worker's `outcome`, `counts` and saved `stock`, then compare the failed-row CSV with `failed` and check that it omits `Secret` and escapes formulas. Reject each `invalid` file before dispatch.

The [export cases](exports.json) use the applied table filter and sort across one-row pages. Order 3 is inaccessible, order 1's notes are private and order 4 has two items. Read both files back and compare the headings and rows, including duplicate labels, the displayed status and formula-like text. XLSX cells must contain text, never formulas.

The [bulk action cases](bulk-actions.json) select open projects across two-row pages by key or by exclusion. For the mixed run, project 3 leaves the filter and 9 enters it after selection. The handler denies 4, writes then reports a confirmed failure for 5 and loses an external response for 7. Continue after failure but stop on uncertainty. Check the committed writes as well as each result.

The [table selection cases](table-selection.json) use the same projects and page size. Project 3 is not selectable. The `newest` sort orders by descending ID. Each step calls `getRecords` with the last successful selection token, defaulting to the open filter. `selected` lists checked keys on the displayed page. Where `results` is present, project 9 enters the filter before the grouped archive action runs. The handler rejects projects 2 and 4 and stops on failure. `keep` retains the original keys through filtering and completion.

The [action API cases](api-actions.json) run in order against the same project. Post `meta.input` and, when specified, `meta.readIdentifier` to the named record action. `current` uses the latest read and `original` uses the first. The `rename` action requires an identifier and maps `display_name` to `name`. The `optional` action infers `name` and returns no application data. Check the stored name after each request, including rejections.

The [approval cases](approval-rounds.json) request a refund of `input` on `target` as a support user, then decide it as a manager. `revision` changes the amount and needs another round, and `otherTarget` must reject the same approval. `requestId` is the retryable attempt. Under `timeline`, each step lists the entry data each viewer sees on the record timeline, with `null` for a viewer who sees nothing. Compare only the listed fields. The action's form labels `amount` as "Refund amount" and leaves `reason` unlabelled. It exposes both to reviewers, and the reviewer explains the approval with `explanation`. The requester and reviewer have the display `names`. `awaitingApproval` is the complete API document for running the action over HTTP with an `approvalId` that is still awaiting review.

For `sharedPanels`, request in the first panel and decide in the second. Only the original panel allows the requester to run the approved action. A panel outside the set can't see or decide the request.

The [relationship select cases](relationship-select.json) use a post with one author and many tags. Both selects authorize `allowed` records. Authors start without options, search name and email and display `name (email)`. Tags query only active records in descending name order and preload pages of `limit` choices: `preload` is the first page and `preloadNextPage` the second and last. `create`, `edit` and `clear` are browser states. Save the selected tags with `pivotData`. Before editing, attach `protectedTags` with role `reader`: these links fall outside authorization or the query and must survive edits and clears unchanged. Excluded fields leave all links alone. Each `invalid` submission must fail without changing the post or its links.

For `picker`, display the same active tags in ascending name order, `limit` per page. Open with `initial`, select `choose` on `page`, then apply `search` and `columnSearches`. The review list must still match `review`. Remove the initial choice while it is off the page and confirm `confirmed`. Revoking permission must invalidate both confirmation and submission without changing the saved links.

## A case

Each file in `cases/<area>/` is one case, with steps that run in order against a fresh app:

```json
{
    "description": "What the case shows.",
    "steps": [
        {
            "request": { "method": "POST", "path": "/admin/conformance", "json": { "component": "form", "method": "submit" } },
            "response": { "status": 200, "json": { "result": null, "errors": { "name": "$any" } } }
        }
    ]
}
```

- `request` has `method` (`GET` or `POST`), `path`, optional `headers`, and a body as `json`, raw text as `body`, or `file` with `name`, declared MIME `type` and a list of `bytes` for one multipart file. Every request sends `Accept: application/json`.
- On `/admin/persistence` and `/admin/manual-edit`, `$editBaseline` stands for the edit form's opaque baseline from the last Inertia GET. Reuse it across saves to simulate separate drafts. `$comparison` is the last headline conflict's token. On `/admin/persistence`, `$detailsBaseline` tracks the details form's baseline from the same GET and any subsequent top-level `editBaseline` returned by that form. Both forms on that page edit record 7, initially titled `Original`.
- Send uploads to the page's methods URL with `X-Filament-Upload: upload` and multipart `request.fields` containing `component`, the owning `form` if applicable and JSON-encoded `state`. For lookups use `X-Filament-Upload: metadata` and JSON. In a lookup's request and expected response, `"reference": "$upload"` stands for the temporary reference from the last successful multipart upload in this case. The `/admin/file-upload` page's `files` form also accepts this placeholder in `state.cover`. Its `cover` and `photos` fields share a policy but can't exchange temporary references.
- `response` has `status` and, optionally, `json`, which the body must match: objects must have exactly the keys given unless they hold `"$etc": true`, and `"$any"` matches any value.
- A difference that was accepted on purpose puts Rust or Go's response under `"rust"` or `"go"`. PHP always checks the shared response. Add a `note` to the step saying why, and the commit or thread that decided it.
- Every successful ordinary method response must fit `MethodResponse`, successful file and metadata responses must fit `UploadFile`, and every Inertia visit's (`X-Inertia` header) `panel` and `page` props must fit `Panel` and `Page` from `contract.schema.json`.

The `designing-neo-apis` skill lists the differences between Laravel PHP, Laravel Rust and Laravel Go accepted on purpose.

Write expected values from the contract and the rules in `laravel-php/AGENTS.md`, `laravel-rust/AGENTS.md` and `laravel-go/AGENTS.md`, not from what one language returns. `bin/check laravel-php`, `bin/check laravel-rust` and `bin/check laravel-go` include their respective runners; changes to shared cases or the schema must select all three CI jobs. Conformance covers the implemented shared protocol, not specification completeness or production performance.

## Testing direct uploads in an orb

With the root npm dependencies installed, run `.agents/demo restart laravel-php laravel-rust laravel-go` to build the current demos and migrate their databases. Then run `.agents/rustfs test` or select a subset, such as `.agents/rustfs test laravel-go`. This opt-in check needs the orb's Chromium and the Linux x86-64 RustFS binary, which the script downloads and verifies on first use.

The check runs a separate loopback instance of each built demo in turn. Chromium cancels a multipart upload, retries an interrupted second part without resending the first, recovers a lost completion response and uploads a small file in a single PUT. It compares the original SHA-256 digest with the temporary preview and the browser download after saving and reloading. The normal portals keep using local storage.

`.agents/rustfs start` starts just the private bucket. Use `.agents/rustfs exec <command>` to give one command the matching S3 settings, TLS certificate and `FILAMENT_DEMO_S3=true`. RustFS listens on port 19000 and allows browser PUTs and GETs from the test origin on port 19001. `.agents/rustfs stop` stops the service and leaves its data under `~/.local/share/filament-rustfs` for reuse. Use test files only.

## The contract's JSON Schema

`contract.schema.json` is generated from `ui/core/contract.ts`, the one source of the props' types. After changing the contract, run `npm install` once and then `npm run schema` here, and commit the result; CI fails when it's stale (`npm run schema:check`).

## Running the Teams browser integration

This suite visits `/admin/teams` without mocking HTTP. CI runs it against each affected SQLite demo separately from `bin/check`. To test a running demo, install the root npm dependencies and run `npx playwright install chromium` once. Pass `PHP`, `Rust` or `Go` and the demo URL:

```bash
node conformance/browser/teams.mjs PHP "$DEMO_URL"
```

To check all three, pass their URLs in Laravel PHP, Laravel Rust and Laravel Go order. In an orb with all three demos running via `.agents/demo`, use Bash:

```bash
node conformance/browser/teams.mjs $(jq -r '.links[0].url' .amp/portals/laravel-{php,rust,go}-demo.json)
```

Each test signs in as the seeded demo administrator in a fresh browser context. It retries a rejected nested name edit, confirms add, insert, move up, move down, duplicate and remove, then saves and reloads the ordered members and their roles. A second session for the same administrator checks that team changes stay in the first session. No existing browser session is used or reset.
