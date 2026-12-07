# Parity checks

The next check starts after the newest "Checked up to" commit. Add a row after each check.

| Date | Checked up to | Fix commits | Notes |
| --- | --- | --- | --- |
| 2026-12-07 | `421f2f8d2f` | `8b9b764695`, `fbd3e87023`, `696d3dc276`, `c68ebc343c` | First pass over all of `rust/`, `go/`, `ui/` and both demos, in T-5dd9c8a9-1520-43c2-ba89-4334a7a0b6e1. Findings, decisions and the conformance proposal are in the [Rust/Go parity log](https://ampcode.com/artifacts/rust-go-parity-log-444ebf09-a0e1-42fd-9c40-9b48b16105d5). The form and schema gaps were fixed in T-38ae2a29-08d1-460c-82a6-d57b037a13ea (`8b9b764695`). The commits from `421f2f8d2f` to `c68ebc343c` landed during the check and haven't been reviewed for parity. |

## Accepted differences

These were decided on purpose. Don't raise them again unless the reason no longer holds.

- **Float formatting in JSON.** Each language prints floats its own way, and the browser reads the same number.
- **Repeater object keys from a hook.** When a hook sets a repeater's value to an object, Go sorts the map's keys, because Go maps have no order, and Rust keeps the object's order. Both sort the keys of a filled object.
- **Callback styles.** Each language writes callbacks the way it normally does (async closures in Rust, functions in Go).
- **Names the language forces.** Examples are `input_type` and `WithInputType`, and `render_using` and `Renderer`. The concept and term stay the same.
- **Go custom fields with the wrong method signature.** Go finds custom fields by interface, so a field whose method has the wrong signature becomes a plain component. `go/AGENTS.md` asks for an interface assertion instead.
- **Route names.** Go names its routes. laravel-rust has no route names and links by handler, so Rust can't.
- **`SelectOption`.** Rust builds options with `SelectOption::new(…).disabled()` and reads them with `value()`, `label()` and `is_disabled()`. Go builds them with `NewSelectOption(value, label)`, sets `Disabled: true` on the literal for a disabled one, and reads the exported fields. Settled in `a894fdae59`.

## Open findings

- Repeater object keys from a hook has no case with separate `rust` and `go` responses. The fixtures' only repeater hook sets a list, so a case needs a hook that sets an object in both fixtures.
