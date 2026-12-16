# Checking Neo documentation

Run `bin/check docs` from the repository root. It uses only Python 3's standard library: no dependency installation, network access, site checkout or compilation.

The check reads Markdown in `laravel-php/docs`, `laravel-rust/docs`, `laravel-go/docs` and `ui/docs`. It checks frontmatter titles and delimiters, closed code fences, `DynamicSetting` attributes, relative page links and heading anchors. It includes the implicit callback/expression links from `DynamicSetting` and rejects raw HTML alias anchors, which the site's Markdown exporter does not support. Code examples are excluded from these prose checks.

Laravel PHP sets the structure of the backend docs. Laravel Rust and Laravel Go must have the same pages, with the same titles and the same headings at the same levels, in the same order. A heading that only some implementations need, because of a real language difference, goes in `language_only_headings` in `check.py` with the implementations that have it.

The checker also flags outdated action examples in backend docs and READMEs. Import `Modal` from schemas. Put appearance settings on the trigger and dropdown settings on `Dropdown`. An action's `badge()` shortcut takes no arguments; a badge count belongs on its trigger.

Numbered paths and extensionless page links resolve to the same destination. The heading check handles ordinary ATX Markdown headings, duplicate headings, inline formatting and Unicode fragments. It reads README headings when documentation links outside its docs area. It does not render components, compile the site, export Markdown, validate arbitrary HTML, fetch external/site-root links or implement a complete Markdown parser. These are targeted source checks for the documentation conventions used here, not a guarantee of rendered-site or export correctness.

`bin/check docs` also runs small CLI fixtures demonstrating valid references and rejection of invalid components, export-incompatible aliases, missing pages, renamed implicit anchors and unclosed fences. Run those separately with `python3 bin/docs/test.py -v`.

CI includes the **Neo - Documentation** job in **ci passed**. The owning stack checks run language example validation separately; this lightweight check does not compile their examples.
