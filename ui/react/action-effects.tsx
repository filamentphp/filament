import { router } from '@inertiajs/react'
import {
    Toast,
    ToastRegion,
    ToastTitle,
    createToaster,
} from '@ui-sdk/react/toast'
import { createContext, type ReactNode, useEffect, useState } from 'react'

import type { ActionProps } from '../core/contract'

export const NotificationsContext = createContext<{
    success: (message: string) => void
    error: (message: string) => void
} | null>(null)

export function ActionNotifications({ children }: { children: ReactNode }) {
    const [toaster] = useState(() => createToaster())
    const [active, setActive] = useState(false)
    const [notify] = useState(() => ({
        success(message: string) {
            setActive(true)
            toaster.success(message)
        },
        error(message: string) {
            setActive(true)
            toaster.error(message)
        },
    }))
    useEffect(
        () => () => {
            toaster.dismiss()
        },
        [toaster],
    )
    return (
        <NotificationsContext.Provider value={notify}>
            {children}
            {active && (
                <ToastRegion toaster={toaster}>
                    {() => (
                        <Toast className="fi-action-notification">
                            <ToastTitle />
                        </Toast>
                    )}
                </ToastRegion>
            )}
        </NotificationsContext.Provider>
    )
}

export function navigationUrl(url?: string | null) {
    return url &&
        URL.canParse(url, 'https://filament.invalid') &&
        ['http:', 'https:', 'mailto:', 'tel:'].includes(
            new URL(url, 'https://filament.invalid').protocol,
        )
        ? url
        : null
}

export function navigate(
    url: string,
    {
        postToUrl,
        openUrlInNewTab,
    }: Pick<ActionProps, 'postToUrl' | 'openUrlInNewTab'>,
    inertia = false,
) {
    if (postToUrl) {
        const destination = new URL(url, document.baseURI)
        if (destination.origin !== location.origin)
            throw new Error('POST navigation requires a same-origin URL.')
        if (inertia && !openUrlInNewTab) {
            return new Promise<void>((resolve) => {
                let started = false
                router.post(
                    destination,
                    {},
                    {
                        onStart: () => {
                            started = true
                        },
                        onFinish: () => resolve(),
                    },
                )
                // Cancelling `inertia:before` skips `onFinish`.
                if (!started) resolve()
            })
        }

        const form = document.createElement('form')
        form.method = 'post'
        form.action = destination.href
        if (openUrlInNewTab) {
            form.target = '_blank'
            form.rel = 'noopener'
        }
        const token = document.querySelector<HTMLMetaElement>(
            'meta[name="csrf-token"]',
        )?.content
        if (token) {
            const input = document.createElement('input')
            input.type = 'hidden'
            input.name = '_token'
            input.value = token
            form.append(input)
        }
        document.body.append(form)
        try {
            form.submit()
        } finally {
            form.remove()
        }
    } else if (openUrlInNewTab) window.open(url, '_blank', 'noopener')
    else window.location.assign(url)
}
