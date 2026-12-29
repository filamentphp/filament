import type { InvalidEvent } from 'react'

import type { FormValue } from '../core/contract'
import { ownValue } from '../core/object'
import { formElements } from './form'

type FieldErrors = Record<string, string | string[]>

export function fieldErrors(
    messages: Record<string, string | string[] | FieldErrors>,
) {
    const fields: FieldErrors = Object.create(null)
    for (const [name, error] of Object.entries(messages)) {
        if (typeof error === 'string' || Array.isArray(error))
            fields[name] = error
        else Object.assign(fields, error)
    }
    return fields
}

export function submittedValues(
    form: HTMLFormElement,
    values: Record<string, FormValue>,
) {
    // Keep flat state paths and typed values, but read text from the controls
    // because the browser may have autofilled them outside React.
    const data: Record<string, FormValue> = Object.create(null)
    for (const [name, text] of new FormData(form)) {
        if (typeof text !== 'string') continue
        const value = ownValue(values, name)
        data[name] =
            value === undefined ||
            typeof value === 'string' ||
            (value === null && text !== '')
                ? text
                : value
    }
    for (const input of formElements<HTMLInputElement>(
        form,
        'input[type="checkbox"][name]:enabled',
    )) {
        data[input.name] = input.checked
    }
    // Removing the last selection also removes its last named input.
    for (const field of formElements(form, '[data-fi-empty-multiple]')) {
        data[field.getAttribute('data-fi-empty-multiple')!] = []
    }
    return data
}

export function revealInvalidControl(event: InvalidEvent<HTMLFormElement>) {
    const form = event.currentTarget
    const field = event.target
    if (!(
        field instanceof HTMLInputElement ||
        field instanceof HTMLSelectElement ||
        field instanceof HTMLTextAreaElement
    ))
        return

    // Prefer an invalid control in the open panel. A later error must not switch it away.
    const invalid = formElements(
        form,
        'input:invalid, select:invalid, textarea:invalid',
    )
    const first =
        [...invalid].find(
            (control) => !control.closest('[data-fi-schema-panel][hidden]'),
        ) ?? invalid[0]
    if (field !== first) {
        event.preventDefault()
        return
    }
    const reveals: Promise<void>[] = []
    field.dispatchEvent(
        new CustomEvent('filament:reveal', { bubbles: true, detail: reveals }),
    )
    if (!reveals.length) return
    event.preventDefault()
    const focused = field.ownerDocument.activeElement
    void Promise.all(reveals).then(() => {
        if (
            field.isConnected &&
            field.form === form &&
            field.matches(':invalid') &&
            !field.closest('[data-fi-schema-panel][hidden]') &&
            field.ownerDocument.activeElement === focused
        )
            field.reportValidity()
    })
}
