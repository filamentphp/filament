import {
    Dialog,
    DialogBackdrop,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@ui-sdk/react/dialog'
import {
    AlertDialog,
    AlertDialogBackdrop,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@ui-sdk/react/alert-dialog'
import type { ReactElement, ReactNode } from 'react'
import { createPortal } from 'react-dom'

/** A dialog shell that custom views can use without schema or server transport. */
export function Modal({
    open,
    onOpenChange,
    heading,
    description,
    slideOver = false,
    children,
    finalFocus,
    onOpenChangeComplete,
    alert = false,
    trigger,
    disabled,
}: {
    open?: boolean
    onOpenChange?: (open: boolean) => boolean | void
    heading: string
    description?: string | null
    slideOver?: boolean
    children: ReactNode
    finalFocus?: 'none' | (() => HTMLElement | null)
    onOpenChangeComplete?: (open: boolean) => void
    alert?: boolean
    trigger?: ReactElement
    disabled?: boolean
}) {
    const Root = alert ? AlertDialog : Dialog
    const Backdrop = alert ? AlertDialogBackdrop : DialogBackdrop
    const Content = alert ? AlertDialogContent : DialogContent
    const Title = alert ? AlertDialogTitle : DialogTitle
    const Description = alert ? AlertDialogDescription : DialogDescription
    const Trigger = alert ? AlertDialogTrigger : DialogTrigger
    return (
        <Root
            open={open}
            onOpenChangeComplete={onOpenChangeComplete}
            onOpenChange={(next, details) => {
                if (details.reason === 'escape-key' && details.event?.repeat) {
                    details.cancel()
                    return
                }
                if (onOpenChange?.(next) === false) details.cancel()
            }}
        >
            {trigger && (
                <Trigger
                    disabled={disabled}
                    focusableWhenDisabled
                    render={trigger}
                />
            )}
            {typeof document !== 'undefined' &&
                createPortal(
                    <>
                        <Backdrop className="fi-modal-backdrop" />
                        <Content
                            className="fi-modal"
                            data-fi-presentation={
                                slideOver ? 'slideover' : 'modal'
                            }
                            finalFocus={finalFocus}
                            initialFocus={
                                alert ? '[data-fi-surface-close]' : 'content'
                            }
                        >
                            <div className="fi-modal-header">
                                <Title className="fi-modal-heading">
                                    {heading.trim() || 'Details'}
                                </Title>
                                {description && (
                                    <Description className="fi-modal-description">
                                        {description}
                                    </Description>
                                )}
                            </div>
                            {children}
                        </Content>
                    </>,
                    document.body,
                )}
        </Root>
    )
}
