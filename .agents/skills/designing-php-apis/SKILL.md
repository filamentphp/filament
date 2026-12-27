---
name: designing-php-apis
description: Designs and audits consistent Filament PHP public APIs and compatibility-preserving deprecations. Use when adding or renaming public or protected PHP APIs, named arguments, documented frontend contracts, or upgrade migrations.
---

# Designing Filament APIs

Choose names from the closest existing API with the same meaning, and preserve the contracts that developers already use.

## Establishing the vocabulary

Before proposing a name, inspect its implementation, callers, documentation, parallel components and existing deprecations. Search `packages/*/src` and the shipped `packages/*/.stubs.php` IDE declarations. Testing macros expose parameters on their returned closures; the outer method signature alone does not describe the public API.

Compare equivalent behavior across forms, tables, infolists, schemas and actions. A matching word is not enough: `record`, `model`, `state`, `data`, `schema`, `form`, `query` and `relationship` describe different contracts.

Use these established conventions:

| Surface               | Convention                                                                                                                             | Important boundary                                                                                                                                                                                                    |
| --------------------- | -------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Value configuration   | `icon($icon)`, `$icon`, `getIcon()`                                                                                                    | Keep the same noun across setter, storage and getter unless the getter intentionally returns a transformed value.                                                                                                     |
| Boolean configuration | `disabled($condition = true)`, `$isDisabled`, `isDisabled()`                                                                           | Prefer a positive, reversible configuration API over `enable*`, `disable*` or `without*` aliases. Actual commands may still use verbs.                                                                                |
| Boolean meaning       | `is*` for state, `has*` for possession, `can*` for capability, `should*` for policy                                                    | Pick the grammar that describes the value; do not mechanically convert every predicate to `is*`.                                                                                                                      |
| Conditional values    | `Closure` plus `evaluate()` where the owning API supports it                                                                           | Preserve null/unset/inherited semantics. Nullable setters can undo nullable configuration.                                                                                                                            |
| Named callbacks       | Follow equivalent `*Using`, `modify*Using`, `mutate*Using`, `before*` and `after*` APIs                                                | Distinguish resolving a value, transforming a supplied object, mutating data and lifecycle callbacks.                                                                                                                 |
| Reusable concerns     | `Has*` for properties and `Can*` for capabilities                                                                                      | `InteractsWith*` expresses integration. Traits and interfaces need not share a prefix just because they are related.                                                                                                  |
| Composition           | `schema` / `component` for generic schema infrastructure                                                                               | `form` remains correct for an actual input form, validation, HTML form wrapper or domain-specific form method.                                                                                                        |
| Actions               | Name the location or role when ambiguous: `recordActions`, `toolbarActions`, `modalFooterActions`                                      | An action is not merely its button rendering; avoid reintroducing old `*ButtonLabel` names for configurable actions.                                                                                                  |
| Text                  | `label`, `title`, `heading`, `description`, `body`, `placeholder` according to the actual role                                         | Notification titles replaced old notification-message APIs; that does not make every message a title.                                                                                                                 |
| Cardinality           | Singular for one item, plural for a collection                                                                                         | Use the semantic result, not merely an array type: one configuration can itself be an array.                                                                                                                          |
| Identifiers           | Descriptive parameter/property names; established `id`, `url`, `html`, `js` terminology                                                | Do not invent abbreviations, or expand well-established abbreviations in one API while peers retain them.                                                                                                             |
| Classes and values    | PascalCase classes/traits/interfaces/enum cases; uppercase hook/alias constants; camelCase methods/properties; snake_case free helpers | Color palette constants use PascalCase, as do enum compatibility aliases. Preserve these established families rather than enforcing one casing on every constant. Backed values are a separate compatibility surface. |

Keep Laravel, Livewire, PHP magic-method, package interface and third-party callback names when those systems define the contract. Physical `left`/`right` alignment is not synonymous with logical `start`/`end` in RTL. Do not rename distinct behavior merely to make spellings match.

### Maintainer-selected naming policies

Apply these policies to new APIs and planned migrations, not as permission to break existing supported APIs:

- Use domain meaning rather than the shared `Schema` implementation type. Keep `Form` for form-specific APIs, including action filling and lifecycle hooks, Select option forms, import/export options, query-builder operator forms, and preserving form data when creating another record. A form schema may include sections, text or actions. Keep `Schema` for genuinely generic schema infrastructure and existing released APIs such as MFA challenge components.
- Include `Interval` in a polling setter name when its interval argument is required; omit it when the interval is optional. Nullable does not mean optional: an argument without a default is required.
- Name fluent configuration setters for what they configure: `activeWhen()` rather than the predicate-shaped `isActiveWhen()`, and `guesses()` for import-column candidate names. Preserve the distinction between configuration presence and evaluated state.
- Use unabbreviated PHP configuration parameters (`$configuration`) and `Integer` in descriptive names. Keep language types such as `int` and persisted/JavaScript payload keys unchanged.
- Use `RollBack` consistently within transaction-control method, property and parameter names. Case-only methods cannot coexist as aliases; coordinate parameter/property changes in a major release.
- Use `cached…` for scalar memoized properties. Keep map-like cache-store names such as `$methodCache`; preserve cache invalidation and null/uninitialized sentinels.
- Prefer `Count` for item-limit traits and `LazyLoaded` for table-loading API families. A trait name should describe the same capability as its fluent API without conflating distinct owners.
- Name operations for their actual result: `saveEmailAuthentication($condition)` persists a requested state rather than toggling it; `recordAttributesToArray()` preserves serialization/casting rather than returning raw Eloquent attributes.
- Keep meaningful conveniences and established vocabulary: `Color::hex()` / `rgb()` and Resource `getRelations()` remain intentional. Removing the `reactive()` synonym in favor of `live()` is a specific migration decision, not a rule to deprecate every convenience wrapper; `debounce()` is outside it.
- Prefer `$search` for search text and `$query` for a Builder in new callback guidance. Preserve all existing named-injection aliases, meanings and lookup precedence; this policy does not schedule their removal in v6.
- Prefer the package-plural `schemas::` icon namespace for its planned canonical spellings. Existing literal keys still require explicit compatibility and precedence handling; a naming decision alone does not authorize removal of old keys.

## Planning a deprecation

Record the old symbol, its replacement, evidence from equivalent APIs, every affected declaration, the release boundary and the compatibility strategy. Separate recommendations from preferences that need a maintainer's decision. An existing `@deprecated` is already a migration, not a new rename candidate.

### Choosing the compatibility boundary

- Do compatible cleanup on the current development branch, not a maintenance branch. Move implementation ownership to the canonical API now, so a later major only removes wrappers.
- Classify the class by intended use, not PHP visibility. For externally configured components such as `TextInput`, internal property names and types may change in a supported major; preserve documented overrides, supported calls, inputs, outputs and named arguments, forwarding deprecated entry points to canonical methods. For classes designed to be extended, preserve supported subclass property configuration, method signatures, virtual dispatch and `parent::` calls.
- Establish a contract from documentation, framework dispatch and established usage. Being public, protected or overridable doesn't make something supported, and absence from the docs doesn't make it unsupported.
- Classify shared traits by their consumers. Moving implementation to a canonical trait must not change behavior or drop a supported override hook.

### Making additive changes in supported majors

- Keep the old entry point with its argument names and defaults, add the new one, and mark the old one in a multi-line docblock, with the annotation on its own line:

  ```php
  /**
   * @deprecated Use `replacement()` instead.
   */
  ```

- Ordinary setters, getters and configuration APIs forward old to new: the canonical method owns the implementation.
- A renamed trait: the canonical trait owns the implementation and the deprecated trait uses it. Update internal consumers to the canonical trait.
- A supported subclass extension hook may forward new to old, so existing overrides keep working: the new method calls the old virtual method, and the framework calls the new one. Trace getter pipelines, recursive dispatch and `parent::` calls so old and new overrides both work. This exception doesn't apply to ordinary APIs.
- Never create reciprocal wrappers. Keep one authoritative backing state; two independent properties are not aliases. Where supported subclass properties need legacy precedence, distinguish unset from `false` and meaningful `null`.
- Before renaming a class, check traits, interfaces, subclass relationships, container bindings, attributes and serialization. A subclass shim and `class_alias()` behave differently.
- Keep enum backed values, render-hook strings, event names and payload keys stable when adding a PHP symbol. Keep security attributes and frontend callability on compatibility endpoints.
- Keep required `@deprecated` annotations in source and IDE stubs, pointing to the current canonical API, never another deprecated alias. Keep docs on the canonical API. Don't document deprecated methods or aliases unless the feature can't be used without them, and don't add migration notes just because something was deprecated.

### Changes that need a major version

- Renaming a PHP parameter, since named arguments are public API. Check overriding declarations, interfaces, factories, returned testing closures, docs and stubs together.
- Removing a named closure-injection key. A minor can add an alias, with a defined policy for conflicting keys.
- Removing supported property configuration, changing interface requirements, incompatible class identity changes, event or payload changes, CSS hook removals and serialized-value changes. Schedule these separately from adding replacement names. Internal component property cleanup doesn't automatically need a major.
- Case-only method renames, which can't have two declared aliases. Check reflection, generated frontend calls and case-sensitive consumers first.

Don't remove `@deprecated` members mechanically: some still hold state or implement a fallback, and some are already removed on the target branch. Scope automated upgrade rules by receiver type, and explain the manual boundaries for dynamic method names, string references, named arguments, subclasses and custom dispatch.

### Gating removals on reliable upgrades

- Deprecation doesn't mandate removal. Establish an upgrade path before deprecating, and before removing, prove that Rector upgrades normal usage reliably, including fluent chains, closures, stored or computed components, global configuration and documented overrides. Otherwise improve the automation or keep the API.
- Preserve behavior, not only symbols: keeping a trait name while deleting its registration, configuration or dispatch is still a breaking removal. Judge compatibility by practical supported usage, not incidental internals such as when a captured object is destroyed.
- Prefer verbose generated code that preserves semantics over manual steps. Check evaluation order and count, laziness, closure captures and binding, nullsafe short-circuiting, coercion, fluent return identity and side effects.
- When migrating a disabled condition to an enabled one, evaluate the original through the component's `evaluate()` and negate the result at the same time as before. Never negate a `Closure` object, and keep meaningful `false` / `null` distinctions. Preserve the original owner capture where legacy code captured it, and use the injected current owner where that matched the old contract.
- Removing an ineffective setter must not activate its configuration elsewhere or invoke a `Closure` it only stored. Leave genuinely overridden methods and unrelated receiver types alone.
- For changed defaults or limits, document a service-provider opt-back using `configureUsing()` or the owning API's equivalent. Run the recipe and keep any security and resource-risk warnings.
- Prove migrations by comparing legacy and migrated public behavior, with fresh-process reruns, reintroduction checks and idempotence, including inherited and trait-defined hooks. A clean dry run or a stable second run isn't coverage.
- When policy changes, reconcile APIs already removed against this gate, recording a repair, retain or restore outcome per family. Don't expand a cleanup into removing every deprecated API.

## Reviewing documented frontend names

Start with the developer docs and trace each contract to its registration and implementation: JS globals and exports, Alpine registrations, exposed Livewire, schema and column methods, events and payloads, Blade props and slots, CSS hooks and custom properties, asset IDs and documented file entry points. Private minified internals are out of scope. Check supported custom views and themes before removing selectors or renaming published assets.

## Proving coverage

For a project-wide sweep, build a PHP AST inventory of the scoped declarations and keep a per-file ledger (`path`, `sha256`, `status: reviewed`, `notes`, findings), validated for complete coverage, matching hashes and no duplicates. A signature search isn't a whole-file review. Pin the source revisions, review v5-only additions apart from shared v4 APIs, compare existing v6 removals, and run an independent omission scan and a skeptical review of proposed renames, recording rejected findings.

Load `testing-php` before verification. Check old and new calls, named arguments, supported overrides, property precedence and framework dispatch, and exercise the real integration for frontend changes. Follow the existing test-retention rules instead of adding a test per alias. An audit doesn't authorize implementation, pushing or releases.
