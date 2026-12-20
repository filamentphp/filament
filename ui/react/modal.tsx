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
import { Icon, hasIcon } from './icon'

export const modalFieldSelector =
    ':is(input:not([type="hidden"]), textarea, select, [role="combobox"], [role="radio"][tabindex="0"]):not(:disabled, [aria-disabled="true"], [aria-hidden="true"])'

/** Marks whether content sits above or below a slide-over's visible area, so its header and footer show a divider only while content scrolls beneath them. */
function trackScrolledContent(element: HTMLElement | null) {
    if (!element) return
    const update = () => {
        element.toggleAttribute('data-fi-content-above', element.scrollTop > 0)
        element.toggleAttribute(
            'data-fi-content-below',
            Math.ceil(element.scrollTop + element.clientHeight) <
                element.scrollHeight,
        )
    }
    // Content growing or shrinking changes the scroll height without a scroll.
    const resizes = new ResizeObserver(update)
    const observe = () => {
        resizes.disconnect()
        resizes.observe(element)
        for (const child of element.children) resizes.observe(child)
    }
    const children = new MutationObserver(observe)
    observe()
    children.observe(element, { childList: true })
    element.addEventListener('scroll', update, { passive: true })
    return () => {
        resizes.disconnect()
        children.disconnect()
        element.removeEventListener('scroll', update)
    }
}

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
    afterHeader,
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
    /** Content beside the heading, such as a status or count. */
    afterHeader?: ReactNode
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
                            className={[
                                'fi-modal',
                                width && `fi-width-${width}`,
                            ]
                                .filter(Boolean)
                                .join(' ')}
                            data-fi-presentation={
                                slideOver ? 'slideover' : 'modal'
                            }
                            data-fi-position={
                                slideOver ? slideOverPosition : undefined
                            }
                            data-fi-width={width}
                            data-fi-alignment={alignment}
                            // A slide-over always keeps its heading and actions in view.
                            data-fi-sticky-header={
                                stickyHeader || slideOver || undefined
                            }
                            data-fi-sticky-footer={
                                stickyFooter || slideOver || undefined
                            }
                            // Regular modals have no dividers.
                            ref={slideOver ? trackScrolledContent : undefined}
                            finalFocus={finalFocus}
                            initialFocus={initialFocus}
                            aria-label={heading.trim() ? undefined : 'Details'}
                        >
                            <div className="fi-modal-header">
                                <div className="fi-modal-header-content">
                                    {closeButton && (
                                        <Close
                                            type="button"
                                            className="fi-modal-close"
                                            tabIndex={
                                                closeByEscaping ? -1 : undefined
                                            }
                                            aria-label="Close dialog"
                                        >
                                            <Icon alias="modal.close-button" />
                                        </Close>
                                    )}
                                    {hasIcon(icon) && (
                                        <span className="fi-modal-icon">
                                            <Icon name={icon} size="lg" />
                                        </span>
                                    )}
                                    {eyebrow && (
                                        <span className="fi-modal-eyebrow">
                                            {eyebrow}
                                        </span>
                                    )}
                                    {heading.trim() && (
                                        <Title className="fi-modal-heading">
                                            {heading}
                                        </Title>
                                    )}
                                    {description && (
                                        <Description className="fi-modal-description">
                                            {description}
                                        </Description>
                                    )}
                                    {afterHeader && (
                                        <div className="fi-modal-header-after-ctn">
                                            {afterHeader}
                                        </div>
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
