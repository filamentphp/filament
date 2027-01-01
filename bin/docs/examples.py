"""Shared discovery and diagnostics for Neo documentation example checks."""

import atexit
import dataclasses
import pathlib
import re
import subprocess
import sys
import tempfile

sys.dont_write_bytecode = True
repository = pathlib.Path(__file__).resolve().parents[2]
fixtures = pathlib.Path(__file__).resolve().parent / "fixtures"


@dataclasses.dataclass
class Example:
    path: pathlib.Path
    line: int
    tag: str
    source: str

    @property
    def location(self):
        path = self.path.relative_to(repository) if self.path.is_relative_to(repository) else self.path
        return f"{path}:{self.line}"


def named_example(path, tag, declaration):
    """Select a documented dependency by its declaration, never its fence number."""
    matches = [
        example for example in examples(repository / path)
        if example.tag == tag and re.search(rf"^{declaration}\b", example.source, re.M)
    ]
    if len(matches) != 1:
        locations = ", ".join(example.location for example in matches) or "none"
        raise SystemExit(f"{path}: expected one {tag} example declaring {declaration}; found {locations}")
    return matches[0]


def files(areas):
    if sys.argv[1:]:
        return [pathlib.Path(argument).resolve() for argument in sys.argv[1:]]
    paths = set()
    for area in areas:
        directory = repository / area
        paths.update((directory / "docs").rglob("*.md"))
        paths.update(directory.glob("README.md"))
        paths.update((directory / "filament").glob("README.md"))
        paths.update(directory.glob("*-plugin/README.md"))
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
    if not path.is_file():
        raise SystemExit(f"{path}: example source not found")
    text = path.read_text()
    if path.suffix != ".md":
        # Preserve line numbers while removing rustdoc / JSDoc / PHPDoc markers.
        text = re.sub(r"(?m)^[ \t]*(?:///!?|\*|//) ?", "", text)
    pattern = r"(?m)^([ \t]*)(`{3,}|~{3,})([^\n]*)\n(.*?)^\1\2[ \t]*$"
    for match in re.finditer(pattern, text, re.S):
        yield Example(
            path, text.count("\n", 0, match.start()) + 2, match[3].strip(), match[4]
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
    # Keep the directory alive for the script, cleaning up on failure too.
    directory = tempfile.TemporaryDirectory(prefix=prefix + "-")
    atexit.register(directory.cleanup)
    return pathlib.Path(directory.name)


def run(command, directory, origins=None):
    result = subprocess.run([str(part) for part in command], cwd=directory, capture_output=True, text=True)
    if result.returncode:
        output = result.stdout + result.stderr
        for filename, example in (origins or {}).items():
            if filename in output:
                print(f"{example.location}: {filename}", file=sys.stderr)
        print(output, file=sys.stderr, end="")
        raise SystemExit(result.returncode)


def report(standalone, contextual, description):
    print(
        f"{description}: {len(standalone)} standalone examples; "
        f"{len(contextual)} fixture-backed fragments.",
        flush=True,
    )
    for example in contextual:
        print(f"  fixture: {example.location}", flush=True)
