import { router } from '@inertiajs/react'

import type {
    ActionProps,
    MethodResponse,
    Notification,
} from '../core/contract'
import { recovered } from './action-receipt'
import { blocksResubmission, outcomeMessage } from './form-updates'
import { sendNotification } from './notification-queue'
import { translate, type Translate } from './translations'

export function notifyError(message: string | Notification) {
    sendNotification({
        status: 'danger',
        ...(typeof message === 'string' ? { title: message } : message),
    })
}

/**
 * Shows a failure, partial success or unknown outcome, and returns whether
 * the response reported one. A failure without its own message uses `failure`.
 */
export function notifyOutcome(
    response: MethodResponse,
    failure?: string | Notification | null,
    t: Translate = translate,
): boolean {
    const message = outcomeMessage(response, t)
    if (!message) return false

    if (recovered in response && response[recovered] === true)
        sendNotification({ status: 'success', title: message })
    // The trigger stays blocked until the page reloads.
    else if (blocksResubmission(response))
        sendNotification({
            status: 'warning',
            title: message,
            persistent: true,
        })
    else notifyError(response.message?.trim() ? message : (failure ?? message))

    return true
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
    t: Translate = translate,
) {
    if (postToUrl) {
        const destination = new URL(url, document.baseURI)
        if (destination.origin !== location.origin)
            throw new Error(t('filament-actions::feedback.cross_origin_post'))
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
