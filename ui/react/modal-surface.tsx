import { useLayoutEffect, useRef, type ReactNode } from 'react'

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

export function ModalSurface({
    props,
    submitActionColor,
    definition,
    content,
    feedback,
    submitBlocked,
    children,
    close,
    finalFocus,
    pending,
    open,
    onClosed,
}: {
    props: ModalProps
    submitActionColor?: string | null
    definition: ModalSurfaceDefinition
    content: SurfaceContent | null
    feedback?: string
    submitBlocked?: boolean
    children: ReactNode
    close: () => boolean
    finalFocus: 'none' | (() => HTMLElement | null)
    pending: boolean
    open: boolean
    onClosed: () => void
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

    const body =
        content?.schema.filter(
            (node) => node.type !== 'slot' || node.props.slot !== 'footer',
        ) ?? []
    const footer =
        content?.schema.filter(
            (node) => node.type === 'slot' && node.props.slot === 'footer',
        ) ?? []
    return (
        <Modal
            open={open}
            onOpenChangeComplete={(next) => {
                if (!next) onClosed()
            }}
            onOpenChange={(next) => next || close()}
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
                            className="fi-surface-content"
                            disabled={pending}
                        >
                            <Schema
                                schema={body}
                                layout={content.schemaLayout}
                            />
                        </fieldset>
                    )}
                    {feedback && (
                        <p className="fi-modal-error" role="alert">
                            {feedback}
                        </p>
                    )}
                    <OperationScopeContext.Provider value={{ busy: pending }}>
                        <div className="fi-modal-footer">
                            <ButtonScopeContext.Provider
                                value={{
                                    modalLabels: props,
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
