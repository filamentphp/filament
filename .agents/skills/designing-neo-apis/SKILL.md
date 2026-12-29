---
name: designing-neo-apis
description: Builds, ports, designs and reviews Filament Neo features and public APIs in `laravel-php/`, `laravel-rust/`, `laravel-go/` and `ui/`, using Classic Filament as the baseline. Use when building a Neo feature, naming public types, settings, callbacks, wire keys or props, porting between implementations, or reviewing Neo for consistency with Classic. Not for Classic's `packages/`.
---

# Building Neo features

Classic Filament (`packages/`, with docs in `docs/` and `packages/*/docs/`) is Neo's baseline. Developers and models already know its names, capabilities and docs. Neo keeps them unless a difference is approved.

## Workflow

1. **Plan what to port from Classic.** Read the feature's Classic docs, public API and tests. List every capability a developer can configure or customize, including how `false`, `null`, callback context and timing behave. Plan to port the full inventory unless the user approves a difference.

   At planning time only, ask whether two applications using the same theme would need different values because of what they do. Keep application choices such as whether users can reorder items or how often a search hits the server. For visual details such as how long a reorder animation takes, propose a shared UI default instead of a backend setting. This is not a reason to reopen agreed scope or remove existing APIs during implementation or review.

2. **Build it in Laravel PHP.** Use Classic's names, signatures and structure. Note every place Neo would differ, and get approval for each one, as described below.
3. **Make it work in the UI.** Wire it through Inertia and `ui/`, styling new markup as [`ui/STYLE.md`](../../../ui/STYLE.md) describes for porting a Classic component, then add shared cases to `conformance/cases/`.
4. **Port it to Laravel Rust and Laravel Go.** Keep Laravel PHP's concepts, terminology and wire names, and write idiomatic calls in each language. Ask the user before adding a concept that Laravel PHP lacks.
5. **Document it in each implementation** with `writing-neo-docs`.

Establish current behaviour from merged code, tests, docs and conformance cases. The specification describes the goal; Linear and open PRs don't establish support.

## Differing from Classic

Neo may differ where Livewire, Alpine or CSP mechanics don't carry over, or where a different structure is clearly better. Ask the user before introducing a difference. Ask before you start, or as soon as you find one mid-task. Show the Classic call site, the proposed Neo call site, what the difference buys, and any limitation that could change the decision. Classic is sometimes inconsistent with itself; propose a fix the same way instead of choosing silently. A difference already in Neo isn't necessarily deliberate; when you can't tell, ask. That includes a Neo-only object that holds settings Classic puts somewhere else: list each setting where Classic has it, and propose moving it back unless the object needs it.

Examples of deliberate differences (not a complete list; don't add to it):

- Actions take their modal settings through a modal object, whose names may differ from Classic's.
- Expressions replace JavaScript strings such as `visibleJs()`, which need Alpine and break CSP.
- Forms handle state through subjects, persistence and `fillUsing()` / `submitUsing()`, and field `submitted()`, `submittedWhenHidden()` and `submittedWhenDisabled()` replace Classic's `dehydrated()`, `saved()` and `saveRelationshipsWhen*()`. A relationship layout has no opt-in of its own; each field inside it opts in.
- File upload is custom, not FilePond, so FilePond-specific options don't carry over, but the customization they allow still needs a Neo equivalent.

Neo is unreleased: change it directly, without aliases or deprecations.

A capability that can't work as it does in Classic still needs a Neo equivalent, as expressions are for the JavaScript methods. Leaving it out is a difference that needs approval.

## Translating every feature

Ship every feature with English and Arabic for all built-in text, including errors, notifications, empty states, accessible names and announcements. Reuse Classic's namespaced keys. Leave application labels and stored values alone.

- Add shared lines to `laravel-php/filament/resources/lang/{namespace}/{locale}/{group}.php`. List browser keys in `laravel-php/filament/resources/browser.php`. Run `php bin/sync-neo-translations.php` and include the generated catalogues. Keep host-only messages in that host's language files.
- Resolve defaults during the request, never when registering shared builders. Use `Localization::get($key)`, `crate::localization::get(key)` or `localization.Get(ctx, key)`. Keep Laravel's own validation messages native.
- In React, use `const t = useTranslations()` and pass `t` to helpers. Use a single `trans_choice()` line for changing counts and pass `t(key, { count })`. Don't add a setting solely to translate text.
- Before shipping, check the feature's built-in strings in both languages, including after rebases. Exercise Arabic overrides and RTL layout where relevant, including directional icons and overlays.

## Naming

- Use Classic's name for anything Classic has, including concepts, classes, methods, arguments and namespaces.
- Each language follows its own conventions, listed in PHP, Rust, Go order. PHP uses container-resolved `make()`, camelCase setters, and `get` getters or `is` / `has` / `should` / `can` for booleans. Rust uses `new()` or named constructors, bare setters and `is_` flags. Go uses `NewX()`, bare setters and `Is` flags, and reads settings privately through the base when a getter would clash.
- Keep `Schema` at the root and `schema()` singular. Group layout and content components under `Schemas` in PHP and `schemas` in Rust and Go. Group fields under `Forms` / `forms` and entries under `Infolists` / `infolists`. In Go, feature packages import `filament` for shared contracts, imports run one way, and private shared helpers live in `internal/`.
- Name callback-only configuration with `Using` / `_using`, and hooks after their events (`after_state_updated`). Wire booleans name a state (`required`) or a behaviour (`searchesServer`).

## Settings

When a Laravel PHP page or resource class defines a builder, keep the fluent setter for instances. Have the overridable `getX()` prepare a fresh builder with its defaults and return the result of `configureX()`. Document the latter as the primary definition, for example `configureContent(Schema $schema): Schema`, even when inference makes the override optional. Reserve `modifyXUsing()` for a callback that adjusts an existing definition, such as `modifyQueryUsing()` on top of `getEloquentQuery()`. Add that hook only when needed. Enforce access and tenant restrictions independently of overridable defaults.

Use the host's full authorization decision as the extension point: Laravel PHP's `Response`, Rust's `Access` or Go's `error` with `*auth.Denial`. Derive boolean checks and enforcement from that decision so callers can retain denial messages and status codes. Keep a policy failure distinct from a denial.

In Laravel Rust, wherever an API accepts a database field name, accept both a string and the model's typed column in the same argument, including in lists. For example, `Attribute::new("name")` and `Attribute::new(Project::name)` must select the same field even when its database column has a different name. Keep unrelated identifiers such as list names and form state paths distinct from database fields.

A setting without side effects gets one setter that takes a fixed value, a callback, or an expression where supported. The last call replaces the whole setting, unless the Classic method adds to earlier calls. PHP flags default to `true`, and `false` undoes them. Read [Settings and callbacks](reference/settings.md) before adding or changing settings, callbacks, expressions or injection.

## Reviewing

Before finishing, put the simplest realistic call site for the same task in Classic, Laravel PHP, Laravel Rust and Laravel Go side by side, and read them as a developer would. Each should read as cleanly as the others and like the installed Laravel Rust or Laravel Go framework's own APIs. Include this comparison in any Oracle review. Flag placeholder arguments such as `None`, long positional lists, extra nesting, boilerplate, missing shortcuts and missing capabilities, then either fix them or get approval for the difference.

Read the reference for the area you change:

- [Settings and callbacks](reference/settings.md) for setters, callbacks, expressions, injection, schema timing and vocabulary.
- [Integration and verification](reference/integration.md) for the wire contract, conformance, tests and native differences.
- [Forms and persistence](reference/forms.md) for field state, transformations, subjects or persistence.
- [Measuring Neo](reference/performance.md) for a performance audit.
