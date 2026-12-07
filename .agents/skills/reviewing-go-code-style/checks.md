# Go code style checks

The next check starts from the newest row's two "checked up to" commits. Add a row after each check.

| Date | Filament checked up to | Laravel Go checked up to | Style commits | Notes |
| --- | --- | --- | --- | --- |
| 2026-12-07 | `35b62096da` | `7e15956` | `8861fa3c58`, `f68e068a07`, and the commits that added these skills and applied them to new code | First passes over all of `go/`, in T-22ecbb3f-6826-4e9e-aaa5-5cec43b4c7ad. Proposals and the Laravel evidence are in the [code style review](https://ampcode.com/artifacts/code-style-review-filament-rust-go-and-ui-1ddd132b-7324-4cff-9675-38e8e3f09cdf). Laravel Go's elegance pass (#524) set most of the rules. |

## Rejected Laravel choices

These were considered and rejected. Don't propose them again unless Laravel's reasons change.

- **A `pkg:` prefix on inner errors as well as outer ones.** Laravel Go adds `filament:` itself to errors a package returns from `Register`, so startup problems carry no prefix of their own; errors from requests keep `filament:`.
- **Functional options or `Options` structs for configuration.** Builders with `WithX` methods are public API shape, not internal style.
