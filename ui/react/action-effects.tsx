import { router } from '@inertiajs/react'

import type { ActionProps, Notification } from '../core/contract'
import { sendNotification } from './notification-queue'

export function notifyError(message: string | Notification) {
    sendNotification({
        status: 'danger',
        ...(typeof message === 'string' ? { title: message } : message),
    })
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
