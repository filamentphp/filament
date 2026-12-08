#!/usr/bin/env python3
"""Builds every ```go block in laravel-go/docs against the filament-laravel-go module.

Each block becomes its own package in a scratch module that replaces
`github.com/filamentphp/filament-laravel-go` with `laravel-go/filament`. Declarations stay as
they are, and each other top-level statement becomes `var _ = ...`, so a block
may be a builder chain, a type, or functions. A block that calls methods of a
type or function declared in another block on its page, such as a custom field's
`Rating` or a form's `settings`, gets that declaration. Blocks that import the app's own packages (`app/...`) are
skipped, since the scratch module doesn't have them, as are fences tagged other
than plain ```go.

Every block also gets the imports `encoding/json`, `fmt`, `math` and
`filamentlaravel`, so a block that leaves one of them out still builds.

Usage: python3 check-go-examples.py [docs files...]   (default: every page)
"""

import pathlib
import re
import shutil
import subprocess
import sys
import tempfile

repo = pathlib.Path(
    subprocess.check_output(["git", "rev-parse", "--show-toplevel"], text=True).strip()
)
files = [pathlib.Path(f).resolve() for f in sys.argv[1:]] or sorted(
    (repo / "laravel-go/docs").glob("*/*.md")
)

# Imports every block gets, with a use of each so an unused one still builds.
defaults = {
    '"encoding/json"': "var _ = json.Marshal",
    '"fmt"': "var _ = fmt.Sprintf",
    '"math"': "var _ = math.Trunc",
    '"github.com/filamentphp/filament-laravel-go"': "var _ filamentlaravel.Node",
}

# Each run gets its own module, so concurrent runs can't mix.
module = pathlib.Path(tempfile.mkdtemp(prefix="filament-laravel-go-docs-check-"))

packages, skipped = 0, []
for file in files:
    fences = re.findall(r"```(go[^\n]*)\n(.*?)```", file.read_text(), re.S)
    blocks = [block for _, block in fences]
    declared = {
        name: block
        for block in blocks
        for name in re.findall(r"^(?:type (\w+) struct|func (\w+)\()", block, re.M)
        for name in name
        if name
    }
    for index, (tag, block) in enumerate(fences):
        where = f"{file.relative_to(repo)} block {index + 1}"
        if tag != "go" or '"app/' in block:
            skipped.append(where)
            continue

        body = block
        for name, declaration in declared.items():
            if re.search(rf"\b{name}\b", body) and not re.search(rf"^(?:type {name} struct|func {name}\()", body, re.M):
                body = declaration + "\n" + body

        imports = set(re.findall(r'^\s*(?:\w+ )?"[^"]+"$', "\n".join(
            re.findall(r"^import \((.*?)^\)", body, re.S | re.M)
            + re.findall(r'^import (".*?")$', body, re.M)
        ), re.M))
        imports = {line.strip() for line in imports}
        body = re.sub(r"^import \(.*?^\)\n?", "", body, flags=re.S | re.M)
        body = re.sub(r'^import ".*?"\n?', "", body, flags=re.M)
        body = re.sub(r"^package \w+\n", "", body, flags=re.M)

        declarations = []
        for chunk in re.split(r"\n\s*\n(?=\S)", body.strip()):
            code = re.sub(r"^(//.*\n)+", "", chunk)
            if re.match(r"(func|type|var|const)\b", code) or code.startswith("//"):
                declarations.append(chunk)
            else:
                declarations.append("var _ = " + code)

        for path, use in defaults.items():
            if not any(line.endswith(path) for line in imports):
                imports.add(path)
            declarations.append(use)

        directory = module / f"example{packages:03d}"
        directory.mkdir()
        (directory / "example.go").write_text(
            f"// {where}\npackage example{packages:03d}\n\nimport (\n"
            + "\n".join(sorted(imports))
            + "\n)\n\n"
            + "\n\n".join(dict.fromkeys(declarations))
            + "\n"
        )
        packages += 1

filament_mod = (repo / "laravel-go/filament/go.mod").read_text()
versions = "\n".join(re.findall(r"^(?:go|toolchain) .*$", filament_mod, re.M))
(module / "go.mod").write_text(
    f"module docscheck\n\n{versions}\n\nrequire github.com/filamentphp/filament-laravel-go v0.0.0\n\n"
    f"replace github.com/filamentphp/filament-laravel-go => {repo / 'laravel-go/filament'}\n"
)

print(f"Building {packages} blocks; skipped {len(skipped)}:")
for where in skipped:
    print(f"  {where}")
sys.stdout.flush()

tidy = subprocess.run(["go", "mod", "tidy"], cwd=module)
if tidy.returncode != 0:
    shutil.rmtree(module)
    sys.exit(tidy.returncode)
result = subprocess.run(["go", "vet", "./..."], cwd=module)
if result.returncode == 0:
    shutil.rmtree(module)
else:
    print(f"Errors point into {module}/exampleNNN/example.go; each file names its page.")
sys.exit(result.returncode)
