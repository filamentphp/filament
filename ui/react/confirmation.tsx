import { AlertDialogClose } from '@ui-sdk/react/alert-dialog'
import type { ReactElement, ReactNode } from 'react'

import type { ModalProps } from '../core/contract'
import { notifyError } from './action-effects'
import { Button } from './button'
import { failureMessage } from './form-updates'
import { MethodError } from './method-error'
import { Modal } from './modal'
import { useTranslations } from './translations'

/** A confirmation that retains its operation until it succeeds or is dismissed. */
export function Confirmation({
    slideOver = false,
    color,
    heading,
    description,
    confirmLabel,
    cancelLabel,
    trigger,
    children,
    disabled = false,
    action,
    open,
    onOpenChange,
}: Pick<ModalProps, 'heading' | 'description' | 'slideOver'> & {
    confirmLabel: string
    cancelLabel: string
    color?: string
    trigger?: ReactElement
    children?: ReactNode
    disabled?: boolean
    action: () => Promise<void>
    open?: boolean
    onOpenChange?: (open: boolean) => void
}) {
    const t = useTranslations()
    return (
        <Modal
            alert
            open={open}
            onOpenChange={onOpenChange}
            heading={heading}
            description={description}
            slideOver={slideOver}
            trigger={trigger}
            disabled={disabled}
        >
            {children}
            <AlertDialogClose
                type="button"
                value="confirm"
                action={async () => {
                    try {
                        await action()
                    } catch (error) {
                        notifyError(
                            error instanceof Error &&
                                !(error instanceof MethodError)
                                ? error.message
                                : failureMessage(error, t),
                        )
                        throw error
                    }
                }}
                render={(props) => (
                    <div className="fi-modal-footer">
                        <Button {...props} color={color}>
                            {confirmLabel.trim() ||
                                t(
                                    'filament-actions::modal.actions.confirm.label',
                                )}
                        </Button>
                        <AlertDialogClose
                            type="button"
                            render={<Button color="gray" />}
                            data-fi-surface-close=""
                        >
                            {cancelLabel.trim() ||
                                t(
                                    'filament-actions::modal.actions.cancel.label',
                                )}
                        </AlertDialogClose>
                    </div>
                )}
            />
        </Modal>
    )
}
