# UI code style checks

The next check starts after the newest "Checked up to" commit. Add a row after each check.

| Date | Checked up to | Style commits | Notes |
| --- | --- | --- | --- |
| 2026-12-07 | `35b62096da` | `8861fa3c58`, `f68e068a07`, and the commits that added these skills and applied them to new code | First passes over all of `ui/` and the demos' frontend files, in T-22ecbb3f-6826-4e9e-aaa5-5cec43b4c7ad. Proposals are in the [code style review](https://ampcode.com/artifacts/code-style-review-filament-rust-go-and-ui-1ddd132b-7324-4cff-9675-38e8e3f09cdf). `RepeaterField` still reads the form directly instead of through `useField()`; it holds item keys rather than one value, so that wasn't changed. |
