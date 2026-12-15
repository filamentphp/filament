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

/** Fills in the built-in text a backend doesn't send. */
function withDefaultText(
    props: ModalProps,
    definition: ModalSurfaceDefinition,
): ModalProps {
    const editing = definition.applyForm !== null

    return {
        ...props,
        description:
            props.description ??
            (definition.action
                ? 'Are you sure you would like to do this?'
                : null),
        submitActionLabel:
            props.submitActionLabel ?? (editing ? 'Submit' : 'Confirm'),
        cancelActionLabel:
            props.cancelActionLabel ??
            (definition.action || editing ? 'Cancel' : 'Close'),
    }
}

export function ModalSurface({
    props: sentProps,
    submitActionColor,
    definition,
    content,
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
    children: ReactNode
    close: () => boolean
    finalFocus: 'none' | (() => HTMLElement | null)
    pending: boolean
    open: boolean
    onClosed: () => void
}) {
    const props = withDefaultText(sentProps, definition)
    const fieldset = useRef<HTMLFieldSetElement>(null)
    const preparing = useRef(!content)

    useLayoutEffect(() => {
        if (!content || !preparing.current) return
        preparing.current = false

        // Don't take focus back if the user moved it during preparation.
        const dialog = fieldset.current?.parentElement
        if (open && props.autofocus && dialog === document.activeElement) {
            dialog
                ?.querySelector<HTMLElement>(
                    definition.action
                        ? '[data-fi-surface-close]'
                        : modalFieldSelector,
                )
                ?.focus()
        }
    }, [content, definition.action, open, props.autofocus])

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
                    <OperationScopeContext.Provider value={{ busy: pending }}>
                        <div className="fi-modal-footer">
                            <ButtonScopeContext.Provider
                                value={{
                                    modalLabels: props,
                                    defaultFooter: definition.defaultFooter,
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
