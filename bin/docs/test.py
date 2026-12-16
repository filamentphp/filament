"""Exercise the lightweight checker through its CLI."""

import pathlib
import subprocess
import sys
import tempfile
import unittest

sys.dont_write_bytecode = True
from examples import named_example, repository


class DocumentationCheckTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.root = pathlib.Path(self.directory.name)
        self.write("ui/docs/04-forms/01-overview.md", "## Field callbacks\n")
        self.page = "laravel-php/docs/04-forms/01-overview.md"
        self.source = """## Field callbacks

<DynamicSetting language="php" methods="label()" expressions="browser" />

## Café and `code()`

## Café and `code()`

[Duplicate heading](#caf%C3%A9-and-code-1)
[Another area](../../../laravel-rust/docs/04-forms/01-overview.md#field-callbacks)

```html
<DynamicSetting invalid="example-only" />
[Example only](missing)
<a id="example-only"></a>
```
"""
        for language in ("php", "rust", "go"):
            source = self.source.replace('language="php"', f'language="{language}"')
            self.write(f"laravel-{language}/docs/04-forms/01-overview.md", source)
            self.write(f"laravel-{language}/docs/03-schemas/02-expressions.md", "## Introduction\n")

    def write(self, path, content):
        destination = self.root / path
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_text("---\ntitle: Forms\n---\n\n" + content)

    def check(self, expected_status, diagnostic=""):
        result = subprocess.run(
            [sys.executable, str(repository / "bin/docs/check.py"), str(self.root)],
            capture_output=True,
            text=True,
        )
        self.assertEqual(result.returncode, expected_status, result.stdout + result.stderr)
        self.assertIn(diagnostic, result.stderr)

    def test_valid_components_and_heading_references(self):
        self.check(0)

    def test_invalid_component_is_rejected(self):
        self.write(self.page, self.source.replace('expressions="browser"', 'expressions="invalid"'))
        self.check(1, "invalid DynamicSetting")

    def test_component_language_must_match_the_guide(self):
        self.write("laravel-go/docs/04-forms/01-overview.md", self.source)
        self.check(1, 'DynamicSetting requires language="go"')

    def test_export_incompatible_alias_is_rejected(self):
        self.write(self.page, self.source + '\n<a id="legacy-anchor"></a>\n')
        self.check(1, "raw HTML alias anchor")

    def test_implicit_component_reference_requires_heading(self):
        self.write(self.page, self.source.replace("## Field callbacks", "## Renamed callbacks"))
        self.check(1, "../forms/overview#field-callbacks -> missing heading anchor")

    def test_missing_page_is_rejected(self):
        self.write(self.page, self.source + "\n[Missing](missing-page#introduction)\n")
        self.check(1, "missing page laravel-php/docs/forms/missing-page")

    def test_unclosed_fence_is_rejected(self):
        self.write(self.page, self.source + "\n```php\n")
        self.check(1, "unclosed code fence")

    def test_page_missing_from_an_implementation_is_rejected(self):
        (self.root / "laravel-go/docs/03-schemas/02-expressions.md").unlink()
        self.check(1, "laravel-go/docs/03-schemas/02-expressions.md: missing page that laravel-php, laravel-rust has")

    def test_language_specific_titles_and_sections_are_allowed(self):
        (self.root / "laravel-go/docs/03-schemas/02-expressions.md").write_text(
            "---\ntitle: Formulas\n---\n\n## Go expressions\n\n### Introduction\n"
        )
        self.check(0)

    def test_missing_frontmatter_title_is_rejected(self):
        (self.root / self.page).write_text("---\ntitle: \nother: value\n---\n\n" + self.source)
        self.check(1, "missing frontmatter title")

    def test_example_dependencies_use_unique_declarations_not_fence_positions(self):
        page = self.root / "guide.md"
        snippet = "```go\npackage settings\n```\n"
        page.write_text("```go\npackage unrelated\n```\n" + snippet)
        self.assertEqual(named_example(page, "go", "package settings").line, 5)
        page.write_text(snippet * 2)
        with self.assertRaisesRegex(SystemExit, r"guide.md:2, .*guide.md:5"):
            named_example(page, "go", "package settings")


unittest.main()
