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

    openGlobalSearch(trigger) {
        this.$store.sidebar.openForSearch(trigger)

        // `x-show` reveals the search field in the next animation frame.
        requestAnimationFrame(() =>
            requestAnimationFrame(() =>
                document
                    .querySelector(
                        '.fi-main-sidebar .fi-global-search-field input',
                    )
                    ?.focus(),
            ),
        )
    },

    handleFocusOut(event) {
        if (
            !this.$store.sidebar.isOpenForSearch ||
            this.$el.contains(event.relatedTarget)
        ) {
            return
        }

        this.$nextTick(() => {
            // `x-on:click.outside` handles clicks that leave nothing focused.
            if (
                document.activeElement === document.body ||
                this.$el.contains(document.activeElement) ||
                document.activeElement.closest('[aria-modal=true]')
            ) {
                return
            }

            this.$store.sidebar.closeAfterSearch()
        })
    },

    handleClickOutside(event) {
        if (event.target.closest('[aria-modal=true]')) {
            return
        }

        this.$store.sidebar.closeAfterSearch()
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
