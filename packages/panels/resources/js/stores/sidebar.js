export default () => ({
    isMobile: false,

    desktopMediaQuery: null,

    desktopMediaQueryListener: null,

    isOpen: window.Alpine.$persist(true).as('filament:sidebar:open'),
    isOpenDesktop: window.Alpine.$persist(true).as(
        'filament:sidebar:desktop_open',
    ),

    collapsedGroups: window.Alpine.$persist(null).as(
        'filament:sidebar:collapsed_groups',
    ),

    // Not persisted: a sidebar opened for a search collapses again on the next page.
    isOpenForSearch: false,

    scrollTop: 0,

    previouslyFocusedElement: null,

    get isOpenMobile() {
        return this.isMobile && this.isOpen
    },

    init() {
        this.setUpMediaQuery()

        document.addEventListener('livewire:navigate', () => {
            const nav = document.querySelector(
                '.fi-main-sidebar .fi-sidebar-nav',
            )

            if (nav) {
                this.scrollTop = nav.scrollTop
            }
        })

        document.addEventListener('livewire:navigating', () => {
            if (this.isMobile) {
                this.close()
            }
        })

        document.addEventListener('livewire:navigated', () => {
            this.setUpMediaQuery()

            requestAnimationFrame(() => {
                const nav = document.querySelector(
                    '.fi-main-sidebar .fi-sidebar-nav',
                )

                if (nav && this.scrollTop) {
                    nav.scrollTop = this.scrollTop
                }
            })
        })
    },

    setUpMediaQuery() {
        this.desktopMediaQuery?.removeEventListener(
            'change',
            this.desktopMediaQueryListener,
        )

        const breakpoint = window
            .getComputedStyle(document.documentElement)
            .getPropertyValue('--breakpoint-lg')
            .trim()

        this.desktopMediaQuery = window.matchMedia(`(min-width: ${breakpoint})`)
        this.isMobile = !this.desktopMediaQuery.matches

        this.desktopMediaQueryListener = ({ matches }) => {
            this.isMobile = !matches

            if (this.isMobile) {
                if (!this.isOpenForSearch) {
                    this.isOpenDesktop = this.isOpen
                }

                if (this.isOpen) {
                    this.close()
                }
            } else {
                this.previouslyFocusedElement = null
                this.isOpen = this.isOpenDesktop
            }
        }

        this.desktopMediaQuery.addEventListener(
            'change',
            this.desktopMediaQueryListener,
        )

        if (this.isMobile) {
            if (this.isOpen) {
                this.close()
            }
        } else {
            this.isOpenForSearch = false
            this.previouslyFocusedElement = null
            this.isOpen = this.isOpenDesktop
        }
    },

    groupIsCollapsed(group) {
        return (this.collapsedGroups ?? []).includes(group)
    },

    collapseGroup(group) {
        const collapsedGroups = this.collapsedGroups ?? []

        if (collapsedGroups.includes(group)) {
            return
        }

        this.collapsedGroups = collapsedGroups.concat(group)
    },

    toggleCollapsedGroup(group) {
        const collapsedGroups = this.collapsedGroups ?? []

        this.collapsedGroups = collapsedGroups.includes(group)
            ? collapsedGroups.filter(
                  (collapsedGroup) => collapsedGroup !== group,
              )
            : collapsedGroups.concat(group)
    },

    close() {
        this.isOpen = false
        this.isOpenForSearch = false

        const previouslyFocusedElement = this.previouslyFocusedElement

        this.previouslyFocusedElement = null

        if (previouslyFocusedElement) {
            window.Alpine.nextTick(() => {
                requestAnimationFrame(() => {
                    if (!this.isOpen && previouslyFocusedElement.isConnected) {
                        previouslyFocusedElement.focus({ preventScroll: true })
                    }
                })
            })
        }

        if (!this.isMobile) {
            this.isOpenDesktop = false
        }
    },

    openForSearch(trigger = document.activeElement) {
        if (this.isMobile) {
            this.open(trigger)

            return
        }

        if (this.isOpen) {
            return
        }

        // Leave `isOpenDesktop` collapsed, so that the sidebar only opens for this search.
        this.isOpen = true
        this.isOpenForSearch = true
        this.previouslyFocusedElement = trigger
    },

    closeAfterSearch({ shouldRestoreFocus = false } = {}) {
        if (!this.isOpenForSearch) {
            return false
        }

        if (!shouldRestoreFocus) {
            this.previouslyFocusedElement = null
        }

        this.close()

        return true
    },

    open(trigger = document.activeElement) {
        if (this.isMobile && !this.isOpen) {
            this.previouslyFocusedElement = trigger
        }

        this.isOpen = true
        this.isOpenForSearch = false

        if (!this.isMobile) {
            this.isOpenDesktop = true
        }
    },
})
