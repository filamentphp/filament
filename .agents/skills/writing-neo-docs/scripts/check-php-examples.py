#!/usr/bin/env python3
"""Lint and construct PHP guide, README and source-documentation examples.

Uses Neo's separate Testbench installation. Callback bodies are statically checked
by PHPStan as well; construction does not claim to execute those callbacks.
Usage: python3 check-php-examples.py [files...]
"""

import json
import re
import shutil
import sys

sys.dont_write_bytecode = True
from examples import examples, files, fixtures, report, repository, run, workspace

directory = workspace("php")
standalone, contextual = [], []
sources = []
for path in files(["laravel-php"]):
    for example in examples(path):
        if re.split(r"[,\s]", example.tag)[0] != "php":
            continue
        if example.tag != "php":
            raise SystemExit(
                f"{example.location}: unsupported PHP fence {example.tag!r}"
            )
        source = example.source
        if "->withMiddleware(" in source and re.search(r"^->", source, re.M):
            source = source.replace(
                "\n->withMiddleware(",
                "\n\\Illuminate\\Foundation\\Application::configure()->withMiddleware(",
            )
            source = source.rstrip() + ";\n"
            contextual.append(example)
        elif (
            "use App\\" in source
            or "app(StatusCard::class)" in source
            or "->user(" in source
        ):
            contextual.append(example)
        else:
            standalone.append(example)
        snippet = directory / f"example-{len(sources):03d}.php"
        snippet.write_text("<?php\n\n" + source)
        sources.append((example, snippet))

# Load the actual documented declarations, including when checking one page.
declarations = {}
support = []
for path in files(["laravel-php"], []):
    for example in examples(path):
        if example.tag == "php" and re.search(r"^class \w+ ", example.source, re.M):
            snippet = directory / f"declaration-{len(support):03d}.php"
            snippet.write_text("<?php\n\n" + example.source)
            support.append((example, snippet))
for example, snippet in support + sources:
    source = snippet.read_text()
    namespace = re.search(r"^namespace ([^;]+);", source, re.M)
    for name in re.findall(r"^class (\w+) ", source, re.M):
        declarations[(namespace[1] + "\\" if namespace else "") + name] = str(snippet)
(directory / "declarations.json").write_text(json.dumps(declarations))
report(standalone, contextual, "PHP syntax and Testbench construction")
if not sources:
    raise SystemExit("No PHP examples found.")
for example, snippet in sources:
    print(example.location, flush=True)
    run(["php", "-l", snippet], repository)
    run(
        [
            "php",
            fixtures / "php.php",
            repository,
            snippet,
            directory / "declarations.json",
        ],
        repository,
    )

configuration = directory / "phpstan.neon"
configuration.write_text(
    "parameters:\n    level: 5\n    paths:\n"
    + "".join(f"        - {snippet}\n" for _, snippet in sources)
    + "    scanFiles:\n"
    + "".join(
        f"        - {path}\n"
        for path in [fixtures / "php-app.php", *declarations.values()]
    )
    + f"    stubFiles:\n        - {fixtures / 'request.stub'}\n"
    + f"    tmpDir: {directory / 'phpstan'}\n"
)
run(
    [
        repository / "laravel-php/filament/vendor/bin/phpstan",
        "analyse",
        "--no-progress",
        "-c",
        configuration,
    ],
    repository / "laravel-php/filament",
)
shutil.rmtree(directory)
