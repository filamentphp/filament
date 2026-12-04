import eventListener from '../../../../support/resources/js/utilities/event-listener.js'

export default ({ channel, echoConfiguration }) => {
    let owner
    let listener
    let userRequests = 0
    let nextRefreshAt = 0
    let pending = false
    let refreshing = false
    let timer
    let removeInterceptor
    const authorizationMethod = 'authorizeListUpdates'
    const refreshMethod = 'refreshListPage'
    const serializeFilters = (filters) =>
        JSON.stringify(filters, (key, value) => (value === '' ? null : value))

    const paused = () => {
        const wire = owner.$wire
        const root = wire.$el
        const table = Array.from(root.querySelectorAll('.fi-ta')).find(
            (element) => element.closest('[wire\\:id]') === root,
        )
        const state = table && window.Alpine.$data(table)
        const filtersDropdown = table?.querySelector('.fi-ta-filters-dropdown')

        return (
            document.hidden ||
            userRequests > 0 ||
            !table ||
            wire.isTableReordering ||
            wire.mountedActions?.length ||
            state?.isTrackingDeselectedRecords ||
            state?.selectedRecords?.size ||
            state?.areFiltersOpen ||
            (filtersDropdown && window.Alpine.$data(filtersDropdown).isOpen) ||
            document.querySelector('.fi-modal-open, dialog[open]') ||
            (wire.tableDeferredFilters != null &&
                serializeFilters(wire.tableDeferredFilters) !==
                    serializeFilters(wire.tableFilters))
        )
    }

    const flush = async () => {
        clearTimeout(timer)
        if (!owner?.$el.isConnected || refreshing || (listener && !pending))
            return

        // Wait before entering the component's shared queue so modals can refresh.
        const delay = Math.max(
            listener ? nextRefreshAt - Date.now() : 0,
            paused() ? 200 : 0,
        )
        if (delay > 0) {
            if (!document.hidden) timer = setTimeout(flush, delay)
            return
        }

        pending = false
        if (!listener) {
            listener = eventListener({
                channel,
                echoConfiguration,
                channelType: 'private',
                eventName: '.filament.list-changed',
                parameters: [channel],
                authorizationMethod,
                refreshMethod,
                refreshOnSubscription: true,
            })
            listener.init.call(owner)
            return
        }

        refreshing = true
        try {
            // The signal is empty. Compare with the page the user is seeing now.
            await listener.receive.call(
                owner,
                owner.$el.dataset.pageFingerprint,
            )
        } finally {
            refreshing = false
            nextRefreshAt = Date.now() + 1000
            flush()
        }
    }

    return {
        receive() {
            if (pending) return
            pending = true
            // Batch nearby `created` and `saved` signals without shortening the cooldown.
            nextRefreshAt = Math.max(nextRefreshAt, Date.now() + 50)
            flush()
        },
        init() {
            owner = this
            document.addEventListener('visibilitychange', flush)

            removeInterceptor = this.$wire.$interceptMessage(
                ({ message, onSend, onSuccess, onFinish, cancel }) => {
                    const actions = Array.from(message.actions)
                    const listOnly =
                        actions.length &&
                        actions.every(
                            ({ name, params }) =>
                                [refreshMethod, authorizationMethod].includes(
                                    name,
                                ) && params[0] === channel,
                        )
                    if (!listOnly) {
                        userRequests++
                        onFinish(() => {
                            userRequests--
                            queueMicrotask(flush)
                        })
                        return
                    }

                    const currentListener = listener
                    const discardIfStale = () => {
                        if (
                            !owner?.$el.isConnected ||
                            !listener ||
                            listener !== currentListener
                        )
                            return cancel()
                        if (!paused()) return

                        cancel()
                        if (
                            actions.some(
                                ({ name }) => name === authorizationMethod,
                            )
                        ) {
                            // Echo needs a fresh subscription after a discarded signature.
                            listener.destroy()
                            listener = null
                        }
                        pending = true
                        flush()
                    }

                    // Wait for Livewire to register the message before cancelling it.
                    onSend(discardIfStale)
                    // Even a renderless signing response merges a snapshot.
                    onSuccess(discardIfStale)
                },
            )
            flush()
        },
        destroy() {
            owner = null
            clearTimeout(timer)
            listener?.destroy()
            removeInterceptor()
            document.removeEventListener('visibilitychange', flush)
        },
    }
}
