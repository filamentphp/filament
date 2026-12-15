"""Check that Laravel PHP, Laravel Rust and Laravel Go have the same public settings on each component.

A setting is a public method that returns the object it's called on: `: static` in PHP, `-> Self` in Rust
and `Self` or the receiver's own type in Go. Names compare in snake case, so `maxLength()`, `max_length()` and
`MaxLength()` are one setting. PHP and Go are read from source. Rust's settings come from its rustdoc, which
includes the setters its macros generate, so build it first:

    cd laravel-rust/filament && cargo doc --all-features --features laravel/database-sqlite --no-deps

Usage: python3 bin/docs/settings.py [repository]
"""

import html
import pathlib
import re
import sys

repository = pathlib.Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else pathlib.Path(__file__).resolve().parents[2]
languages = ("php", "rust", "go")

# Callback values, native helpers and extension bases rather than shared builders.
skipped_types = {
    "Affixes", "Context", "CustomComponent", "Dimensions", "Entry", "Expression", "Item",
    "Operand", "Prop", "Props", "Subject",
}
# Rust names a setting differently because its PHP name is a reserved word (V12): Rust name -> PHP name.
renamed = {
    "rust": {"one_of": "in", "not_one_of": "not_in", "input_type": "type"},
}
# Settings only some languages have, because of an approved difference: (type or "*", setting) -> (languages, why).
# Both ports use prefixed setters for PHP's optional arguments, such as `money_divide_by()`.
language_only_settings = {
    ("*", "exists_column"): (("go",), "Rust takes a typed column in `exists()`"),
    ("*", "unique_column"): (("go",), "Rust takes a typed column in `unique()`"),
    ("Repeater", "extra_item_actions_using"): (("go",), "Go's collection base exposes the callback behind `ExtraItemActions()`"),
    **{
        (name, "trigger_using"): (("go",), "Go can't combine a method-bearing Trigger interface and callbacks in a union")
        for name in ("Action", "ActionGroup")
    },
    ("*", "relationship_persistence"): (("rust", "go"), "R2: PHP passes persistence to `relationship()`"),
    ("FileUpload", "image_editor_free_aspect_ratio"): (("rust", "go"), "R4: PHP passes `null` in the ratios"),
    ("*", "active_url"): (("php",), "V11: Laravel Rust and Laravel Go have no `active_url` rule"),
    ("Select", "enum"): (("php",), "V11: Rust and Go pass an enum's values to `one_of()` and `In()`"),
    ("NavigationGroup", "label"): (("php",), "D12: Rust and Go name a navigation group when they make it"),
    ("Schema", "components"): (("php", "go"), "R7: a Rust schema is made from its components"),
    ("Form", "relationship"): (("php",), "Forms own state through subjects and persistence; PHP rejects a form's relationship, which goes on a layout inside it"),
    ("Form", "submit_result_using"): (("go",), "Go can't infer a submit handler's values type through one setter that takes both handler shapes"),
    **{
        (name, "visibility"): (("php",), "V11: Laravel Rust and Laravel Go storage set visibility per disk")
        for name in ("FileUpload", "Upload")
    },
    **{
        ("*", f"merge_{name}"): (("rust", "go"), "PHP and Classic pass `merge: true`; a per-call argument is its own method")
        for name in ("extra_attributes", "extra_input_attributes", "extra_field_wrapper_attributes", "extra_entry_wrapper_attributes")
    },
    **{
        ("TextInput", name): (("rust", "go"), "Classic's names from `TextEntry` and `Text`, where PHP passes them to `copyable()`")
        for name in ("copy_message", "copy_message_duration")
    },
    # Rust and Go declare these on custom components and the `Field` trait, and their fields have no child layout.
    **{
        ("*", name): (("php",), "PHP's component base gives every component these")
        for name in ("methods", "upload", "slot", "state_path", "schema", "columns", "gap", "dense")
    },
    **{
        ("*", name): (("php",), "Laravel Rust and Laravel Go have no model global scopes")
        for name in ("scoped_exists", "scoped_unique")
    },
    **{
        ("TextEntry", name): (("php",), "Carbon's `isoFormat()` is PHP's")
        for name in ("iso_date", "iso_date_time", "iso_time", "iso_date_tooltip", "iso_date_time_tooltip", "iso_time_tooltip")
    },
}


def snake(name):
    name = name.replace("IPv", "Ipv").replace("SVGs", "Svgs")
    name = re.sub(r"([A-Z]+)([A-Z][a-z])", r"\1_\2", name)
    name = re.sub(r"([a-z0-9])([A-Z])", r"\1_\2", name)

    return name.lower()


def balanced(text, start, opening, closing):
    """The index just past the bracket that closes the one at `start`."""
    depth = 0
    for index in range(start, len(text)):
        if text[index] == opening:
            depth += 1
        elif text[index] == closing:
            depth -= 1
            if depth == 0:
                return index + 1

    return len(text)


def php_settings():
    declarations = {}
    for path in sorted((repository / "laravel-php/filament/src").rglob("*.php")):
        source = path.read_text()
        declaration = re.search(r"^(abstract )?(?:final )?(class|trait|interface|enum) (\w+)(?: extends ([\w\\]+))?", source, re.M)
        if not declaration:
            continue
        internal = re.search(r"/\*\*((?:(?!\*/).)*)\*/\s*$", source[:declaration.start()], re.S)
        traits = [
            name.strip().rsplit("\\", 1)[-1]
            for group in re.findall(r"^    use ([\w\\, ]+?)\s*[;{]", source, re.M)
            for name in group.split(",")
        ]
        setters = set()
        for method in re.finditer(r"^    public function (\w+)\(", source, re.M):
            end = balanced(source, method.end() - 1, "(", ")")
            # The docblock right before the method marks methods that aren't public API.
            docblock = re.search(r"/\*\*((?:(?!\*/).)*)\*/\s*$", source[:method.start()], re.S)
            if docblock and "@internal" in docblock[1]:
                continue
            if re.match(r"\s*:\s*(static|self)\b", source[end:]):
                setters.add(method[1])
        declarations[declaration[3]] = {
            "concrete": declaration[2] == "class" and not declaration[1] and not (internal and "@internal" in internal[1]),
            "parents": ([declaration[4].rsplit("\\", 1)[-1]] if declaration[4] else []) + traits,
            "setters": setters,
            "area": path.relative_to(repository / "laravel-php/filament/src").parts[0].removesuffix(".php"),
        }

    return {
        name: (inherited(declarations, name), declaration["area"])
        for name, declaration in declarations.items()
        if declaration["concrete"]
    }


def inherited(declarations, name, seen=None):
    seen = seen or set()
    if name in seen or name not in declarations:
        return set()
    seen.add(name)
    setters = set(declarations[name]["setters"])
    for parent in declarations[name]["parents"]:
        setters |= inherited(declarations, parent, seen)

    return setters


def go_settings():
    declarations = {}
    aliases = {}
    root = repository / "laravel-go/filament"
    for path in sorted(root.rglob("*.go")):
        # The public actions.Action and schemas.Modal are aliases of mutually dependent builders.
        if path.name.endswith("_test.go") or ("internal" in path.parts and path.parent != root / "internal/dialog"):
            continue
        source = path.read_text()
        for alias in re.finditer(r"^type ([A-Z]\w*) = dialog\.(\w+)\b", source, re.M):
            aliases[alias[1]] = (alias[2], path.parent.name)
        for struct in re.finditer(r"^type (\w+)(\[[^\]]*\])? struct ?\{(?:\n(.*?)^\}| ?(.*?) ?\}$)", source, re.M | re.S):
            declaration = declarations.setdefault(struct[1], {"parents": [], "setters": set(), "generic": False})
            declaration["generic"] = bool(struct[2])
            declaration["area"] = path.parent.name if path.parent != root else ""
            for line in (struct[3] or "\t" + struct[4]).splitlines():
                embedded = re.match(r"^\t\*?(?:\w+\.)?(\w+)(?:\[.*\])?\s*(?://.*)?$", line)
                if embedded:
                    declaration["parents"].append(embedded[1])
        for method in re.finditer(r"^func \(\w+ (\*?)(\w+)(?:\[[^\]]*\])?\) ([A-Z]\w*)", source, re.M):
            index = method.end()
            if source[index] == "[":
                index = balanced(source, index, "[", "]")
            index = balanced(source, index, "(", ")")
            returned = re.sub(r"\[.*\]$", "", source[index:source.index("\n", index)].split(" {")[0].strip())
            if returned in ("Self", f"*{method[2]}", method[2]):
                declarations.setdefault(method[2], {"parents": [], "setters": set(), "generic": False})["setters"].add(method[3])

    settings = {
        name: (inherited(declarations, name), declaration.get("area", ""))
        for name, declaration in declarations.items()
        if name[0].isupper() and not name.endswith("Base") and declaration.get("area") not in (None, "dialog")
    }
    for name, (target, area) in aliases.items():
        if target in declarations:
            settings[name] = (inherited(declarations, target), area)

    return settings


def rust_settings():
    root = repository / "laravel-rust/target/doc/filament"
    if not root.is_dir():
        sys.exit(f"{root.relative_to(repository)} is missing. Build Laravel Rust's rustdoc first:\n"
                 "    cd laravel-rust/filament && cargo doc --all-features --features laravel/database-sqlite --no-deps")
    settings = {}
    for path in sorted(root.rglob("struct.*.html")):
        source = path.read_text()
        start = source.find('id="implementations"')
        if start < 0:
            continue
        end = source.find('id="trait-implementations"', start)
        inherent = source[start:end if end > 0 else len(source)]
        type_name = path.name.removeprefix("struct.").removesuffix(".html")
        setters = set()
        for name, header in re.findall(r'<section id="method\.(\w+)"[^>]*>.*?<h4 class="code-header">(.*?)</h4>', inherent, re.S):
            signature = html.unescape(re.sub(r"<[^>]+>", " ", header))
            # Actions and groups require their key at construction in Rust.
            if type_name in ("Action", "ActionGroup") and name == "new" and re.search(r"\(\s*name:\s*impl\s+Into\s*<\s*String\s*>", signature):
                setters.add("key")
            if re.search(r"\(\s*(mut\s+)?self\b", signature) and re.search(r"\)\s*->\s*Self\b", signature):
                setters.add(name)
        area = path.relative_to(root).parts[0] if len(path.relative_to(root).parts) > 1 else ""
        settings.setdefault(type_name, (setters, area))

    return settings


def normalized(type_name, language, settings):
    names = {renamed.get(language, {}).get(snake(name), snake(name)) for name in settings}
    if type_name == "Action" and language == "go" and "authorize_using" in names:
        names.remove("authorize_using")
        names.add("authorize")
    if type_name in ("Action", "ActionGroup") and language in ("php", "go"):
        # R13: PHP and Go reject these inherited layout and state setters.
        names -= {
            "after_state_updated", "clear_after_state_updated_hooks", "columns", "dense", "gap",
            "relationship", "slot", "state_path",
        }
        if language == "go":
            names -= {"relationship_condition", "relationship_persistence"}
        if type_name == "ActionGroup":
            names.discard("schema")  # Groups take actions() instead.

    return names


def expected_languages(type_name, setting, having, everywhere):
    if (rule := language_only_settings.get((type_name, setting)) or language_only_settings.get(("*", setting))):
        # A shared setting can have the same name as a language-specific helper on another builder.
        return rule[0] if set(having) <= set(rule[0]) else languages
    if "php" not in having:
        # A native remover is optional, but must refer to a real setting.
        if setting.startswith("without_") and setting.removeprefix("without_") in everywhere:
            return having
        if any(setting.startswith(f"{other}_") for other in everywhere):
            return ("rust", "go")
    return languages


def main():
    found = {"php": php_settings(), "rust": rust_settings(), "go": go_settings()}
    issues = {}
    types = {name for declarations in found.values() for name, (setters, _) in declarations.items() if setters} - skipped_types
    compared = 0
    for type_name in sorted(types):
        present = [language for language in languages if type_name in found[language]]
        area = found[present[0]][type_name][1]
        if len(present) != len(languages):
            for language in languages:
                if language not in present:
                    issues.setdefault(area, []).append(f"{type_name}: no {language} type with this name")
            continue
        compared += 1
        settings = {language: normalized(type_name, language, found[language][type_name][0]) for language in present}
        everywhere = set.intersection(*settings.values())
        for setting in sorted(set.union(*settings.values()) - everywhere):
            having = [language for language in present if setting in settings[language]]
            expected = expected_languages(type_name, setting, having, everywhere)
            missing = [language for language in expected if language not in having]
            if missing:
                issues.setdefault(area, []).append(f"{type_name}: `{setting}` missing in {', '.join(missing)}")

    for area, lines in sorted(issues.items()):
        print(f"{area or 'Filament'}:")
        for line in lines:
            print(f"  {line}")
    count = sum(len(lines) for lines in issues.values())
    print(f"{compared} builder{'s' if compared != 1 else ''} compared; {count} settings differences.")

    return 1 if count else 0


if __name__ == "__main__":
    sys.exit(main())
