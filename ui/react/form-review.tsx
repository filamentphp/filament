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
import {
    type EditReview,
    type FormUpdates,
    replacedItems,
} from './form-updates'
import { Icon } from './icon'
import { ModalSurface } from './modal-surface'
import { reviewChoice, ReviewChoices, reviewValue } from './review-choices'
import { Schema } from './schema'
import { componentProps } from './schema-values'
import { useTranslations, type Translate } from './translations'

function labelsFor(
    schema: SchemaComponent[],
    values: Record<string, FormValue>,
    t: Translate,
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
                        : t('filament-forms::review.item', { position }),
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
    const t = useTranslations()
    const heading = useRef<HTMLHeadingElement>(null)
    const trigger = useRef<HTMLButtonElement>(null)
    const description = useId()
    const labels = labelsFor(schema, values, t)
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
            {remaining
                ? t('filament-forms::review.progress.remaining', {
                      count: remaining,
                  })
                : t('filament-forms::review.progress.ready')}
        </Badge>
    )
    const comparisons = fields.map(
        ({ path, draft, saved }): BuiltInSchemaComponent => {
            const label = labels.get(path)
            const draftText = reviewValue(draft, t)
            const savedText = reviewValue(saved, t)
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
                reviewValue(ownValue(original, path), t)
            return reviewChoice({
                name: path,
                label:
                    label?.join(' › ') ??
                    t('filament-forms::review.changed_field'),
                hint: before
                    ? t('filament-forms::review.original', { value: before })
                    : null,
                disabled,
                options: [
                    {
                        value: 'draft',
                        label: t('filament-forms::review.options.draft'),
                    },
                    {
                        value: 'saved',
                        label: t('filament-forms::review.options.saved'),
                    },
                ],
                descriptions: compare
                    ? { draft: draftText, saved: savedText }
                    : {},
            })
        },
    )
    const footer: BuiltInSchemaComponent[] = [
        {
            type: 'button',
            key: 'footer.cancel',
            props: {
                label: t('filament-actions::modal.actions.cancel.label'),
                modalLabel: 'cancel',
                close: true,
            },
        },
    ]
    if (retryLabel)
        footer.unshift({
            type: 'button',
            key: 'footer.submit',
            props: {
                label: t('filament-actions::modal.actions.confirm.label'),
                modalLabel: 'submit',
                submit: true,
                disabled: remaining > 0,
            },
        })

    const changed = again
        ? t('filament-forms::review.changed_again.heading')
        : t('filament-forms::review.changed.heading')
    let title = changed
    let guidance = t('filament-forms::review.check_edits')
    if (reason) {
        title =
            reason === 'structure'
                ? t('filament-forms::review.compare.heading')
                : t('filament-forms::review.reload.heading')
        guidance = t('filament-forms::review.compare.description')
    } else if (refilled) {
        title = t('filament-forms::review.refilled.heading')
        guidance = fields.length
            ? t('filament-forms::review.refilled.select_value')
            : t('filament-forms::review.refilled.save_again')
    } else if (remaining) {
        title = t('filament-forms::review.remaining.heading', {
            count: remaining,
        })
        guidance = t('filament-forms::review.remaining.description')
    } else if (fields.length) {
        title = t('filament-forms::review.chosen.heading')
        guidance = t('filament-forms::review.chosen.description')
    }

    const dialog = hasDialog && (
        <ModalSurface
            open={open}
            pending={disabled}
            onOpenChange={onOpenChange}
            trigger={
                <Button type="button" color="gray" ref={trigger}>
                    {t('filament-forms::review.actions.review.label')}
                </Button>
            }
            finalFocus={() => trigger.current}
            props={{
                heading: changed,
                description: again
                    ? t('filament-forms::review.changed_again.description')
                    : t('filament-forms::review.changed.description'),
                width: '5xl',
                stickyHeader: true,
                stickyFooter: true,
                autofocus: false,
                cancelActionLabel: t(
                    'filament-forms::review.actions.back.label',
                ),
                submitActionLabel:
                    retryLabel ??
                    t(
                        'filament-panels::resources/pages/edit-record.form.actions.save.label',
                    ),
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
        <ReviewChoices
            choices={choices}
            disabled={disabled}
            choose={(path, choice) => {
                if (choice === 'draft' || choice === 'saved')
                    choose(path, choice)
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
                                    ? t(
                                          'filament-forms::review.refilled.saved',
                                          {
                                              guidance,
                                          },
                                      )
                                    : t('filament-forms::review.not_saved', {
                                          guidance,
                                      })}
                            </bdi>
                        </p>
                    </div>
                    {dialog || progress}
                </div>
                {!hasDialog && <Schema schema={comparisons} unwrapped />}
            </div>
        </ReviewChoices>
    )
}
