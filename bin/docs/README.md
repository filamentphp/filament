# Checking Neo documentation

Run `bin/check docs` from the repository root. It uses only Python 3's standard library: no dependency installation, network access, site checkout or compilation.

The check reads Markdown in `laravel-php/docs`, `laravel-rust/docs`, `laravel-go/docs` and `ui/docs`. It checks frontmatter titles and delimiters, closed code fences, `DynamicSetting` attributes, relative page links and heading anchors. It includes the implicit callback/expression links from `DynamicSetting` and rejects raw HTML alias anchors, which the site's Markdown exporter does not support. Code examples are excluded from these prose checks.

The backends must have the same page paths. Titles, headings and section order may differ. When renaming a heading, update links to it, including links from other implementations.

Numbered paths and extensionless page links resolve to the same destination. The heading check handles ordinary ATX Markdown headings, duplicate headings, inline formatting and Unicode fragments. It reads README headings when documentation links outside its docs area. It does not render components, compile the site, export Markdown, validate arbitrary HTML, fetch external/site-root links or implement a complete Markdown parser. These are targeted source checks for the documentation conventions used here, not a guarantee of rendered-site or export correctness.

`bin/check docs` also runs small CLI fixtures demonstrating valid references and rejection of invalid components, export-incompatible aliases, missing pages, renamed implicit anchors and unclosed fences. Run those separately with `python3 bin/docs/test.py -v`.

## Checking examples

Run `bin/check <stack> --examples-only` with `laravel-php`, `laravel-rust`, `laravel-go` or `ui`. Add `--install` to install dependencies. The full stack checks also run the example checkers.

To check individual files after setup, pass one or more paths. Omit paths to discover guides, READMEs and source examples.

```bash
python3 bin/docs/check-php-examples.py laravel-php/docs/04-forms/01-overview.md
python3 bin/docs/check-rust-examples.py laravel-rust/docs/04-forms/01-overview.md
python3 bin/docs/check-go-examples.py laravel-go/docs/04-forms/01-overview.md
python3 bin/docs/check-typescript-examples.py ui/docs/04-custom-fields.md
```

- PHP lints, constructs examples in Testbench and runs PHPStan using `laravel-php/filament`'s Composer installation. Only run it on trusted examples.
- Rust runs `cargo check` on guides and READMEs. The full stack's Cargo tests cover source rustdoc separately.
- Go builds and vets examples and checks template fragments against the Vite HTTP test.
- TypeScript checks TS/TSX and parses JSON across all four areas using dependencies from `ui` and the test app in `ui/tests/app`.

Use top-level fenced examples. For fragments that depend on another example, `named_example()` selects a unique declaration on a specific page, such as `package settings` in the Go quickstart. This also loads the dependency when checking a single file. Update the selector if the declaration or path changes. Application-only supporting code lives in `fixtures/`.

The checkers use temporary workspaces and report the source path and first code line for generated files mentioned in diagnostics. Compiler line numbers refer to the generated code, which may include imports, wrappers or other declarations. Check behavioural claims against implementation tests separately.
