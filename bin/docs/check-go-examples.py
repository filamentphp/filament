#!/usr/bin/env python3
"""Build and vet Go guide, README and godoc examples with application fixtures.

No implicit imports: published snippets must import what they use. Examples
using documented declarations from other blocks are reported as fragments.
Usage: python3 check-go-examples.py [files...]
"""

import json
import re
import shutil
import sys

sys.dont_write_bytecode = True
from examples import examples, files, fixtures, named_example, report, repository, run, workspace

module = workspace("go")
standalone, contextual = [], []
templates = []
origins = {}


def package(source, name, location):
    imports = set(
        line.strip()
        for line in re.findall(
            r'^\s*(?:\w+ )?"[^"]+"$',
            "\n".join(
                re.findall(r"^import \((.*?)^\)", source, re.S | re.M)
                + re.findall(r'^import ((?:\w+ )?".*?")$', source, re.M)
            ),
            re.M,
        )
    )
    body = re.sub(r"^import \(.*?^\)\n?", "", source, flags=re.S | re.M)
    body = re.sub(r'^import (?:\w+ )?".*?"\n?', "", body, flags=re.M)
    body = re.sub(r"^package \w+\n", "", body, flags=re.M)
    declarations = []
    for chunk in re.split(r"\n\s*\n(?=\S)", body.strip()):
        code = re.sub(r"^(//.*\n)+", "", chunk)
        declarations.append(
            chunk
            if re.match(r"(func|type|var|const)\b", code) or code.startswith("//")
            else "var _ = " + code
        )
    return (
        f"// {location}\npackage {name}\n\nimport (\n"
        + "\n".join(sorted(imports))
        + "\n)\n\n"
        + "\n\n".join(dict.fromkeys(declarations))
        + "\n"
    )


def write(relative, source, example):
    path = module / relative
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(source)
    origins[relative] = example


# Application-owned model / authorization signatures are intentionally fixtures.
shutil.copytree(fixtures / "go", module, dirs_exist_ok=True)
quickstart = "laravel-go/docs/01-introduction/03-quickstart.md"
for relative, declaration in {
    "filament/panel.go": "package filament",
    "settings/settings.go": "package settings",
    "filament/pages/settings.go": "package pages",
}.items():
    example = named_example(quickstart, "go", declaration)
    write(relative, example.source, example)

attributes = named_example("laravel-go/docs/08-resources/03-attributes.md", "go", "type OrderAttribute")
write("models/attributes.go", package(attributes.source, "models", attributes.location), attributes)

fields = "laravel-go/docs/04-forms/06-custom-fields.md"
rating = named_example(fields, "go", "type Rating")
stars = named_example(fields, "go", r"func \(\w+ \*Rating\) Stars")
write(
    "filament/rating/rating.go",
    package(rating.source + "\n" + stars.source, "rating", rating.location),
    rating,
)

# The plugin guide's app examples import the finished plugin as its own module.
shutil.copytree(fixtures / "go-billing", module / "acme-billing", dirs_exist_ok=True)
billing_helpers = (fixtures / "go-billing/helpers.go").read_text()

for path in files(["laravel-go"]):
    for example in examples(path):
        if example.tag in {"html", "gotemplate"} and "{{" in example.source:
            templates.append(example)
            contextual.append(example)
            continue
        if re.split(r"[,\s]", example.tag)[0] != "go":
            continue
        if example.tag != "go":
            raise SystemExit(
                f"{example.location}: unsupported Go fence {example.tag!r}"
            )
        source = example.source
        is_contextual = '"app/' in source
        # `FromAttribute()`'s and `FromPivotAttribute()`'s examples build the custom field from `field.go`.
        uses_rating = path.name in ("attribute.go", "pivot_attributes.go") and "*Rating" in source
        if (uses_rating or re.search(r"^func \(\w+ \*Rating\)", source, re.M)) and "type Rating" not in source:
            base = "laravel-go/filament/field.go" if path.name in ("prop.go", "attribute.go", "pivot_attributes.go") else path
            source = named_example(base, "go", "type Rating").source + "\n" + source
            is_contextual = True
        for name in ("Settings", "NewCard", "NewReceipt"):
            if re.search(rf"(?<![\w.]){name}\(", source) and f"func {name}(" not in source:
                source = named_example(path, "go", f"func {name}").source + "\n" + source
                is_contextual = True
        if path.name == "07-plugins.md" and source.startswith("package billing\n"):
            # Later examples extend the configurable plugin with its `Register()`.
            if "type Plugin " not in source:
                source = named_example(path, "go", r"type Plugin struct \{\n\tcurrency").source + "\n" + source
            if "Register(panel" not in source:
                source = named_example(path, "go", r"func \(p \*Plugin\) Register\(panel \*filament\.Panel\) \{\n\tpanel\.Middleware").source + "\n" + source
            source += "\n" + billing_helpers
            is_contextual = True
        for name in ("SyncProject",):
            if re.search(rf"(?<![\w.]){name}\{{", source) and f"type {name} " not in source:
                source = named_example(path, "go", f"type {name}").source + "\n" + source
                is_contextual = True
        (contextual if is_contextual else standalone).append(example)
        name = f"example{len(standalone) + len(contextual):03d}"
        write(f"{name}/example.go", package(source, name, example.location), example)

versions = "\n".join(
    re.findall(
        r"^(?:go|toolchain) .*$",
        (repository / "laravel-go/filament/go.mod").read_text(),
        re.M,
    )
)
(module / "go.mod").write_text(
    f"module app\n\n{versions}\n\nrequire github.com/filamentphp/filament-laravel-go v0.0.0\n\n"
    f"require github.com/acme/billing v0.0.0\n\n"
    f"replace github.com/filamentphp/filament-laravel-go => {repository / 'laravel-go/filament'}\n\n"
    f"replace github.com/acme/billing => ./acme-billing\n"
)
(module / "acme-billing/go.mod").write_text(f"module github.com/acme/billing\n\n{versions}\n")
report(
    standalone,
    contextual,
    "Go compilation, vet and template HTTP integration",
)
# Reuse the real application's Vite setup and assertions with each documented
# root-view fragment. Each gets its own copy of the checked-out helper and test in
# one small package, so the checks don't recompile Filament's own test package.
native_test = repository / "laravel-go/filament/vite_test.go"
helper_name = "assetClient"
test_name = "TestTheHelperUsesManifestAssetsAndIntegrityWithoutDevelopmentScripts"
test_source = native_test.read_text()
imports = re.search(r"^import \(.*?^\)\n", test_source, re.S | re.M)
helper = re.search(rf"^func {helper_name}\(.*?^}}\n", test_source, re.S | re.M)
test = re.search(rf"^func {test_name}\(.*?^}}\n", test_source, re.S | re.M)
views = re.findall(r'"app.html":\s*\{Data: \[\]byte\((`[^`]+`)\)', helper.group(0)) if helper else []
if not imports or not test or len(views) != 1:
    raise SystemExit(f"expected imports, {helper_name} with one app.html, and {test_name} in {native_test}")
checks = []
for index, example in enumerate(templates):
    replacement = json.dumps(
        "<!DOCTYPE html><html><head>"
        + example.source
        + "{{.Head}}</head><body>{{.Body}}</body></html>"
    )
    source = helper.group(0).replace(views[0], replacement) + "\n" + test.group(0)
    source = re.sub(rf"\b{helper_name}\(", f"{helper_name}{index}(", source)
    source = source.replace(f"func {test_name}(", f"func {test_name}{index}(")
    checks.append(f"// {example.location}\n" + source.replace("resources/js/console.tsx", "resources/js/app.tsx"))
    # `go test -v` names a failed test as `--- FAIL: <name> (<duration>)`.
    origins[f"{test_name}{index} ("] = example
if checks:
    (module / "templates").mkdir()
    (module / "templates/templates_test.go").write_text(
        "package templates_test\n\n" + imports.group(0) + "\n" + "\n".join(checks)
    )

run(["go", "mod", "tidy"], module, origins)
run(["go", "vet", "./..."], module, origins)

if checks:
    for example in templates:
        print(f"Template HTTP integration: {example.location}", flush=True)
    run(["go", "test", f"-run=^{test_name}\\d+$", "-count=1", "-v", "./templates"], module, origins)
