import type { ReactNode } from 'react'

import type {
    ModalProps,
    ModalSurfaceDefinition,
    SurfaceContent,
} from '../core/contract'
import { ButtonScopeContext } from './action'
import { Modal } from './modal'
import { OperationScopeContext } from './operation-scope'
import { Schema } from './schema'

export function ModalSurface({
    props,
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
                <>
                    {body.length > 0 && (
                        <fieldset
                            className="fi-surface-content"
                            disabled={pending}
                        >
                            <Schema
                                schema={body}
                                columns={content.schemaColumns}
                            />
                        </fieldset>
                    )}
                    <OperationScopeContext.Provider value={{ busy: pending }}>
                        <div className="fi-modal-footer">
                            <ButtonScopeContext.Provider
                                value={{
                                    modalLabels: props,
                                    submitActionColor: definition.defaultFooter
                                        ? submitActionColor
                                        : undefined,
                                }}
                            >
                                <Schema schema={footer} />
                            </ButtonScopeContext.Provider>
                        </div>
                    </OperationScopeContext.Provider>
                </>
            ) : (
                children
            )}
        </Modal>
    )
}
