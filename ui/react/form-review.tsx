import { Radio, RadioGroup, RadioIndicator } from '@ui-sdk/react/radio'
import { useEffect, useId, useRef } from 'react'
import { flushSync } from 'react-dom'

import type { FormValue, SchemaComponent } from '../core/contract'
import { evaluate } from '../core/expression'
import { ownValue } from '../core/object'
import { Badge } from './badge'
import { Button } from './button'
import {
    type EditReview,
    type FormUpdates,
    replacedItems,
} from './form-updates'
import { Icon } from './icon'
import { Modal } from './modal'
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
    const comparisons = fields.length > 0 && (
        <div className="fi-fo-review-fields">
            {fields.map(({ path, draft, saved, choice }, index) => {
                const label = labels.get(path)
                const options = { draft: display(draft), saved: display(saved) }
                const compare =
                    label &&
                    !refilled &&
                    draft !== undefined &&
                    saved !== undefined &&
                    options.draft !== undefined &&
                    options.saved !== undefined
                const before =
                    compare &&
                    Object.hasOwn(original, path) &&
                    !replaced.some((prefix) => path.startsWith(prefix)) &&
                    display(ownValue(original, path))
                const title = label ?? ['Changed field']
                const originalId = `${description}-original-${index}`
                return (
                    <div key={path} className="fi-fo-review-field">
                        <div className="fi-fo-review-label">
                            <span dir="auto">
                                {title.length > 1 && (
                                    <small>
                                        {title.slice(0, -1).join(' › ')} ›{' '}
                                    </small>
                                )}
                                {title.at(-1)}
                            </span>
                            {before && (
                                <small id={originalId}>
                                    <bdi>
                                        Originally: <bdi>{before}</bdi>
                                    </bdi>
                                </small>
                            )}
                        </div>
                        <RadioGroup
                            aria-label={title.join(' › ')}
                            aria-describedby={before ? originalId : undefined}
                            className="fi-fo-review-options"
                            value={choice ?? null}
                            disabled={disabled}
                            onValueChange={(value) => {
                                if (value === 'draft' || value === 'saved')
                                    choose(path, value)
                            }}
                        >
                            {(['draft', 'saved'] as const).map((option) => (
                                <label key={option}>
                                    <Radio
                                        value={option}
                                        className="fi-fo-review-radio"
                                    >
                                        <RadioIndicator />
                                    </Radio>
                                    <span>
                                        <span className="fi-fo-review-source">
                                            {option === 'draft'
                                                ? 'Your draft'
                                                : 'Saved version'}
                                        </span>
                                        {compare && (
                                            <bdi>{options[option]}</bdi>
                                        )}
                                    </span>
                                </label>
                            ))}
                        </RadioGroup>
                    </div>
                )
            })}
        </div>
    )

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

    return (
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
                {hasDialog ? (
                    <Modal
                        open={open}
                        disabled={disabled}
                        onOpenChange={onOpenChange}
                        trigger={
                            <Button type="button" color="gray" ref={trigger}>
                                Review changes
                            </Button>
                        }
                        finalFocus={() => trigger.current}
                        heading={changed}
                        description={
                            again
                                ? 'Nothing was saved. Review the latest changes. We kept the choices that still apply.'
                                : 'Nothing was saved. Choose a value for each field. Your other edits will be kept.'
                        }
                        afterHeader={progress}
                        width="5xl"
                        stickyHeader
                        stickyFooter
                        closeButton
                    >
                        {comparisons}
                        <div className="fi-modal-footer">
                            <Button
                                type="button"
                                color="gray"
                                onClick={() => onOpenChange(false)}
                            >
                                Back to form
                            </Button>
                            {retryLabel && (
                                <Button
                                    type="button"
                                    disabled={disabled || remaining > 0}
                                    onClick={() => {
                                        // Restore focus before validation or another dialog takes over.
                                        flushSync(() => onOpenChange(false))
                                        onRetry()
                                    }}
                                >
                                    {retryLabel}
                                </Button>
                            )}
                        </div>
                    </Modal>
                ) : (
                    progress
                )}
            </div>
            {!hasDialog && comparisons}
        </div>
    )
}
