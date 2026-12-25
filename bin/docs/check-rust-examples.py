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
from examples import examples, files, fixtures, named_example, report, repository, run, workspace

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
laravel = {{ version = "0.5", package = "laravel-rust", default-features = false, features = ["inertia", "database-sqlite"] }}
serde = {{ version = "1", features = ["derive"] }}
serde_json = "1"
''')


origins = {}
quickstart = "laravel-rust/docs/01-introduction/03-quickstart.md"
fields = "laravel-rust/docs/04-forms/06-custom-fields.md"
custom_field = named_example(fields, "rust", "impl Field for Rating")


def write(filename, example, source):
    (directory / "src" / filename).write_text(source)
    origins[filename] = example


for filename, declaration in {
    "panel.rs": "pub fn panel",
    "settings.rs": "pub struct Settings",
    "page.rs": "pub fn page",
}.items():
    example = named_example(quickstart, "rust", declaration)
    write(filename, example, example.source)

attributes = named_example("laravel-rust/docs/08-resources/03-attributes.md", "rust", "pub enum OrderAttribute")
write("attributes.rs", attributes, attributes.source)
shutil.copy(fixtures / "models.rs", directory / "src")
shutil.copy(fixtures / "rust-billing.rs", directory / "src")
modules = ['''#![allow(unused)]
// The plugin crate of the plugins guide, which its app examples import as `acme_billing`.
extern crate self as acme_billing;
include!("rust-billing.rs");
mod attributes;
mod models;
mod settings;
mod filament {
    pub mod pages { pub mod settings { include!("page.rs"); } }
    include!("panel.rs");
}''']
standalone, contextual = [], []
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
        for name in ("SyncProject",):
            if re.search(rf"\b{name}\b", source) and not re.search(rf"^struct {name}\b", source, re.M):
                source = named_example(path, "rust", f"struct {name}").source + "\n" + source
                # Both examples may import the same names.
                seen = set()
                lines = []
                for line in source.splitlines():
                    if line.startswith("use ") and line in seen:
                        continue
                    seen.add(line)
                    lines.append(line)
                source = "\n".join(lines)
        if source.startswith("impl Rating {"):
            source = custom_field.source + "\n" + source
            contextual.append(example)
        elif method := re.match(r"fn (props|validate_state|validate)\b", source):
            # Let Rust skip the original method rather than parsing its body here.
            base = custom_field.source
            if method[1] == "props":
                base = re.sub(r"\bfn props\b", "#[cfg(any())]\nfn props", base)
            source = base.replace("impl Field for Rating {", "impl Field for Rating {\n" + source)
            if source == base:
                raise SystemExit(f"{custom_field.location}: expected impl Field for Rating {{")
            contextual.append(example)
        elif "crate::" in source:
            contextual.append(example)
        else:
            standalone.append(example)
        name = f"example_{len(modules)}"
        write(name + ".rs", example, "fn check() { let _ = {\n" + source + "\n}; }")
        modules.append(f"mod {name};")

(directory / "src/lib.rs").write_text("\n".join(modules))
report(standalone, contextual, "Rust compilation")
run(
    ["cargo", "check", "--quiet", "--target-dir", repository / "laravel-rust/target"],
    directory,
    origins,
)
