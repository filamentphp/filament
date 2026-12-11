#!/usr/bin/env python3
"""Build and vet Go guide, README and godoc examples with application fixtures.

No implicit imports: published snippets must import what they use. Referenced
declarations on the same page are assembled as before, and reported as fragments.
Usage: python3 check-go-examples.py [files...]
"""

import json
import re
import shutil
import sys

sys.dont_write_bytecode = True
from examples import examples, files, fixtures, report, repository, run, workspace

module = workspace("go")
standalone, contextual = [], []
templates = []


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


def write(relative, source):
    path = module / relative
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(source)


# Application-owned model / authorization signatures are intentionally fixtures.
shutil.copytree(fixtures / "go", module, dirs_exist_ok=True)
quickstart = [
    example
    for example in examples(
        repository / "laravel-go/docs/01-introduction/03-quickstart.md"
    )
    if example.tag == "go"
]
for example, relative in zip(
    quickstart,
    ["filament/panel.go", "settings/settings.go", "filament/pages/settings.go"],
):
    write(relative, example.source)
rating = [
    example
    for example in examples(repository / "laravel-go/docs/04-forms/06-custom-fields.md")
    if example.tag == "go"
]
write(
    "filament/rating/rating.go",
    package(rating[0].source + "\n" + rating[1].source, "rating", rating[0].location),
)

for path in files(["laravel-go"]):
    blocks = []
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
        blocks.append(example)
    declared = {
        name: example.source
        for example in blocks
        for name in re.findall(
            r"^(?:type|func) (\w+)(?: struct|\()", example.source, re.M
        )
    }
    if path.name == "prop.go":
        field = next(
            example
            for example in examples(repository / "laravel-go/filament/field.go")
            if example.tag == "go"
        )
        declared["Rating"] = field.source
    for example in blocks:
        source = example.source
        is_contextual = '"app/' in source
        for name, declaration in declared.items():
            if re.search(rf"(?<![\w.]){name}\b", source) and not re.search(
                rf"^(?:type {name} struct|func {name}\()", source, re.M
            ):
                source = declaration + "\n" + source
                is_contextual = True
        (contextual if is_contextual else standalone).append(example)
        name = f"example{len(standalone) + len(contextual):03d}"
        write(f"{name}/example.go", package(source, name, example.location))

versions = "\n".join(
    re.findall(
        r"^(?:go|toolchain) .*$",
        (repository / "laravel-go/filament/go.mod").read_text(),
        re.M,
    )
)
(module / "go.mod").write_text(
    f"module app\n\n{versions}\n\nrequire github.com/filamentphp/filament-laravel-go v0.0.0\n\n"
    f"replace github.com/filamentphp/filament-laravel-go => {repository / 'laravel-go/filament'}\n"
)
report(
    standalone,
    contextual,
    "Go compilation, vet and template HTTP integration",
)
run(["go", "mod", "tidy"], module)
run(["go", "vet", "./..."], module)

# Reuse the real application's Vite setup and assertions with each documented
# root-view fragment, without changing the checked-out test or copying its setup.
native_test = repository / "laravel-go/filament/vite_test.go"
test_source = native_test.read_text()
root_view = re.search(r"`<!DOCTYPE html>.*?</html>`", test_source, re.S)[0]
for index, example in enumerate(templates):
    print(f"Template HTTP integration: {example.location}", flush=True)
    replacement = json.dumps(
        "<!DOCTYPE html><html><head>"
        + example.source
        + "{{.Head}}</head><body>{{.Body}}</body></html>"
    )
    overlay_source = module / f"template-{index}.go"
    overlay_source.write_text(
        test_source.replace(root_view, replacement).replace(
            "resources/js/console.tsx", "resources/js/app.tsx"
        )
    )
    overlay = module / "overlay.json"
    overlay.write_text(json.dumps({"Replace": {str(native_test): str(overlay_source)}}))
    run(
        [
            "go",
            "test",
            f"-overlay={overlay}",
            "-run=^TestTheHelperUsesManifestAssetsAndIntegrityWithoutDevelopmentScripts$",
            "-count=1",
            ".",
        ],
        repository / "laravel-go/filament",
    )
shutil.rmtree(module)
