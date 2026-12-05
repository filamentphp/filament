import type { FormValue } from '../core/contract'

/**
 * The form's values after a save: the server's value for each field the user
 * left alone while the save ran, and the user's own value for each field they
 * edited meanwhile, which `submitted` no longer matches.
 */
export function mergeSavedState(
    current: Record<string, FormValue>,
    submitted: Record<string, FormValue>,
    saved: Record<string, FormValue>,
): Record<string, FormValue> {
    const merged = { ...current }

    for (const [name, value] of Object.entries(saved)) {
        if (sameValue(current[name], submitted[name])) {
            merged[name] = value
        }
    }

    return merged
}

function sameValue(
    left: FormValue | undefined,
    right: FormValue | undefined,
): boolean {
    if (Array.isArray(left) && Array.isArray(right)) {
        return (
            left.length === right.length &&
            left.every((item, index) => item === right[index])
        )
    }

    return left === right
}
