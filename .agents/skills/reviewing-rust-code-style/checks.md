# Rust code style checks

The next check starts from the newest row's two "checked up to" commits. Add a row after each check.

| Date | Filament checked up to | Laravel Rust checked up to | Style commits | Notes |
| --- | --- | --- | --- | --- |
| 2026-12-07 | `35b62096da` | `73866f4` | `8861fa3c58`, `f68e068a07`, and the commits that added these skills and applied them to new code | First passes over all of `rust/`, in T-22ecbb3f-6826-4e9e-aaa5-5cec43b4c7ad. Proposals and the Laravel evidence are in the [code style review](https://ampcode.com/artifacts/code-style-review-filament-rust-go-and-ui-1ddd132b-7324-4cff-9675-38e8e3f09cdf). Laravel Rust's #944 readability pass set most of the rules. |

## Rejected Laravel choices

These were considered and rejected. Don't propose them again unless Laravel's reasons change.

- **`...` at the end of every `//` comment line.** It reads like cut-off text.
- **`tests/support/`.** Ours is `tests/common/`, the Rust Book's name, and renaming it gains nothing.
- **Sealed `*Internals` traits for framework-only members.** That is public API shape, not internal style.
