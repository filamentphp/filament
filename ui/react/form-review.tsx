import { useEffect, useId, useRef } from 'react'
import { flushSync } from 'react-dom'

import type {
    BuiltInSchemaComponent,
    FormValue,
    SchemaComponent,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { ownValue } from '../core/object'
import { Badge } from './badge'
import { Button } from './button'
import { FormContext, LocalFieldContext } from './form'
import {
    type EditReview,
    type FormUpdates,
    replacedItems,
} from './form-updates'
import { Icon } from './icon'
import { ModalSurface } from './modal-surface'
import type { RadioCardsProps } from './radio-cards'
import { Schema } from './schema'
import { componentProps } from './schema-values'

function labelsFor(
    schema: SchemaComponent[],
    values: Record<string, FormValue>,
) {
    const labels = new Map<string, string[]>()
    const collect = (nodes: SchemaComponent[], context: string[]) => {
        let position = 0
        for (const node of nodes) {
            if (
                node.hidden ||
                (node.hiddenWhen && evaluate(node.hiddenWhen, values))
            )
                continue
            const { name, label, item, heading } = componentProps(node, values)
            let parts = context
            if (typeof item === 'string') {
                position++
                parts = [
                    ...parts,
                    typeof label === 'string' && label
                        ? label
                        : `Item ${position}`,
                ]
            } else if (
                typeof name === 'string' &&
                typeof label === 'string' &&
                label
            ) {
                parts = [...parts, label]
                labels.set(name, parts)
            } else if (typeof heading === 'string' && heading) {
                parts = [...parts, heading]
            }
            if (node.schema) collect(node.schema, parts)
        }
    }
    collect(schema, [])
    return labels
}

function display(value?: FormValue) {
    if (value === undefined) return <em>Not set</em>
    if (value === null) return <em>No value</em>
    if (value === '') return <em>Empty text</em>
    if (typeof value !== 'object') return String(value)
}

export function FormReview({
    review: { fields, reason, again, refilled },
    values,
    original,
    schema,
    disabled,
    canFocus,
    open,
    onOpenChange,
    retryLabel,
    onRetry,
    choose,
}: {
    review: EditReview
    values: Record<string, FormValue>
    original: Record<string, FormValue>
    schema: SchemaComponent[]
    disabled: boolean
    canFocus: () => boolean
    open: boolean
    onOpenChange: (open: boolean) => void
    retryLabel?: string
    onRetry: () => void
    choose: FormUpdates['choose']
}) {
    const heading = useRef<HTMLHeadingElement>(null)
    const trigger = useRef<HTMLButtonElement>(null)
    const description = useId()
    const labels = labelsFor(schema, values)
    const replaced = replacedItems(original, values, schema)
    const remaining = fields.filter((field) => !field.choice).length
    const hasDialog = !refilled && fields.length > 0

    useEffect(() => {
        if (
            !hasDialog &&
            !disabled &&
            (reason || remaining || !fields.length) &&
            canFocus() &&
            !document.activeElement?.matches(
                'input, textarea, [contenteditable]',
            )
        )
            heading.current?.focus()
    }, [disabled])

    const progress = fields.length > 0 && (
        <Badge
            role="status"
            dir="auto"
            color={remaining ? 'warning' : 'success'}
        >
            {remaining ? `${remaining} to review` : 'Ready to save'}
        </Badge>
    )
    const comparisons = fields.map(({ path, draft, saved }) => {
        const label = labels.get(path)
        const draftText = display(draft)
        const savedText = display(saved)
        const compare =
            label &&
            !refilled &&
            draft !== undefined &&
            saved !== undefined &&
            draftText !== undefined &&
            savedText !== undefined
        const before =
            compare &&
            Object.hasOwn(original, path) &&
            !replaced.some((prefix) => path.startsWith(prefix)) &&
            display(ownValue(original, path))
        return {
            type: 'filament::review-radio-cards',
            key: path,
            props: {
                name: path,
                label: label?.at(-1) ?? 'Changed field',
                prefix:
                    label && label.length > 1
                        ? `${label.slice(0, -1).join(' › ')} › `
                        : undefined,
                hint: before && (
                    <bdi>
                        Originally: <bdi>{before}</bdi>
                    </bdi>
                ),
                disabled,
                options: [
                    {
                        value: 'draft',
                        label: 'Your draft',
                        description: compare && draftText,
                    },
                    {
                        value: 'saved',
                        label: 'Saved version',
                        description: compare && savedText,
                    },
                ],
            } satisfies RadioCardsProps,
        }
    })
    const footer: BuiltInSchemaComponent[] = [
        {
            type: 'button',
            key: 'footer.cancel',
            props: { label: 'Cancel', modalLabel: 'cancel', close: true },
        },
    ]
    if (retryLabel)
        footer.push({
            type: 'button',
            key: 'footer.submit',
            props: {
                label: 'Confirm',
                modalLabel: 'submit',
                submit: true,
                disabled: remaining > 0,
            },
        })

    const changed = again
        ? 'This record changed again'
        : 'This record changed while you were editing'
    let title = changed
    let guidance = 'Save again to check your latest edits.'
    if (reason) {
        title =
            reason === 'structure'
                ? 'Compare your draft with the latest version'
                : 'This form needs to be reloaded'
        guidance =
            'Open the latest version in a new tab and compare it with this draft. Reapply the changes you want to keep there.'
    } else if (refilled) {
        title = 'You made more changes while saving'
        guidance = fields.length
            ? 'Select a value to see it in the form before saving again.'
            : 'Save again to keep your latest edits.'
    } else if (remaining) {
        title =
            remaining === 1
                ? '1 field left to review'
                : `${remaining} fields left to review`
        guidance = 'Your draft and choices are still here.'
    } else if (fields.length) {
        title = 'Choices made'
        guidance =
            'Your choices will apply when you save. Editing a field resets its choice.'
    }

    const dialog = hasDialog && (
        <ModalSurface
            open={open}
            pending={disabled}
            onOpenChange={onOpenChange}
            trigger={
                <Button type="button" color="gray" ref={trigger}>
                    Review changes
                </Button>
            }
            finalFocus={() => trigger.current}
            props={{
                heading: changed,
                description: again
                    ? 'Nothing was saved. Review the latest changes. We kept the choices that still apply.'
                    : 'Nothing was saved. Choose a value for each field. Your other edits will be kept.',
                width: '5xl',
                stickyHeader: true,
                stickyFooter: true,
                autofocus: false,
                cancelActionLabel: 'Back to form',
                submitActionLabel: retryLabel ?? 'Save changes',
            }}
            afterHeader={progress}
            contentClassName="fi-fo-review-fields"
            content={{
                schemaLayout: { gap: 'none' },
                schema: [
                    ...comparisons,
                    {
                        type: 'slot',
                        key: 'footer',
                        props: { slot: 'footer' },
                        schemaLayout: { alignment: 'end', gap: 'compact' },
                        schema: footer,
                    },
                ],
            }}
            modalActions={{
                applyForm: null,
                close: () => {
                    onOpenChange(false)
                    return true
                },
                submit: async () => {
                    // Restore focus before validation or another dialog takes over.
                    flushSync(() => onOpenChange(false))
                    onRetry()
                },
            }}
        />
    )

    const choices = Object.fromEntries(
        fields.map(({ path, choice }) => [path, choice ?? null]),
    )

    return (
        <FormContext.Provider value={null}>
            <LocalFieldContext.Provider
                value={{
                    componentKey: 'review',
                    submitting: disabled,
                    values: choices,
                    shownValues: choices,
                    errors: {},
                    setValue: (path, choice) => {
                        if (choice === 'draft' || choice === 'saved')
                            choose(path, choice)
                        return undefined
                    },
                }}
            >
                <div className="fi-fo-review">
                    <div className="fi-fo-review-header">
                        <Icon alias="forms::review" size="lg" />
                        <div>
                            <h2
                                tabIndex={-1}
                                ref={heading}
                                aria-describedby={description}
                            >
                                <bdi>{title}</bdi>
                            </h2>
                            <p
                                id={description}
                                role={hasDialog && open ? undefined : 'status'}
                            >
                                <bdi>
                                    {refilled
                                        ? 'Your earlier changes were saved. Your latest edits are still here. '
                                        : 'Nothing was saved. '}
                                    {guidance}
                                </bdi>
                            </p>
                        </div>
                        {dialog || progress}
                    </div>
                    {!hasDialog && <Schema schema={comparisons} unwrapped />}
                </div>
            </LocalFieldContext.Provider>
        </FormContext.Provider>
    )
}
