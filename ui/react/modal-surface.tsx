import {
    useLayoutEffect,
    useMemo,
    useRef,
    type ReactElement,
    type ReactNode,
} from 'react'

import type {
    ModalProps,
    ModalSurfaceDefinition,
    SurfaceContent,
} from '../core/contract'
import { ButtonScopeContext } from './action'
import { FooterTargets } from './footer-action'
import { Modal, modalFieldSelector } from './modal'
import { OperationScopeContext } from './operation-scope'
import { Schema } from './schema'
import type { ModalActions } from './surface-context'

export function ModalSurface({
    props,
    submitActionColor,
    definition = {},
    content,
    contentClassName,
    feedback,
    completed,
    submitBlocked,
    children,
    trigger,
    afterHeader,
    onOpenChange,
    modalActions,
    finalFocus,
    pending,
    open,
    onClosed,
}: {
    props: ModalProps
    submitActionColor?: string | null
    definition?: Pick<ModalSurfaceDefinition, 'action' | 'defaultFooter'>
    content: SurfaceContent | null
    contentClassName?: string
    feedback?: string
    completed?: boolean
    submitBlocked?: boolean
    children?: ReactNode
    trigger?: ReactElement
    afterHeader?: ReactNode
    onOpenChange: (open: boolean) => boolean | void
    modalActions?: ModalActions
    finalFocus: 'none' | (() => HTMLElement | null)
    pending: boolean
    open: boolean
    onClosed?: () => void
}) {
    const fieldset = useRef<HTMLFieldSetElement>(null)
    const preparing = useRef(!content)
    const width = props.width ?? (definition.action ? 'md' : '4xl')
    const centered = definition.action || width === 'xs' || width === 'sm'
    const autofocus = props.autofocus ?? true

    useLayoutEffect(() => {
        if (!content || !preparing.current) return
        preparing.current = false

        // Don't take focus back if the user moved it during preparation.
        const dialog = fieldset.current?.parentElement
        if (open && autofocus && dialog === document.activeElement) {
            dialog
                ?.querySelector<HTMLElement>(
                    definition.action
                        ? '[data-fi-surface-close]'
                        : modalFieldSelector,
                )
                ?.focus()
        }
    }, [content, definition.action, open, autofocus])

    const body = useMemo(
        () =>
            content?.schema.filter(
                (node) => node.type !== 'slot' || node.props.slot !== 'footer',
            ) ?? [],
        [content?.schema],
    )
    const footer = useMemo(
        () =>
            content?.schema.filter(
                (node) => node.type === 'slot' && node.props.slot === 'footer',
            ) ?? [],
        [content?.schema],
    )
    return (
        <Modal
            open={open}
            trigger={trigger}
            afterHeader={afterHeader}
            disabled={pending}
            onOpenChangeComplete={(next) => {
                if (!next) onClosed?.()
            }}
            onOpenChange={onOpenChange}
            {...props}
            width={width}
            alignment={props.alignment ?? (centered ? 'center' : 'start')}
            closeButton={props.closeButton ?? true}
            autofocus={autofocus}
            alert={definition.action}
            finalFocus={finalFocus}
        >
            {content ? (
                <FooterTargets busy={pending}>
                    {body.length > 0 && (
                        <fieldset
                            ref={fieldset}
                            className={['fi-surface-content', contentClassName]
                                .filter(Boolean)
                                .join(' ')}
                            disabled={pending}
                        >
                            <Schema
                                schema={body}
                                layout={content.schemaLayout}
                            />
                        </fieldset>
                    )}
                    {feedback && (
                        <p
                            className={
                                completed
                                    ? 'fi-fo-actions-message'
                                    : 'fi-modal-error'
                            }
                            role={completed ? 'status' : 'alert'}
                        >
                            {completed ? <bdi>{feedback}</bdi> : feedback}
                        </p>
                    )}
                    <OperationScopeContext.Provider value={{ busy: pending }}>
                        <div className="fi-modal-footer">
                            <ButtonScopeContext.Provider
                                value={{
                                    modalLabels: props,
                                    modalActions,
                                    defaultFooter: definition.defaultFooter,
                                    submitBlocked,
                                    submitActionColor,
                                }}
                            >
                                <Schema schema={footer} />
                            </ButtonScopeContext.Provider>
                        </div>
                    </OperationScopeContext.Provider>
                </FooterTargets>
            ) : (
                children
            )}
        </Modal>
    )
}
