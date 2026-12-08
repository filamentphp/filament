#!/usr/bin/env python3
"""Compiles every ```rust block in laravel-rust/docs against the filament-laravel crate.

Each block becomes the body of a function in a scratch crate that depends on
`laravel-rust/filament`, so a block may be an expression, statements, or items. Blocks
that start with `fn ` are trait-method fragments and are skipped, as are blocks
that use the app's own `crate::` modules, which the scratch crate doesn't have.
Fences tagged other than plain ```rust, such as ```rust,ignore, are listed as
skipped too.

Usage: python3 check-rust-examples.py [docs files...]   (default: every page)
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
    (repo / "laravel-rust/docs").glob("*/*.md")
)

functions, skipped = [], []
for file in files:
    for index, (tag, block) in enumerate(
        re.findall(r"```(rust[^\n]*)\n(.*?)```", file.read_text(), re.S)
    ):
        where = f"{file.relative_to(repo)} block {index + 1}"
        code = re.sub(r"//.*", "", block)
        if tag != "rust" or block.startswith("fn ") or re.search(r"\bcrate::", code):
            skipped.append(where)
            continue
        functions.append(
            f"// {where}\nfn example_{len(functions)}() {{ let _ = {{\n{block}}}; }}"
        )

# Each run gets its own sources, so concurrent runs can't mix; they share one
# target directory, which cargo locks, so builds stay incremental.
crate = pathlib.Path(tempfile.mkdtemp(prefix="filament-laravel-rust-docs-check-"))
target = pathlib.Path(tempfile.gettempdir()) / "filament-laravel-rust-docs-check-target"
(crate / "src").mkdir()
shutil.copy(repo / "laravel-rust/filament/Cargo.lock", crate / "Cargo.lock")
(crate / "rust-toolchain.toml").write_text(
    (repo / "laravel-rust/rust-toolchain.toml").read_text()
)
(crate / "Cargo.toml").write_text(
    f"""[package]
name = "filament-docs-check"
version = "0.0.0"
edition = "2024"

[dependencies]
filament-laravel = {{ path = "{repo / 'laravel-rust/filament'}" }}
laravel = {{ version = "0.2", package = "laravel-rust", default-features = false, features = ["inertia"] }}
serde = {{ version = "1", features = ["derive"] }}
serde_json = "1"
"""
)
(crate / "src/lib.rs").write_text(
    "#![allow(unused, clippy::all)]\n\n" + "\n\n".join(functions) + "\n"
)

print(f"Checking {len(functions)} blocks; skipped {len(skipped)}:")
for where in skipped:
    print(f"  {where}")
sys.stdout.flush()

result = subprocess.run(
    ["cargo", "check", "--quiet", "--target-dir", str(target)], cwd=crate
)
if result.returncode == 0:
    shutil.rmtree(crate)
else:
    print(f"Errors point into {crate / 'src/lib.rs'}; each function names its page.")
sys.exit(result.returncode)
