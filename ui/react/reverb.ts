/// <reference types="vite/client" />
import Pusher from 'pusher-js'

import type { Realtime } from './realtime'

/** Connect to Reverb using the app's public `VITE_REVERB_*` settings. */
export function reverb(): Realtime | undefined {
    const key = import.meta.env.VITE_REVERB_APP_KEY
    if (!key) return undefined

    const secure = import.meta.env.VITE_REVERB_SCHEME !== 'http'
    const port = Number(import.meta.env.VITE_REVERB_PORT || (secure ? 443 : 80))

    return (channelAuthorization) =>
        new Pusher(key, {
            channelAuthorization,
            cluster: '',
            wsHost:
                import.meta.env.VITE_REVERB_HOST || window.location.hostname,
            wsPort: port,
            wssPort: port,
            forceTLS: secure,
            enabledTransports: ['ws', 'wss'],
        })
}
