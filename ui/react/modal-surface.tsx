import {
    useContext,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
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
import { FormActionsContext, useFormActions } from './form-actions'
import { createLazyGroups, LazyGroupsContext } from './lazy-content'
import { Modal, modalFieldSelector } from './modal'
import { OperationScopeContext } from './operation-scope'
import { Schema } from './schema'
import { type ModalActions, SurfaceActivityContext } from './surface-context'

export function ModalSurface({
    props,
    submitActionColor,
    definition = {},
    content,
    contentClassName,
    submitBlocked,
    children,
    trigger,
    afterContent,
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
    submitBlocked?: boolean
    children?: ReactNode
    trigger?: ReactElement
    afterContent?: ReactNode
    afterHeader?: ReactNode
    onOpenChange: (open: boolean) => boolean | void
    modalActions?: ModalActions
    finalFocus: 'none' | (() => HTMLElement | null)
    pending: boolean
    open: boolean
    onClosed?: () => void
}) {
    const fieldset = useRef<HTMLFieldSetElement>(null)
    // Each dialog's body and footer load explicit lazy groups together.
    const [lazyGroups] = useState(createLazyGroups)
    const preparing = useRef(!content)
    const width = props.width ?? (definition.action ? 'md' : '4xl')
    const centered = definition.action || width === 'xs' || width === 'sm'
    const autofocus = props.autofocus ?? true
    const activity = useContext(SurfaceActivityContext)
    const { context, navigation } = useFormActions(
        (modalActions ?? activity)?.applyForm,
    )
    const { position } = context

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
            content?.schema
                .filter(
                    (node) =>
                        node.type === 'slot' && node.props.slot === 'footer',
                )
                .map((slot) => {
                    if (!position || slot.hidden) return slot
                    return {
                        ...slot,
                        schema: slot.schema?.filter((action) => {
                            if (action.hidden) return false
                            if (
                                action.key === 'footer.cancel' ||
                                ('close' in action.props && action.props.close)
                            )
                                return position.first && !position.customCancel
                            if (
                                position.customSubmit &&
                                action.key === 'footer.submit'
                            )
                                return false
                            return !position.usesFormActions || position.last
                        }),
                    }
                }) ?? [],
        [content?.schema, position],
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
            heading={content?.heading ?? props.heading}
            width={width}
            alignment={props.alignment ?? (centered ? 'center' : 'start')}
            closeButton={props.closeButton ?? true}
            autofocus={autofocus}
            alert={definition.action}
            finalFocus={finalFocus}
        >
            {content ? (
                <LazyGroupsContext.Provider value={lazyGroups}>
                    <FooterTargets busy={pending}>
                        {body.length > 0 && (
                            <fieldset
                                ref={fieldset}
                                className={[
                                    'fi-surface-content',
                                    contentClassName,
                                ]
                                    .filter(Boolean)
                                    .join(' ')}
                                disabled={pending}
                            >
                                <FormActionsContext.Provider value={context}>
                                    <Schema
                                        schema={body}
                                        layout={content.schemaLayout}
                                    />
                                </FormActionsContext.Provider>
                                {afterContent}
                            </fieldset>
                        )}
                        <OperationScopeContext.Provider
                            value={{ busy: pending }}
                        >
                            <div className="fi-modal-footer">
                                {!position?.first && navigation}
                                <ButtonScopeContext.Provider
                                    value={{
                                        modalLabels:
                                            content?.submitActionLabel == null
                                                ? props
                                                : {
                                                      ...props,
                                                      submitActionLabel:
                                                          content.submitActionLabel,
                                                  },
                                        modalActions,
                                        defaultFooter: definition.defaultFooter,
                                        submitBlocked,
                                        submitActionColor,
                                    }}
                                >
                                    <Schema schema={footer} />
                                </ButtonScopeContext.Provider>
                                {position?.first && navigation}
                            </div>
                        </OperationScopeContext.Provider>
                    </FooterTargets>
                </LazyGroupsContext.Provider>
            ) : (
                children
            )}
        </Modal>
    )
}
