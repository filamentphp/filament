import { AlertDialogClose } from '@ui-sdk/react/alert-dialog'
import type { ReactElement, ReactNode } from 'react'

import type { ModalProps } from '../core/contract'
import { notifyError } from './action-effects'
import { Button } from './button'
import { failureMessage } from './form-updates'
import { Modal } from './modal'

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
                            error instanceof Error
                                ? error.message
                                : failureMessage(error),
                        )
                        throw error
                    }
                }}
                render={(props) => (
                    <div className="fi-modal-footer">
                        <AlertDialogClose
                            type="button"
                            render={<Button color="gray" />}
                            data-fi-surface-close=""
                        >
                            {cancelLabel.trim() || 'Cancel'}
                        </AlertDialogClose>
                        <Button {...props} color={color}>
                            {confirmLabel.trim() || 'Confirm'}
                        </Button>
                    </div>
                )}
            />
        </Modal>
    )
}
