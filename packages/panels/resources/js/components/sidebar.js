export default ({
    hasTopNavigation,
    isSidebarCollapsibleOnDesktop,
    isSidebarFullyCollapsibleOnDesktop,
}) => ({
    get isHidden() {
        if (this.$store.sidebar.isMobile) {
            return !this.$store.sidebar.isOpen
        }

        return (
            hasTopNavigation ||
            (isSidebarFullyCollapsibleOnDesktop &&
                !isSidebarCollapsibleOnDesktop &&
                !this.$store.sidebar.isOpen)
        )
    },

    focusInitialNavigation() {
        if (!this.$store.sidebar.isOpenMobile) {
            return
        }

        this.$nextTick(() => {
            if (
                !this.$store.sidebar.isOpenMobile ||
                !this.$el.isConnected ||
                this.$el.contains(document.activeElement)
            ) {
                return
            }

            const elements = this.getFocusableElements()
            const target =
                elements.find((element) => element.closest('nav')) ??
                elements[0]

            target?.focus()
        })
    },

    get isOpenForSearch() {
        return (
            !this.$store.sidebar.isMobile &&
            this.$store.sidebar.isOpen &&
            !this.$store.sidebar.isOpenDesktop
        )
    },

    openForSearch() {
        this.$store.sidebar.openForSearch()
        this.focusOnceRevealed('.fi-global-search-field input')
    },

    collapseAfterSearch() {
        if (this.isOpenForSearch) {
            this.$store.sidebar.close()
        }
    },

    handleSearchEscape(event) {
        if (
            !this.isOpenForSearch ||
            event.isComposing ||
            !event.target.matches('.fi-global-search-field input') ||
            // The first press only closes the results.
            !this.$root.querySelector('.fi-global-search-results-ctn').inert
        ) {
            return
        }

        this.collapseAfterSearch()
        this.focusOnceRevealed('.fi-sidebar-global-search-btn')
    },

    focusOnceRevealed(selector) {
        // `x-show` reveals an element in the next animation frame.
        requestAnimationFrame(() =>
            requestAnimationFrame(() =>
                document.querySelector(`.fi-main-sidebar ${selector}`)?.focus(),
            ),
        )
    },

    getFocusableElements() {
        return this.$focus
            .all()
            .filter(
                (element) =>
                    element.tabIndex >= 0 &&
                    element.getClientRects().length &&
                    getComputedStyle(element).visibility === 'visible',
            )
    },

    handleTab(event) {
        if (
            !this.$store.sidebar.isOpenMobile ||
            event.defaultPrevented ||
            event.target.closest('[aria-modal=true]')
        ) {
            return
        }

        event.preventDefault()
        event.stopPropagation()

        const focus = this.$focus.within(this.getFocusableElements()).wrap()
        const target = event.shiftKey
            ? (focus.getPrevious() ?? focus.getLast())
            : (focus.getNext() ?? focus.getFirst())

        target?.focus()
    },

    handleEscape(event) {
        if (
            !this.$store.sidebar.isOpenMobile ||
            event.defaultPrevented ||
            event.target.closest('[aria-modal=true]') ||
            document.querySelector('.fi-modal-open[aria-modal="true"]')
        ) {
            return
        }

        event.stopPropagation()
        this.$store.sidebar.close()
    },
})
