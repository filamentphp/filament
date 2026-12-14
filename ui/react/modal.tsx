import {
    Dialog,
    DialogBackdrop,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@ui-sdk/react/dialog'
import {
    AlertDialog,
    AlertDialogBackdrop,
    AlertDialogClose,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogTitle,
    AlertDialogTrigger,
    createAlertDialogController,
} from '@ui-sdk/react/alert-dialog'
import {
    useState,
    type ComponentProps,
    type ReactElement,
    type ReactNode,
} from 'react'
import { createPortal } from 'react-dom'

import type { ModalProps } from '../core/contract'
import { ActionIcon, hasIcon } from './action-icon'

export const modalFieldSelector =
    ':is(input:not([type="hidden"]), textarea, select, [role="combobox"]):not(:disabled, [aria-disabled="true"])'

function AlertRoot({
    closeOnOutsidePress,
    ...props
}: ComponentProps<typeof AlertDialog> & { closeOnOutsidePress?: boolean }) {
    const [controller] = useState(() => createAlertDialogController())

    return (
        <AlertDialog
            {...props}
            controller={controller}
            onDismissAttempt={({ reason }) => {
                // `AlertDialog` always refuses outside presses. Opt in through its controller.
                if (closeOnOutsidePress && reason === 'outside-press')
                    controller.close()
            }}
        />
    )
}

/** A dialog shell that custom views can use without schema or server transport. */
export function Modal({
    open,
    onOpenChange,
    heading,
    description,
    icon,
    eyebrow,
    width,
    alignment,
    slideOver = false,
    slideOverPosition = 'end',
    stickyHeader = slideOver,
    stickyFooter = slideOver,
    closeByEscaping = true,
    closeByClickingAway,
    closeButton = !closeByEscaping,
    autofocus,
    children,
    finalFocus,
    onOpenChangeComplete,
    alert = false,
    trigger,
    disabled,
}: Omit<
    ModalProps,
    'description' | 'submitActionLabel' | 'cancelActionLabel'
> & {
    open?: boolean
    onOpenChange?: (open: boolean) => boolean | void
    description?: string | null
    children: ReactNode
    finalFocus?: 'none' | (() => HTMLElement | null)
    onOpenChangeComplete?: (open: boolean) => void
    alert?: boolean
    trigger?: ReactElement
    disabled?: boolean
}) {
    const Root = alert ? AlertRoot : Dialog
    const Backdrop = alert ? AlertDialogBackdrop : DialogBackdrop
    const Content = alert ? AlertDialogContent : DialogContent
    const Title = alert ? AlertDialogTitle : DialogTitle
    const Description = alert ? AlertDialogDescription : DialogDescription
    const Trigger = alert ? AlertDialogTrigger : DialogTrigger
    const Close = alert ? AlertDialogClose : DialogClose
    const initialFocus =
        alert && autofocus !== false
            ? '[data-fi-surface-close]'
            : autofocus
              ? modalFieldSelector
              : 'content'

    return (
        <Root
            open={open}
            closeOnOutsidePress={closeByClickingAway}
            onOpenChangeComplete={onOpenChangeComplete}
            onOpenChange={(next, details) => {
                if (
                    details.reason === 'escape-key' &&
                    (!closeByEscaping || details.event?.repeat)
                ) {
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
                            data-fi-position={
                                slideOver ? slideOverPosition : undefined
                            }
                            data-fi-width={width}
                            data-fi-alignment={alignment}
                            data-fi-sticky-header={stickyHeader || undefined}
                            data-fi-sticky-footer={stickyFooter || undefined}
                            finalFocus={finalFocus}
                            initialFocus={initialFocus}
                        >
                            <div className="fi-modal-header">
                                <div className="fi-modal-header-content">
                                    {closeButton && (
                                        <Close
                                            type="button"
                                            className="fi-modal-close"
                                            aria-label="Close"
                                        >
                                            <svg
                                                viewBox="0 0 24 24"
                                                stroke="currentColor"
                                                strokeWidth="1.5"
                                                aria-hidden="true"
                                            >
                                                <path d="M6 6l12 12M18 6 6 18" />
                                            </svg>
                                        </Close>
                                    )}
                                    {hasIcon(icon) && (
                                        <span className="fi-modal-icon">
                                            <ActionIcon icon={icon} />
                                        </span>
                                    )}
                                    {eyebrow && (
                                        <span className="fi-modal-eyebrow">
                                            {eyebrow}
                                        </span>
                                    )}
                                    <Title className="fi-modal-heading">
                                        {heading.trim() || 'Details'}
                                    </Title>
                                    {description && (
                                        <Description className="fi-modal-description">
                                            {description}
                                        </Description>
                                    )}
                                </div>
                            </div>
                            {children}
                        </Content>
                    </>,
                    document.body,
                )}
        </Root>
    )
}
