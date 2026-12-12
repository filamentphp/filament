#!/usr/bin/env python3
"""Type-check TS/TSX and parse JSON in all Neo guides, READMEs and source docs.

Relative application modules are assembled from documented component examples.
Usage: python3 check-typescript-examples.py [files...]
"""

import json
import re
import shutil
import sys

sys.dont_write_bytecode = True
from examples import examples, files, report, repository, run, workspace

directory = workspace("typescript")
(directory / "node_modules").symlink_to(
    repository / "laravel-php/demo/node_modules", target_is_directory=True
)
standalone, contextual = [], []
blocks = [
    example
    for path in files(["laravel-php", "laravel-rust", "laravel-go", "ui"])
    for example in examples(path)
]
# Rating is the documented field; Badge is an application-owned component.
components = {
    "rating": next(
        example.source
        for example in examples(repository / "ui/docs/03-custom-components.md")
        if "export function RatingField(" in example.source
    ),
    "filament/badge": """export interface BadgeProps { text: string }
export function Badge({ text }: BadgeProps) { return <span>{text}</span> }
""",
}
parsed = 0
for example in blocks:
    if example.tag == "json":
        try:
            json.loads(example.source)
        except ValueError as error:
            raise SystemExit(f"{example.location}: {error}")
        parsed += 1
    if re.split(r"[,\s]", example.tag)[0] not in {"ts", "tsx", "typescript"}:
        continue
    if example.tag not in {"ts", "tsx", "typescript"}:
        raise SystemExit(
            f"{example.location}: unsupported TypeScript fence {example.tag!r}"
        )
    source = example.source
    contextual_example = False
    if "// Inside your React component:" in source:
        imports, body = source.split("// Inside your React component:")
        source = (
            imports
            + "export function Example({ componentKey }: { componentKey: string }) {\n"
            + body
            + "\nreturn null\n}"
        )
        contextual_example = True
    for relative in re.findall(r"from ['\"](\.[^'\"]+)['\"]", source):
        key = relative.removeprefix("./")
        if key not in components:
            raise SystemExit(
                f"{example.location}: no application fixture for {relative}"
            )
        target = directory / (key + ".tsx")
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(components[key])
        contextual_example = True
    # This published fragment explicitly adds to an existing Vite plugin list.
    if source.startswith("filament("):
        source = "import filament from '@filament-hq/ui-vite-plugin'\n" + source
        contextual_example = True
    (contextual if contextual_example else standalone).append(example)
    filename = directory / f"example-{len(standalone) + len(contextual):03d}.tsx"
    filename.write_text(f"// {example.location}\n{source}\nexport {{}}\n")

configuration = {
    "compilerOptions": {
        "target": "ESNext",
        "module": "ESNext",
        "moduleResolution": "bundler",
        "jsx": "react-jsx",
        "strict": True,
        "noEmit": True,
        "skipLibCheck": True,
        "types": ["vite/client"],
        "paths": {
            **{
                name: [str(repository / "ui" / target)]
                for name, target in {
                    "@filament-hq/ui/react": "react/index.ts",
                    "@filament-hq/ui/pages": "react/pages.ts",
                    "@filament-hq/ui-vite-plugin": "vite-plugin/index.d.ts",
                }.items()
            },
            # The source checkout has its own node_modules. Use one app's React
            # and Vite types throughout, as the installed packages do in a real app.
            **{
                name: [str(repository / "laravel-php/demo/node_modules" / target)]
                for name, target in {
                    "react": "@types/react/index.d.ts",
                    "react/*": "@types/react/*",
                    "csstype": "csstype/index.d.ts",
                    "vite": "vite",
                }.items()
            },
        },
    },
    "include": ["**/*.tsx"],
}
(directory / "tsconfig.json").write_text(json.dumps(configuration))
report(standalone, contextual, f"TypeScript types (also parsed {parsed} JSON examples)")
if standalone or contextual:
    run(
        [
            repository / "ui/node_modules/.bin/tsc",
            "--project",
            directory / "tsconfig.json",
        ],
        repository,
    )
shutil.rmtree(directory)
