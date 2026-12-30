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
import { RootHeadingLevel } from './heading'
import { Icon, hasIcon } from './icon'
import { withTooltip } from './tooltip'
import { useLocalization } from './translations'

export const modalFieldSelector =
    ':is(input:not([type="hidden"]), textarea, select, [role="combobox"], [role="radio"][tabindex="0"], [role="textbox"][contenteditable="true"], [data-fi-loading-control]):not(:disabled, [aria-disabled="true"], [aria-hidden="true"], [hidden] *)'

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
        // A slide-over that becomes a regular modal keeps this element, so drop its dividers.
        element.removeAttribute('data-fi-content-above')
        element.removeAttribute('data-fi-content-below')
    }
}

function trackHeaderHeight(header: HTMLDivElement | null) {
    const modal = header?.parentElement
    if (!header || !modal) return
    const observer = new ResizeObserver(([entry]) => {
        modal.style.setProperty(
            '--fi-modal-header-height',
            `${entry.borderBoxSize[0].blockSize}px`,
        )
    })
    observer.observe(header, { box: 'border-box' })
    return () => {
        observer.disconnect()
        modal.style.removeProperty('--fi-modal-header-height')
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
    keepMounted,
    alert = false,
    trigger,
    triggerTooltip,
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
    keepMounted?: boolean
    alert?: boolean
    trigger?: ReactElement
    triggerTooltip?: string | null
    disabled?: boolean
}) {
    const { t, lang, dir } = useLocalization()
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
            pendingAnnouncement={t('filament::loading.label')}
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
            {trigger &&
                withTooltip(
                    <Trigger
                        disabled={disabled}
                        focusableWhenDisabled
                        render={trigger}
                    />,
                    triggerTooltip,
                )}
            {typeof document !== 'undefined' &&
                createPortal(
                    <>
                        <Backdrop className="fi-modal-backdrop" />
                        <Content
                            keepMounted={keepMounted}
                            lang={lang}
                            dir={dir}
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
                            data-fi-sticky-header={stickyHeader || undefined}
                            data-fi-sticky-footer={stickyFooter || undefined}
                            // Regular modals have no dividers.
                            ref={slideOver ? trackScrolledContent : undefined}
                            finalFocus={finalFocus}
                            initialFocus={initialFocus}
                            aria-label={
                                heading.trim()
                                    ? undefined
                                    : t('filament::components/modal.details')
                            }
                        >
                            <div
                                className="fi-modal-header"
                                ref={
                                    stickyHeader ? trackHeaderHeight : undefined
                                }
                            >
                                <div className="fi-modal-header-content">
                                    {closeButton && (
                                        <Close
                                            type="button"
                                            className="fi-modal-close"
                                            tabIndex={
                                                closeByEscaping ? -1 : undefined
                                            }
                                            aria-label={t(
                                                'filament::components/modal.actions.close.label',
                                            )}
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
                                            <bdi>{heading}</bdi>
                                        </Title>
                                    )}
                                    {description && (
                                        <Description className="fi-modal-description">
                                            <bdi>{description}</bdi>
                                        </Description>
                                    )}
                                    {afterHeader && (
                                        <div className="fi-modal-header-after-ctn">
                                            {afterHeader}
                                        </div>
                                    )}
                                </div>
                            </div>
                            <RootHeadingLevel.Provider
                                value={heading.trim() ? 3 : 2}
                            >
                                {children}
                            </RootHeadingLevel.Provider>
                        </Content>
                    </>,
                    document.body,
                )}
        </Root>
    )
}
