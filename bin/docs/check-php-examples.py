#!/usr/bin/env python3
"""Lint and construct PHP guide, README and source-documentation examples.

Uses Neo's separate Testbench installation. Callback bodies are statically checked
by PHPStan as well; construction does not claim to execute those callbacks.
Usage: python3 check-php-examples.py [files...]
"""

import json
import re
import sys

sys.dont_write_bytecode = True
from examples import examples, files, fixtures, named_example, report, repository, run, workspace

directory = workspace("php")
standalone, contextual = [], []
sources = []
rating = named_example("laravel-php/docs/04-forms/06-custom-fields.md", "php", r"\s*public function stars")
for path in files(["laravel-php"]):
    for example in examples(path):
        if re.split(r"[,\s]", example.tag)[0] != "php":
            continue
        if example.tag != "php":
            raise SystemExit(
                f"{example.location}: unsupported PHP fence {example.tag!r}"
            )
        source = example.source
        if path == rating.path and source.startswith("public function validate("):
            source = rating.source.rstrip().removesuffix("}") + source + "}\n"
            contextual.append(example)
        elif path.parent.name == "11-testing":
            # Pest binds the test closure to the application's Laravel test case.
            imports = re.match(r"(?:use [^;]+;\s*)*", source).group()
            body = source[len(imports):]
            if body.startswith("it("):
                original = directory / "pest.php"
                original.write_text("<?php\n" + source)
                run(["php", "-l", original], repository, {original.name: example})
                body = re.fullmatch(r"it\(.*?, function \(\): void \{\n(.*)\n\}\);\s*", body, re.S).group(1)
            source = imports + r"abstract class Example extends \Illuminate\Foundation\Testing\TestCase" + "\n{\n    public function example(): void\n    {\n" + body + "\n    }\n}\n"
            contextual.append(example)
        elif path.parent.name == "08-resources" and re.search(r"^(public|protected) function ", source, re.M):
            imports, method = source.split("\n\n", 1)
            source = imports + "\n\nclass ProjectResource extends \\Filament\\Resources\\Resource\n{\n" + method + "}\n"
            contextual.append(example)
        elif path.name == "07-plugins.md" and re.match(r"(public|protected) ", source):
            source = (
                "class BillingPlugin implements \\Filament\\Contracts\\Plugin\n{\n"
                + source
                + "\npublic function getId(): string { return 'billing'; }\n"
                + "public function register(\\Filament\\Panel $panel): void {}\n"
                + "public function boot(\\Filament\\Panel $panel): void {}\n}\n"
            )
            contextual.append(example)
        elif path.name == "07-plugins.md" and "class BillingPlugin implements" in source:
            # Later examples use the finished plugin in `fixtures/php-plugin.php`.
            source = source.replace("class BillingPlugin implements", "class FirstBillingPlugin implements")
            contextual.append(example)
        elif "->withMiddleware(" in source and re.search(r"^->", source, re.M):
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

# Only autoload classes used by other snippets. Several examples intentionally
# declare different versions of the same class, so fence order can't choose one.
classes = {r"App\Filament\Forms\Rating": rating}
origins = {snippet.name: example for example, snippet in sources}
for name, (page, declaration) in {
    r"App\Filament\Pages\Dashboard": ("02-panels/02-pages.md", r"namespace App\\Filament\\Pages"),
    r"App\Filament\Pages\Settings": ("01-introduction/03-quickstart.md", r"namespace App\\Filament\\Pages"),
    r"App\Filament\Resources\Orders\OrderResource": ("08-resources/01-overview.md", r"namespace App\\Filament\\Resources\\Orders"),
    r"App\Filament\Resources\Projects\ProjectResource": ("08-resources/01-overview.md", r"namespace App\\Filament\\Resources\\Projects"),
    "StatusCard": ("03-schemas/05-custom-components.md", "class StatusCard"),
    "MemberDirectory": ("03-schemas/05-custom-components.md", "class MemberDirectory"),
    r"App\Filament\Forms\Receipt": ("04-forms/11-upload-policies.md", "class Receipt"),
    r"App\Rules\Uppercase": ("04-forms/11-validation.md", "class Uppercase"),
    r"App\Enums\OrderAttribute": ("08-resources/03-attributes.md", "enum OrderAttribute"),
    r"App\Enums\MembershipAttribute": ("06-actions/08-relationships.md", "enum MembershipAttribute"),
}.items():
    classes[name] = named_example("laravel-php/docs/" + page, "php", declaration)

declarations = {}
for name, example in classes.items():
    snippet = directory / f"declaration-{len(declarations)}.php"
    snippet.write_text("<?php\n\n" + example.source)
    declarations[name] = str(snippet)
    origins[snippet.name] = example
declarations[r"Acme\Billing\BillingPlugin"] = str(fixtures / "php-plugin.php")
(directory / "declarations.json").write_text(json.dumps(declarations))
report(standalone, contextual, "PHP syntax and Testbench construction")
if not sources:
    raise SystemExit("No PHP examples found.")
for example, snippet in sources:
    run(["php", "-l", snippet], repository, origins)
    run(
        [
            "php",
            fixtures / "php.php",
            repository,
            snippet,
            directory / "declarations.json",
        ],
        repository,
        origins,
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
    + "    scanDirectories:\n"
    + "".join(f"        - {path}\n" for path in sorted(repository.glob("laravel-php/*-plugin/src")))
    + f"    stubFiles:\n        - {fixtures / 'request.stub'}\n"
    + f"    tmpDir: {directory / 'phpstan'}\n"
)
run(
    [
        repository / "laravel-php/filament/vendor/bin/phpstan",
        "analyse",
        "--no-progress",
        "--error-format=raw",
        "-c",
        configuration,
    ],
    repository / "laravel-php/filament",
    origins,
)
