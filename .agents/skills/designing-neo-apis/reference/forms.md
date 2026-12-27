# Forms and persistence

## Following a value

- `fillUsing()` and `submitUsing()` on a form load data and handle submission. On a field they transform one value. Keep application callbacks separate from custom fields' representation conversions.
- Transform loaded values and defaults, including newly introduced defaults, before converting to the browser representation. Never reapply fill callbacks to browser edits, hook or method writes, or old hook values. Don't convert a default already in browser representation twice.
- Fill in schema order: earlier siblings expose transformed values, later siblings expose raw loaded values or absence. A repeater's fill callback sees its raw list or object before item keys are assigned. Fill descendants from the transformed items. Preserve record identity and item limits without resurrecting removed children.
- Restore protected parents before descendants and discard obsolete browser children. Fill defaults for new children. Distinguish explicit `null` from absence. Cache transformed defaults separately for browser input and each restoration phase; recompute protected defaults after hooks and methods.
- Data-only components may share state paths. Determine visibility and submission by component ancestry, including rows rebuilt by trusted transforms. PHP uses native Laravel validation and submits arrays without automatic DTO hydration. Rust and Go keep native rules and typed inputs.

## Binding a subject and writing records

- A subject is a type and optional object, including DTOs, services, pages and requests. Reserve model and record for ORM context. Binding alone never loads or writes attributes. `replaceSubject()` changes request-local context only. An edit resolver returning no record must fail rather than create one.
- `ModelPersistence` opts a form into native ORM loading and writing. PHP `subject()` accepts fixed or dynamic classes and objects, and explicit `null` clears context. Persistence consumes that context and requires Eloquent even with `saveUsing()`. Rust and Go retain typed configuration.
- Infer attributes from fields. Use native column descriptors in Rust (`TextInput::new(Post::title)`) and attribute names in PHP and Go. Use `attribute()` only to override inference and `submitted(false)` to exclude writes.
- Configure relationships on their owning components. PHP infers declared Eloquent relationships; Rust and Go use native descriptors. Ordinary owned relationships need no second persistence object. Require distinct relationship paths within each persistence scope; check the complete resolved tree before filtering fields or writing.
- Root read permission covers related reads. Root create/update permission gates the whole write tree, including related deletion and custom saves. Optional child persistence can restrict or customize writes. Never invoke the root's typed authorizer on a child, bypass root denial or discover policies automatically.
- Write using the schema resolved for validation, before dropping helpers or transforming submitted values. Preserve root state and original item containers across related scopes. An omitted row has no browser state: reconstruct deletion schemas from stored attributes and defaults. Document the limit on transient helper values rather than silently skipping owned descendants.
