"""Exercise the lightweight checker through its CLI."""

import pathlib
import subprocess
import tempfile
import unittest

repository = pathlib.Path(__file__).resolve().parents[2]
scratch = repository / ".amp/in/orb-backup/neo-docs"
scratch.mkdir(parents=True, exist_ok=True)


class DocumentationCheckTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory(dir=scratch)
        self.addCleanup(self.directory.cleanup)
        self.root = pathlib.Path(self.directory.name)
        for area in ("laravel-php", "laravel-rust", "laravel-go", "ui"):
            self.write(f"{area}/docs/04-forms/01-overview.md", "## Field callbacks\n")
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
        for area in ("laravel-php", "laravel-rust", "laravel-go"):
            self.write(f"{area}/docs/04-forms/01-overview.md", self.source)
            self.write(f"{area}/docs/03-schemas/02-expressions.md", "## Introduction\n")

    def write(self, path, content):
        destination = self.root / path
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_text("---\ntitle: Forms\n---\n\n" + content)

    def check(self, expected_status, diagnostic=""):
        result = subprocess.run(
            ["python3", str(repository / "bin/docs/check.py"), str(self.root)],
            capture_output=True,
            text=True,
        )
        self.assertEqual(result.returncode, expected_status, result.stdout + result.stderr)
        self.assertIn(diagnostic, result.stderr)

    def test_valid_components_and_heading_references(self):
        self.check(0)

    def test_action_settings_belong_to_their_trigger_or_dropdown(self):
        for example, owner in (
            ("Action::make('save')->label(__('Save'))->tooltip('Save')", "trigger"),
            ('Action::new("save").trigger(Button::new()).icon_size(size)', "trigger"),
            ('actions.NewAction("save").\n\tBadge(3)', "trigger"),
            ('ActionGroup::new("more").actions([Action::new("save").outlined(true)])', "trigger"),
            ("$action->badgeColor('success')", "trigger"),
            ("ActionGroup::make('more')->dropdownWidth('sm')", "dropdown"),
            ('actions.NewActionGroup("more").Placement("top")', "dropdown"),
        ):
            with self.subTest(example=example):
                self.write(self.page, self.source + f"\n```php\n{example}\n```\n")
                self.check(1, f"on the {owner}")

    def test_action_shortcuts_and_nested_settings_are_allowed(self):
        self.write(self.page, self.source + """
```php
use Filament\\Schemas\\Components\\Modal;
Action::make('save')->badge()->icon('check')->color('success');
ActionGroup::make('more')
    ->trigger(Button::make()->tooltip('More')->badge(3))
    ->dropdown(Dropdown::make()->width('sm'));
TextEntry::make('status')->badge()->size('sm');
```
```rust
use filament::{actions::Action, schemas::Modal};
Action::new("save").badge()
```
```go
actions.NewAction("save").Badge().Modal(schemas.NewModal())
```
""")
        self.check(0)

    def test_modal_from_actions_is_rejected(self):
        for example in (r"use Filament\Actions\Modal;", "use filament::actions::{Action, Modal};", "actions.NewModal()", "*actions.Modal"):
            with self.subTest(example=example):
                self.write(self.page, self.source + f"\n`{example}`\n")
                self.check(1, "import `Modal` from schemas")

    def test_invalid_component_is_rejected(self):
        self.write(self.page, self.source.replace('expressions="browser"', 'expressions="invalid"'))
        self.check(1, "invalid DynamicSetting")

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

    def test_heading_that_differs_from_laravel_php_is_rejected(self):
        self.write("laravel-rust/docs/03-schemas/02-expressions.md", "### Introduction\n")
        self.check(1, "laravel-rust/docs/03-schemas/02-expressions.md: heading not in laravel-php: ### Introduction")

    def test_title_that_differs_from_laravel_php_is_rejected(self):
        (self.root / "laravel-go/docs/03-schemas/02-expressions.md").write_text("---\ntitle: Formulas\n---\n\n## Introduction\n")
        self.check(1, "laravel-go/docs/03-schemas/02-expressions.md: heading not in laravel-php: title: Formulas")

    def test_removed_live_api_is_rejected(self):
        self.write("laravel-go/docs/03-schemas/02-expressions.md", "## Introduction\n\n```go\nforms.NewTextInput(\"title\").Live(forms.Live{OnBlur: true})\n```\n")
        self.write("laravel-rust/docs/03-schemas/02-expressions.md", "## Introduction\n\n```rust\nTextInput::new(\"title\").live_on_blur()\n```\n")
        self.check(1, "laravel-go/docs/03-schemas/02-expressions.md:8: `Live` was removed")
        self.check(1, "laravel-rust/docs/03-schemas/02-expressions.md:8: `live_on_blur()` and `LiveOnBlur()` take a value")

    def test_current_live_api_is_accepted(self):
        self.write("laravel-go/docs/03-schemas/02-expressions.md", "## Introduction\n\n`LiveOnBlur()` takes a value, so `LiveOnBlur(true).Live(true)` restores the default.\n")
        self.write("laravel-rust/docs/03-schemas/02-expressions.md", "## Introduction\n\n```rust\nuse filament::forms::TextInput;\n\nTextInput::new(\"title\").live_on_blur(true)\n```\n")
        self.check(0)

    def test_placeholder_setter_argument_is_rejected(self):
        self.write("laravel-rust/docs/03-schemas/02-expressions.md", "## Introduction\n\n```rust\nTextEntry::new(\"title\")\n    .limit(None)\n```\n")
        self.write("laravel-go/docs/03-schemas/02-expressions.md", "## Introduction\n\n```go\nforms.NewTextInput(\"title\").\n\tSubject(nil)\n\nreturn field.RequiredError(nil), nil\n```\n")
        self.check(1, "laravel-rust/docs/03-schemas/02-expressions.md:9: pass the setting's value")
        self.check(1, "laravel-go/docs/03-schemas/02-expressions.md:9: pass the setting's value")
        result = subprocess.run(["python3", str(repository / "bin/docs/check.py"), str(self.root)], capture_output=True, text=True)
        self.assertNotIn("02-expressions.md:11", result.stderr)

    def test_missing_frontmatter_title_is_rejected(self):
        (self.root / self.page).write_text("---\ntitle: \nother: value\n---\n\n" + self.source)
        self.check(1, "missing frontmatter title")


class SettingsCheckTest(unittest.TestCase):
    """One field whose settings each language declares its own way."""

    def setUp(self):
        self.directory = tempfile.TemporaryDirectory(dir=scratch)
        self.addCleanup(self.directory.cleanup)
        self.root = pathlib.Path(self.directory.name)
        self.write("laravel-php/filament/src/Forms/Concerns/HasHint.php", """<?php

trait HasHint
{
    public function hintIcon(string $icon): static
    {
        return $this;
    }
}
""")
        self.write("laravel-php/filament/src/Forms/Components/Field.php", """<?php

abstract class Field
{
    use HasHint {
        hintIcon as protected;
    }

    public function maxLength(
        int $length,
    ): static {
        return $this;
    }

    /** @internal */
    public function plumbing(): static
    {
        return $this;
    }

    public function getMaxLength(): int
    {
        return 1;
    }
}
""")
        self.write("laravel-php/filament/src/Forms/Components/TextInput.php", """<?php

class TextInput extends Field
{
    public function ipv4(): static
    {
        return $this;
    }
}
""")
        self.write("laravel-go/filament/field.go", """package filament

type FieldBase[Self any] struct{ fieldSettings }

func (f *FieldBase[Self]) MaxLength[V int | func(ctx *Context) (int, error)](length V) Self {
\treturn f.self
}

func (f *FieldBase[Self]) HintIcon(icon string) Self { return f.self }

func (f *FieldBase[Self]) WithoutHintIcon() Self { return f.self }

func (f *FieldBase[Self]) MaxLengthMessage(message string) Self { return f.self }
""")
        self.write("laravel-go/filament/forms/text_input.go", """package forms

type TextInput struct {
\tfilament.FieldBase[*TextInput]
}

func (t *TextInput) IPv4() *TextInput { return t }

func (t *TextInput) Value() string { return "" }
""")
        self.write("laravel-rust/target/doc/filament/forms/struct.TextInput.html", self.rustdoc(
            ("new", "pub fn new(name: impl Into&lt;String&gt;) -&gt; Self"),
            ("max_length", "pub fn max_length&lt;F&gt;(self, length: F) -&gt; <a>Self</a>where F: Fn() -&gt; usize"),
            ("hint_icon", "pub fn hint_icon(mut self, icon: &amp;str) -&gt; Self"),
            ("max_length_message", "pub fn max_length_message(self, message: &amp;str) -&gt; Self"),
            ("ipv4", "pub fn ipv4(self) -&gt; Self"),
        ))

    def write(self, path, content):
        destination = self.root / path
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_text(content)

    def rustdoc(self, *methods):
        sections = "".join(
            f'<section id="method.{name}" class="method"><h4 class="code-header">{signature}</h4></section>'
            for name, signature in methods
        )
        trait_method = '<section id="method.clone"><h4 class="code-header">fn clone(&amp;self) -&gt; Self</h4></section>'

        return f'<h2 id="implementations">Implementations</h2>{sections}<h2 id="trait-implementations">Trait Implementations</h2>{trait_method}'

    def check(self, expected_status):
        result = subprocess.run(
            ["python3", str(repository / "bin/docs/settings.py"), str(self.root)],
            capture_output=True,
            text=True,
        )
        self.assertEqual(result.returncode, expected_status, result.stdout + result.stderr)

        return result.stdout

    def test_settings_match_across_naming_styles(self):
        self.assertIn("1 builder compared; 0 settings differences", self.check(0))

    def test_builder_missing_from_both_ports_is_reported(self):
        self.write("laravel-php/filament/src/Forms/Components/Rating.php", "class Rating extends Field\n{\n}\n")
        output = self.check(1)
        self.assertIn("Rating: no go type", output)
        self.assertIn("Rating: no rust type", output)

    def test_builder_missing_from_php_is_reported(self):
        (self.root / "laravel-php/filament/src/Forms/Components/TextInput.php").unlink()
        self.assertIn("TextInput: no php type", self.check(1))

    def test_optional_argument_missing_from_one_port_is_reported(self):
        page = self.root / "laravel-go/filament/field.go"
        page.write_text(page.read_text().replace("MaxLengthMessage", "MaxLengthLabel"))
        output = self.check(1)
        self.assertIn("TextInput: `max_length_message` missing in go", output)
        self.assertIn("TextInput: `max_length_label` missing in rust", output)

    def test_remover_must_name_an_existing_setting(self):
        page = self.root / "laravel-go/filament/field.go"
        page.write_text(page.read_text().replace("WithoutHintIcon", "WithoutHintImage"))
        self.assertIn("TextInput: `without_hint_image` missing in php, rust", self.check(1))

    def test_action_rules_are_scoped_to_their_owners(self):
        for name in ("Action", "ActionGroup", "Modal"):
            methods = ["key", "schema", "columns", "subject", "surface", "clearAfterStateUpdatedHooks"]
            methods.append("actions" if name == "ActionGroup" else "authorize")
            self.write(f"laravel-php/filament/src/{name}.php", f"class {name}\n{{\n" + "".join(
                f"    public function {method}(): static {{ return $this; }}\n" for method in methods
            ) + "}\n")
            self.write(f"laravel-go/filament/internal/dialog/{name}.go", f"type {name} struct{{}}\n" + "".join(
                f"func (a *{name}) {method[0].upper() + method[1:]}() *{name} {{ return a }}\n" for method in methods
            ).replace("Authorize()", "AuthorizeUsing()"))
            self.write(f"laravel-go/filament/{name}.go", f"type {name} = dialog.{name}\n")
            self.write(f"laravel-rust/target/doc/filament/struct.{name}.html", self.rustdoc(
                ("new", "pub fn new(name: impl Into&lt;String&gt;) -&gt; Self"),
                ("authorize", "pub fn authorize(self) -&gt; Self") if name != "ActionGroup" else ("label", "pub fn label(self) -&gt; Self"),
            ))

        output = self.check(1)
        self.assertNotIn("Action: `authorize", output)
        self.assertNotIn("Action: `key`", output)
        self.assertNotIn("ActionGroup: `key`", output)
        self.assertNotIn("ActionGroup: `schema`", output)
        for name in ("Action", "ActionGroup"):
            self.assertNotIn(f"{name}: `columns`", output)
            self.assertNotIn(f"{name}: `clear_after_state_updated_hooks`", output)
            self.assertIn(f"{name}: `subject` missing in rust", output)
            self.assertIn(f"{name}: `surface` missing in rust", output)
        self.assertIn("ActionGroup: `actions` missing in rust", output)
        self.assertIn("Action: `schema` missing in rust", output)
        self.assertIn("Modal: `clear_after_state_updated_hooks` missing in rust", output)
        self.assertIn("Modal: `columns` missing in rust", output)
        self.assertIn("Modal: `key` missing in rust", output)
        self.assertIn("Modal: `authorize` missing in go", output)
        self.assertIn("Modal: `authorize_using` missing in php, rust", output)

        (self.root / "laravel-go/filament/Modal.go").unlink()
        self.assertIn("Modal: no go type", self.check(1))

    def test_setting_missing_from_a_language_is_reported(self):
        page = self.root / "laravel-go/filament/forms/text_input.go"
        page.write_text(page.read_text().replace("IPv4", "IPAddress"))
        output = self.check(1)
        self.assertIn("TextInput: `ipv4` missing in go", output)
        self.assertIn("TextInput: `ip_address` missing in php, rust", output)


unittest.main()
