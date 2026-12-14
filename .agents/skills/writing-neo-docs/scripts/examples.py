"""Shared discovery and diagnostics for Neo documentation example checks."""

import dataclasses
import pathlib
import re
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
repository = pathlib.Path(__file__).resolve().parents[4]
fixtures = pathlib.Path(__file__).parent / "fixtures"
scratch = repository / ".amp/in/orb-backup/example-checks"
scratch.mkdir(parents=True, exist_ok=True)


@dataclasses.dataclass
class Example:
    path: pathlib.Path
    line: int
    tag: str
    source: str

    @property
    def location(self):
        return f"{self.path.relative_to(repository)}:{self.line}"


def files(areas, arguments=None):
    if arguments is None:
        arguments = sys.argv[1:]
    if arguments:
        return [pathlib.Path(argument).resolve() for argument in arguments]
    paths = set()
    for area in areas:
        directory = repository / area
        paths.update((directory / "docs").rglob("*.md"))
        paths.update(directory.glob("README.md"))
        paths.update((directory / "filament").glob("README.md"))
        for source in ["filament/src", "core", "react", "vite-plugin"]:
            paths.update(
                path
                for path in (directory / source).rglob("*")
                if path.suffix in {".php", ".rs", ".ts", ".tsx", ".js"}
            )
        if area == "laravel-go":
            paths.update((directory / "filament").rglob("*.go"))
    return sorted(path for path in paths if not path.name.endswith("_test.go"))


def examples(path):
    text = path.read_text()
    if path.suffix != ".md":
        # Preserve line numbers while removing rustdoc / JSDoc / PHPDoc markers.
        text = re.sub(r"(?m)^[ \t]*(?:///!?|\*|//) ?", "", text)
    pattern = r"(?m)^([ \t]*)(`{3,}|~{3,})([^\n]*)\n(.*?)^\1\2[ \t]*$"
    for match in re.finditer(pattern, text, re.S):
        yield Example(
            path, text.count("\n", 0, match.start()) + 1, match[3].strip(), match[4]
        )
    if path.suffix == ".go":
        # Go documentation uses indented comment blocks rather than fences.
        for match in re.finditer(r"(?m)^//\t.*(?:\n//(?:\t.*)?)*", path.read_text()):
            source = re.sub(r"(?m)^//\t?", "", match[0]) + "\n"
            tag = "gotemplate" if source.startswith("{{") else "go"
            yield Example(
                path, path.read_text().count("\n", 0, match.start()) + 1, tag, source
            )


def workspace(prefix):
    return pathlib.Path(tempfile.mkdtemp(prefix=prefix + "-", dir=scratch))


def run(command, directory):
    result = subprocess.run([str(part) for part in command], cwd=directory)
    if result.returncode:
        print(f"Validation failed in {directory}", file=sys.stderr, flush=True)
        raise SystemExit(result.returncode)


def report(standalone, contextual, description):
    print(
        f"{description}: {len(standalone)} standalone examples; "
        f"{len(contextual)} fixture-backed fragments.",
        flush=True,
    )
    for example in contextual:
        print(f"  fixture: {example.location}", flush=True)
