import { Radio, RadioGroup, RadioIndicator } from '@ui-sdk/react/radio'
import { useEffect, useId, useRef } from 'react'

import type { FormValue, SchemaComponent } from '../core/contract'
import { evaluate } from '../core/expression'
import { ownValue } from '../core/object'
import { Badge } from './badge'
import {
    type EditReview,
    type FormUpdates,
    replacedItems,
} from './form-updates'
import { Icon } from './icon'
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
    if (value === undefined) return 'Not set'
    if (value === null) return 'No value'
    if (value === '') return 'Empty text'
    if (typeof value !== 'object') return String(value)
}

export function FormReview({
    review: { fields, reason, again, refilled },
    values,
    original,
    schema,
    disabled,
    choose,
}: {
    review: EditReview
    values: Record<string, FormValue>
    original: Record<string, FormValue>
    schema: SchemaComponent[]
    disabled: boolean
    choose: FormUpdates['choose']
}) {
    const heading = useRef<HTMLHeadingElement>(null)
    const description = useId()
    const labels = labelsFor(schema, values)
    const replaced = replacedItems(original, values, schema)
    const remaining = fields.filter((field) => !field.choice).length

    useEffect(() => {
        if (
            !disabled &&
            (reason || remaining || !fields.length) &&
            !document.activeElement?.matches(
                'input, textarea, [contenteditable]',
            )
        )
            heading.current?.focus()
    }, [disabled])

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
                        {reason === 'structure'
                            ? 'Compare your draft with the latest version'
                            : reason === 'reload'
                              ? 'This form needs to be reloaded'
                              : refilled
                                ? 'You made more changes while saving'
                                : again
                                  ? 'This record changed again'
                                  : 'This record changed while you were editing'}
                    </h2>
                    <p
                        id={description}
                        role={refilled && !fields.length ? 'status' : undefined}
                    >
                        <bdi>
                            {refilled
                                ? 'Your earlier changes were saved. Your latest edits are still here. '
                                : 'Nothing was saved. '}
                            {reason
                                ? 'Open the latest version in a new tab and compare it with this draft. Reapply the changes you want to keep there.'
                                : refilled && !fields.length
                                  ? 'Save again to keep your latest edits.'
                                  : refilled
                                    ? 'Select a value to see it in the form before saving again.'
                                    : fields.length
                                      ? 'Choose which values to keep. Your other edits are still here.'
                                      : 'Save again to check your latest edits.'}
                        </bdi>
                    </p>
                </div>
                {fields.length > 0 && (
                    <Badge
                        role="status"
                        dir="auto"
                        color={remaining ? 'warning' : 'success'}
                    >
                        {remaining ? `${remaining} to review` : 'Ready to save'}
                    </Badge>
                )}
            </div>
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
                            {title.length > 1 && (
                                <small>{title.slice(0, -1).join(' › ')}</small>
                            )}
                            {title.at(-1)}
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
}
