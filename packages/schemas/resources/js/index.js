import actions from './components/actions.js'
import schemaComponent from './components/component.js'

const findClosestLivewireComponent = (el) => {
    let closestRoot = Alpine.findClosest(el, (i) => i.__livewire)

    if (!closestRoot) {
        throw 'Could not find Livewire component in DOM tree.'
    }

    return closestRoot.__livewire
}

let isRetryingConcealedValidation = false

// `invalid` events do not bubble, so they are only observable at the document
// level in the capture phase.
document.addEventListener(
    'invalid',
    (event) => {
        const control = event.target

        // Only controls that belong to a Filament field are handled, so that
        // other forms on the page keep their own validation behavior.
        if (!control.closest('[data-field-wrapper]')) {
            return
        }

        // Visible controls use the default native validation UI.
        if (
            control.offsetParent !== null &&
            getComputedStyle(control).visibility !== 'hidden'
        ) {
            return
        }

        // The browser cannot focus a concealed control or anchor a validation
        // bubble to it, so suppress the native UI for it.
        event.preventDefault()

        // Only attempt one reveal per validation burst, so a control that
        // stays concealed cannot cause an infinite retry loop.
        if (isRetryingConcealedValidation) {
            return
        }

        // Keep visible errors available to fix before revealing another
        // container. Read validity without dispatching more `invalid` events.
        if (
            Array.from(control.form?.elements ?? []).some(
                (element) =>
                    element.willValidate &&
                    !element.validity.valid &&
                    element.offsetParent !== null &&
                    getComputedStyle(element).visibility !== 'hidden',
            )
        ) {
            return
        }

        isRetryingConcealedValidation = true

        // Reveal the concealing containers, using the same `expand` event
        // contract as `handleFormValidationError()` below.
        let elementToExpand = control

        while (elementToExpand) {
            elementToExpand.dispatchEvent(new CustomEvent('expand'))

            elementToExpand = elementToExpand.parentNode
        }

        // Re-run native validation once Alpine has applied the reveal, so the
        // browser can focus the control and show its validation bubble.
        requestAnimationFrame(() =>
            requestAnimationFrame(() => {
                control.form?.reportValidity()

                setTimeout(() => (isRetryingConcealedValidation = false), 100)
            }),
        )
    },
    true,
)

document.addEventListener('alpine:init', () => {
    window.Alpine.data(
        'filamentSchema',
        ({
            livewireId,
            schemaKey,
            isLazyLoaded = false,
            shouldLoadAfterRender = false,
        }) => ({
            intersectionObserver: null,
            stopInterceptingSchemaRequest: null,
            isLoadingSchema: false,
            hasSchemaLoadingFailed: false,
            isDestroyed: false,

            init() {
                if (!isLazyLoaded) {
                    return
                }

                const loadSchema = async () => {
                    if (
                        this.isLoadingSchema ||
                        this.isDestroyed ||
                        !this.$el.isConnected
                    ) {
                        return
                    }

                    this.isLoadingSchema = true
                    this.intersectionObserver?.disconnect()

                    this.stopInterceptingSchemaRequest =
                        Livewire.interceptRequest(({ request, onError }) => {
                            const { components } = request.payload

                            if (
                                !components.some(
                                    (component) =>
                                        JSON.parse(component.snapshot).memo
                                            .id === livewireId &&
                                        component.calls.some(
                                            (call) =>
                                                call.method ===
                                                    'loadLazySchema' &&
                                                call.params[0] === schemaKey,
                                        ),
                                )
                            ) {
                                return
                            }

                            onError(({ response, preventDefault }) => {
                                if (
                                    response.status !== 419 &&
                                    components.every(
                                        (component) =>
                                            !Object.keys(component.updates)
                                                .length &&
                                            component.calls.length &&
                                            component.calls.every(
                                                (call) =>
                                                    call.method ===
                                                    'loadLazySchema',
                                            ),
                                    )
                                ) {
                                    preventDefault()
                                }
                            })
                        })

                    try {
                        await this.$wire.loadLazySchema(schemaKey)
                    } catch {
                        if (!this.isDestroyed) {
                            this.hasSchemaLoadingFailed = true
                        }
                    } finally {
                        if (!this.isDestroyed) {
                            this.isLoadingSchema = false
                        }

                        this.stopInterceptingSchemaRequest?.()
                        this.stopInterceptingSchemaRequest = null
                    }
                }

                if (shouldLoadAfterRender) {
                    // Give the browser a chance to render before starting the request.
                    requestAnimationFrame(() =>
                        requestAnimationFrame(loadSchema),
                    )

                    return
                }

                this.intersectionObserver = new IntersectionObserver(
                    (entries) => {
                        if (entries[0]?.isIntersecting) {
                            loadSchema()
                        }
                    },
                )

                this.intersectionObserver.observe(this.$el)
            },

            handleFormValidationError(event) {
                if (event.detail.livewireId !== livewireId) {
                    return
                }

                this.$nextTick(() => {
                    let error = this.$el.querySelector(
                        '[data-validation-error]',
                    )

                    if (!error) {
                        return
                    }

                    let elementToExpand = error

                    while (elementToExpand) {
                        elementToExpand.dispatchEvent(new CustomEvent('expand'))

                        elementToExpand = elementToExpand.parentNode
                    }

                    setTimeout(() => {
                        if (!error.isConnected) {
                            return
                        }

                        error.closest('[data-field-wrapper]')?.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start',
                            inline: 'start',
                        })
                    }, 200)
                })
            },

            handleClientSideStateReset(event) {
                if (
                    event.detail.livewireId !== livewireId ||
                    event.detail.schemaKey !== schemaKey
                ) {
                    return
                }

                this.$nextTick(() => {
                    const fields = this.$el.querySelectorAll('[autofocus]')

                    for (const field of fields) {
                        // Skip fields hidden by an ancestor (e.g. an inactive
                        // wizard step or tab) — the wizard/tab Alpine scope owns
                        // its own `$watch` that refocuses once the active step
                        // or tab is restored.
                        if (field.offsetParent === null) {
                            continue
                        }

                        field.focus()

                        if (document.activeElement === field) {
                            break
                        }
                    }
                })
            },

            isStateChanged(state, old) {
                if (state === undefined) {
                    return false
                }

                try {
                    return JSON.stringify(state) !== JSON.stringify(old)
                } catch {
                    return state !== old
                }
            },

            destroy() {
                this.isDestroyed = true
                this.intersectionObserver?.disconnect()
                this.stopInterceptingSchemaRequest?.()
                this.stopInterceptingSchemaRequest = null
            },
        }),
    )

    window.Alpine.data('filamentSchemaComponent', schemaComponent)

    window.Alpine.data('filamentActionsSchemaComponent', actions)

    Livewire.interceptMessage(({ message, onSuccess }) => {
        onSuccess(({ payload }) => {
            const component = message.component

            if (!component.el.isConnected) {
                return
            }

            payload.effects?.dispatches?.forEach((dispatch) => {
                if (!dispatch.params?.awaitSchemaComponent) {
                    return
                }

                let els = Array.from(
                    message.component.el.querySelectorAll(
                        `[wire\\:partial="schema-component::${dispatch.params.awaitSchemaComponent}"]`,
                    ),
                ).filter(
                    (el) =>
                        findClosestLivewireComponent(el) === message.component,
                )

                if (els.length === 1) {
                    return
                }

                if (els.length > 1) {
                    throw `Multiple schema components found with key [${dispatch.params.awaitSchemaComponent}].`
                }

                const loadedEvent = `schema-component-${component.id}-${dispatch.params.awaitSchemaComponent}-loaded`
                const dispatchWhenLoaded = () => {
                    window.dispatchEvent(
                        new CustomEvent(dispatch.name, {
                            detail: dispatch.params,
                        }),
                    )
                }

                window.addEventListener(loadedEvent, dispatchWhenLoaded, {
                    once: true,
                })

                component.addCleanup(() =>
                    window.removeEventListener(loadedEvent, dispatchWhenLoaded),
                )
            })
        })
    })
})
