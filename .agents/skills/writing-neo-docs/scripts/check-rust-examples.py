#!/usr/bin/env python3
"""Compile Rust guides and READMEs, assembling application and trait fragments.

Source rustdoc, including `compile_fail`, is already tested by bin/check's
`cargo test --locked --all-features`; do not duplicate that test here.
Usage: python3 check-rust-examples.py [files...]
"""

import re
import shutil
import sys

sys.dont_write_bytecode = True
from examples import examples, files, fixtures, report, repository, run, workspace

directory = workspace("rust")
(directory / "src").mkdir()
shutil.copy(repository / "laravel-rust/filament/Cargo.lock", directory / "Cargo.lock")
shutil.copy(
    repository / "laravel-rust/rust-toolchain.toml", directory / "rust-toolchain.toml"
)
# Share dependency artifacts without reusing another generated package's result.
(directory / "Cargo.toml").write_text(f'''[package]
name = "filament-docs-check-{directory.name}"
version = "0.0.0"
edition = "2024"

[dependencies]
filament-laravel = {{ path = "{repository / "laravel-rust/filament"}", features = ["database"] }}
laravel = {{ version = "0.2", package = "laravel-rust", default-features = false, features = ["inertia", "database-sqlite"] }}
serde = {{ version = "1", features = ["derive"] }}
serde_json = "1"
''')


def page_blocks(relative):
    return list(examples(repository / "laravel-rust/docs" / relative))


quickstart = page_blocks("01-introduction/03-quickstart.md")
quickstart = [example.source for example in quickstart if example.tag == "rust"]
custom_field = next(
    example.source
    for example in page_blocks("04-forms/06-custom-fields.md")
    if example.tag == "rust"
)

# Real documented modules are linked together, not replaced by signature stubs.
application = "\n".join(
    [
        "mod models {\n" + (fixtures / "models.rs").read_text() + "\n}",
        "mod settings {\n" + quickstart[1] + "\n}",
        "mod filament { pub mod pages { pub mod settings {\n"
        + quickstart[2]
        + "\n}}\n"
        + quickstart[0]
        + "\n}",
    ]
)
standalone, contextual, functions = [], [], []
for path in files(["laravel-rust"]):
    if path.suffix == ".rs":
        if sys.argv[1:]:
            raise SystemExit(
                "Source examples use native rustdoc: run cargo test --locked --all-features --doc in laravel-rust/filament."
            )
        continue  # Native rustdoc owns source examples and their fence semantics.
    for example in examples(path):
        if not example.tag.startswith("rust"):
            continue
        if example.tag != "rust":
            raise SystemExit(
                f"{example.location}: unsupported guide fence {example.tag!r}; add explicit validation"
            )
        source = example.source
        if source.startswith("fn "):
            name = re.match(r"fn (\w+)", source)[1]
            # Replace one method in the documented Field implementation.
            start = custom_field.find("    fn " + name)
            if start >= 0:
                opening = custom_field.index("{", start)
                depth, end = 1, opening + 1
                while depth:
                    depth += (custom_field[end] == "{") - (custom_field[end] == "}")
                    end += 1
                source = custom_field[:start] + source + custom_field[end:]
            else:
                source = custom_field.replace(
                    "impl Field for Rating {", "impl Field for Rating {\n" + source
                )
            contextual.append(example)
        elif "crate::" in source:
            contextual.append(example)
        else:
            standalone.append(example)
        functions.append(
            f"// {example.location}\nmod example_{len(functions)} {{ fn check() {{ let _ = {{\n{source}\n}}; }} }}"
        )

(directory / "src/lib.rs").write_text(
    "#![allow(unused)]\n" + application + "\n" + "\n".join(functions)
)
report(standalone, contextual, "Rust compilation")
run(
    ["cargo", "check", "--quiet", "--target-dir", repository / "laravel-rust/target"],
    directory,
)
shutil.rmtree(directory)
