import updatePosition from './suggestion-position.js'
import normalizeSearchString from '../../../../../support/resources/js/utilities/normalize-search-string.js'

export default ({ commands, noSlashCommandSearchResultsMessage }) => ({
    items: ({ query }) => {
        const search = normalizeSearchString(String(query ?? '')).trim()

        if (!search) {
            return commands
        }

        return commands.filter((command) =>
            [
                command.label,
                command.name,
                command.group ?? '',
                ...(command.keywords ?? []),
            ].some((value) =>
                normalizeSearchString(String(value)).includes(search),
            ),
        )
    },

    render: () => {
        let element
        let buttons = []
        let selectedIndex = 0
        let currentProps = null
        let isDismissed = false

        const createDropdown = () => {
            const dropdown = document.createElement('div')
            dropdown.className =
                'fi-dropdown-panel fi-dropdown-list fi-scrollable'
            dropdown.style.maxHeight = '20rem'
            dropdown.style.minWidth = '14rem'

            return dropdown
        }

        const renderItems = () => {
            if (!element || !currentProps) return

            const items = currentProps.items || []

            element.innerHTML = ''
            buttons = []

            if (!items.length) {
                const messageElement = document.createElement('div')
                messageElement.className = 'fi-dropdown-header'

                const messageSpan = document.createElement('span')
                messageSpan.style.whiteSpace = 'normal'
                messageSpan.textContent = noSlashCommandSearchResultsMessage
                messageElement.appendChild(messageSpan)

                element.appendChild(messageElement)

                return
            }

            let currentGroup = null

            items.forEach((item, index) => {
                if ((item.group ?? null) !== currentGroup) {
                    currentGroup = item.group ?? null

                    if (currentGroup !== null) {
                        const groupElement = document.createElement('div')
                        groupElement.className = 'fi-dropdown-header'

                        const groupSpan = document.createElement('span')
                        groupSpan.textContent = currentGroup
                        groupElement.appendChild(groupSpan)

                        element.appendChild(groupElement)
                    }
                }

                const button = document.createElement('button')
                button.className = `fi-dropdown-list-item ${index === selectedIndex ? 'fi-selected' : ''}`
                button.type = 'button'
                button.addEventListener('click', () => selectItem(index))

                if (item.iconHtml) {
                    // The icon HTML is generated on the server by `generate_icon_html()`.
                    button.insertAdjacentHTML('beforeend', item.iconHtml)
                }

                const labelSpan = document.createElement('span')
                labelSpan.className = 'fi-dropdown-list-item-label'
                labelSpan.textContent = item.label
                button.appendChild(labelSpan)

                element.appendChild(button)
                buttons.push(button)
            })
        }

        const selectItem = (index) => {
            if (!currentProps) return

            const item = (currentProps.items || [])[index]

            if (item) {
                currentProps.command(item)
            }
        }

        const scrollToSelected = () => {
            const selectedButton = buttons[selectedIndex]

            if (!element || !selectedButton) return

            const rect = selectedButton.getBoundingClientRect()
            const containerRect = element.getBoundingClientRect()

            if (
                rect.top < containerRect.top ||
                rect.bottom > containerRect.bottom
            ) {
                selectedButton.scrollIntoView({ block: 'nearest' })
            }
        }

        const moveSelection = (offset) => {
            if (!currentProps) return

            const items = currentProps.items || []
            if (items.length === 0) return

            selectedIndex =
                (selectedIndex + items.length + offset) % items.length
            renderItems()
            scrollToSelected()
        }

        const removeDropdown = () => {
            if (element && element.parentNode) {
                element.parentNode.removeChild(element)
            }
        }

        return {
            onStart: (props) => {
                currentProps = props
                selectedIndex = 0
                isDismissed = false

                element = createDropdown()
                element.style.position = 'absolute'
                element.style.zIndex = '50'

                renderItems()

                document.body.appendChild(element)

                if (!props.clientRect) {
                    return
                }

                updatePosition(props.editor, element)
            },

            onUpdate: (props) => {
                // Once dismissed with Escape, the menu stays hidden until the next trigger character.
                if (isDismissed) return

                currentProps = props
                selectedIndex = 0

                renderItems()
                scrollToSelected()

                if (!props.clientRect) {
                    return
                }

                updatePosition(props.editor, element)
            },

            onKeyDown: (props) => {
                if (isDismissed) return false

                if (props.event.key === 'Escape') {
                    // Stop Escape reaching a modal or slide-over that contains the editor, so that
                    // dismissing the menu does not also close it.
                    props.event.stopPropagation()

                    removeDropdown()
                    isDismissed = true

                    return true
                }

                if (props.event.key === 'ArrowUp') {
                    moveSelection(-1)

                    return true
                }

                if (props.event.key === 'ArrowDown') {
                    moveSelection(1)

                    return true
                }

                if (props.event.key === 'Enter') {
                    selectItem(selectedIndex)

                    return true
                }

                return false
            },

            onExit: () => {
                removeDropdown()
                currentProps = null
                buttons = []
            },
        }
    },
})
