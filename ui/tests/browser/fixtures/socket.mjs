// A connected socket whose `window.signalChange()` delivers a committed change.
export function socket(page) {
    return page.addInitScript(() => {
        const events = new EventTarget()
        window.signalChange = () =>
            events.dispatchEvent(new Event('filament.subject.changed'))
        window.realtime = ({ customHandler }) => {
            const channel = {
                subscribed: false,
                subscriptionPending: true,
                bind: (name, listener) =>
                    events.addEventListener(name, listener),
                unbind: (name, listener) =>
                    events.removeEventListener(name, listener),
            }
            return {
                connection: { state: 'connected', socket_id: '12.34' },
                subscribe(channelName) {
                    customHandler(
                        { channelName, socketId: '12.34' },
                        (error) => {
                            if (error) return
                            channel.subscribed = true
                            channel.subscriptionPending = false
                            events.dispatchEvent(
                                new Event('pusher:subscription_succeeded'),
                            )
                        },
                    )
                    return channel
                },
                unsubscribe() {},
                connect() {},
                disconnect() {},
            }
        }
    })
}
