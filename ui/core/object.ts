/** Reads a dictionary's own value, treating inherited names as absent. */
export function ownValue<Value>(
    values: Record<string, Value>,
    name: string,
): Value | undefined {
    return Object.hasOwn(values, name) ? values[name] : undefined
}

/** A field's validation messages, from one message, a list, or none. */
export function validationMessages(
    error: string | string[] | undefined,
): string[] {
    return error === undefined ? [] : [error].flat()
}
