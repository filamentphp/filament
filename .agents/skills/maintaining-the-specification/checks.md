# Specification checks

The next check starts after the newest "Checked up to" commit. Add a row after each check.

| Date | Checked up to | Spec commits | Notes |
| --- | --- | --- | --- |
| 2026-12-06 | `66873bb1c0` | `421f2f8d2f`, `f4d3acface`, `aad9161eb9` | First pass over all of `rust/`, `go/` and `ui/`, in T-150e2842-4ebc-4c73-a5f4-d83b1a95185b. Proposals, sources and oracle findings are in the [Specification checks](https://ampcode.com/artifacts/specification-checks-3a01b568-f2bc-4c5b-8bf7-e47ab1fe7c14) document. |
| 2026-12-07 | `66873bb1c0` | `a282f699e6` | Not a full check: folded in work recommended at the first pass once it landed. Dynamic configuration now covers every setting without side effects (`9720cb9c12`), and shared test cases moved from future scope into the shared frontend boundary (`c68ebc343c`). The commits after `66873bb1c0` haven't otherwise been reviewed for the spec. |

## Decisions

These were decided on purpose. Don't raise them again unless the reason no longer holds.

- **Hidden and disabled fields** are left out of submission by default, and applications can opt them in (Dan). A disabled field keeps its server-side value even when opted in. A hidden field that opts in submits the browser's value, because Rust and Go keep no server state between requests to fall back on; hiding isn't authorization, and write access covers forged values.
- **Request mechanics stay out**: ordering, "innermost first", which reaction runs after the structure changes, and when one response replaces another. The spec keeps the guarantees they serve: reactions run on the server, containers react after their fields, outdated responses never win, and edits made while waiting are kept.
- **Configuration checks at startup** are developer tooling, not a capability, so the spec leaves them out (Dan).
- **Container reactions after their fields** differ from PHP on purpose, and the README's Decision/Reason table records why.
- **One source for frontend types** is met by `ui/core/contract.ts`, with a JSON Schema generated from it that both implementations test against (`conformance/`). The spec doesn't require Rust or Go types to be generated.

## Open items

- Since `66873bb1c0`, the full check hasn't covered: request limits on repeated items and forms (`9b4df5e0e6`, `9110f2f000`), the required mark announced on a legend and a cap on server-search select values (`a894fdae59`), and the other commits in `git log 66873bb1c0..origin/5.x -- rust go ui conformance`.
