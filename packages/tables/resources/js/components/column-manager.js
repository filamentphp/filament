const parseSortableId = (id) => {
    if (typeof id !== 'string') {
        return null
    }

    const separatorIndex = id.indexOf('::')

    if (separatorIndex === -1) {
        return null
    }

    return [id.slice(0, separatorIndex), id.slice(separatorIndex + 2)]
}

const reorderItems = (items, newOrder, matches) => {
    const reordered = []
    const reorderedItems = new Set()

    newOrder.forEach((entry) => {
        if (!entry) {
            return
        }

        const [type, name] = entry
        const item = items.find((candidate) => matches(candidate, type, name))

        if (item && !reorderedItems.has(item)) {
            reorderedItems.add(item)
            reordered.push(item)
        }
    })

    let reorderedIndex = 0

    return items.map((item) =>
        reorderedItems.has(item) ? reordered[reorderedIndex++] : item,
    )
}

export default function filamentTableColumnManager({ columns, isLive }) {
    return {
        error: undefined,

        isLoading: false,

        deferredColumns: [],

        columns,

        isLive,

        removeApplyCommitHook: null,

        dropdownPanel: null,

        dropdownOpenedListener: null,

        dropdownRevision: 0,

        applyDropdownRevision: 0,

        hasReordered: false,

        reorderAnnouncement: '',

        focusRevision: 0,

        init() {
            this.dropdownPanel = this.$el.closest('.fi-dropdown-panel')
            this.dropdownOpenedListener = () => this.dropdownRevision++
            this.dropdownPanel?.addEventListener(
                'dropdown-opened',
                this.dropdownOpenedListener,
            )

            this.removeApplyCommitHook = this.$wire.$hook(
                'commit',
                ({ commit, succeed, fail }) => {
                    if (
                        !commit.calls.some(
                            (call) => call.method === 'applyTableColumnManager',
                        )
                    )
                        return

                    const dropdownRevision = this.applyDropdownRevision

                    // Livewire 3 does not reject method-call promises on request failure.
                    fail(() => {
                        this.error = 'Failed to update column visibility'
                        this.isLoading = false
                    })
                    succeed(() =>
                        requestAnimationFrame(() => {
                            if (
                                !this.isLive &&
                                this.dropdownRevision === dropdownRevision
                            ) {
                                this.closeDropdown()
                            }
                        }),
                    )
                },
            )

            if (!this.columns || this.columns.length === 0) {
                this.columns = []

                return
            }

            this.deferredColumns = JSON.parse(JSON.stringify(this.columns))

            this.$watch('columns', () => {
                this.resetDeferredColumns()
            })
        },

        get groupedColumns() {
            const groupedColumns = {}

            this.deferredColumns
                .filter((column) => column.type === 'group')
                .forEach((column) => {
                    groupedColumns[column.name] =
                        this.calculateGroupedColumns(column)
                })

            return groupedColumns
        },

        calculateGroupedColumns(group) {
            const visibleChildren =
                group?.columns?.filter((column) => !column.isHidden) ?? []

            if (visibleChildren.length === 0) {
                return {
                    hidden: true,
                    checked: false,
                    disabled: false,
                    indeterminate: false,
                }
            }

            const toggleableChildren = group.columns.filter(
                (column) => !column.isHidden && column.isToggleable !== false,
            )

            if (toggleableChildren.length === 0) {
                return { checked: true, disabled: true, indeterminate: false }
            }

            const toggledChildren = toggleableChildren.filter(
                (column) => column.isToggled,
            ).length
            const nonToggleableChildren = group.columns.filter(
                (column) => !column.isHidden && column.isToggleable === false,
            )

            if (toggledChildren === 0 && nonToggleableChildren.length > 0) {
                return { checked: true, disabled: false, indeterminate: true }
            }

            if (toggledChildren === 0) {
                return { checked: false, disabled: false, indeterminate: false }
            }

            if (toggledChildren === toggleableChildren.length) {
                return { checked: true, disabled: false, indeterminate: false }
            }

            return { checked: true, disabled: false, indeterminate: true }
        },

        getColumn(name, groupName = null) {
            if (groupName) {
                const group = this.deferredColumns.find(
                    (group) =>
                        group.type === 'group' && group.name === groupName,
                )

                return group?.columns?.find((column) => column.name === name)
            }

            return this.deferredColumns.find((column) => column.name === name)
        },

        toggleGroup(groupName) {
            const group = this.deferredColumns.find(
                (group) => group.type === 'group' && group.name === groupName,
            )

            if (!group?.columns) {
                return
            }

            const groupedColumns = this.calculateGroupedColumns(group)

            if (groupedColumns.disabled) {
                return
            }

            const toggleableChildren = group.columns.filter(
                (column) => column.isToggleable !== false,
            )
            const anyChildOn = toggleableChildren.some(
                (column) => column.isToggled,
            )
            const newValue = groupedColumns.indeterminate ? true : !anyChildOn

            group.columns
                .filter((column) => column.isToggleable !== false)
                .forEach((column) => {
                    column.isToggled = newValue
                })

            this.deferredColumns = [...this.deferredColumns]

            if (this.isLive) {
                this.applyTableColumnManager()
            }
        },

        toggleColumn(name, groupName = null) {
            const column = this.getColumn(name, groupName)

            if (!column || column.isToggleable === false) {
                return
            }

            column.isToggled = !column.isToggled
            this.deferredColumns = [...this.deferredColumns]

            if (this.isLive) {
                this.applyTableColumnManager()
            }
        },

        reorderColumns(sortedIds) {
            const newOrder = sortedIds.map(parseSortableId)
            this.reorderTopLevel(newOrder)
            this.hasReordered = true

            if (this.isLive) {
                return this.applyTableColumnManager()
            }
        },

        reorderGroupColumns(sortedIds, groupName) {
            const group = this.deferredColumns.find(
                (column) =>
                    column.type === 'group' && column.name === groupName,
            )

            if (!group) {
                return
            }

            const newOrder = sortedIds.map(parseSortableId)
            group.columns = reorderItems(
                group.columns,
                newOrder,
                (column, _type, name) => column.name === name,
            )
            this.deferredColumns = [...this.deferredColumns]
            this.hasReordered = true

            if (this.isLive) {
                return this.applyTableColumnManager()
            }
        },

        getVisibleColumns(groupName = null) {
            const columns =
                groupName === null
                    ? this.deferredColumns
                    : (this.deferredColumns.find(
                          (column) =>
                              column.type === 'group' &&
                              column.name === groupName,
                      )?.columns ?? [])

            return columns.filter((column) => !column.isHidden && column.label)
        },

        getColumnLabel(column) {
            const element = document.createElement('span')
            element.innerHTML = column.label

            return element.textContent
        },

        getColumnKey(column) {
            return JSON.stringify([column.type, column.name])
        },

        syncGroupCheckboxIndeterminate(checkbox, groupName) {
            checkbox.indeterminate =
                this.groupedColumns[groupName]?.indeterminate || false
        },

        getColumnPosition(column, groupName = null) {
            return (
                this.getVisibleColumns(groupName).findIndex(
                    (item) =>
                        item.type === column.type && item.name === column.name,
                ) + 1
            )
        },

        canMoveColumn(column, direction, groupName = null) {
            const position = this.getColumnPosition(column, groupName)

            return (
                position > 0 &&
                (direction === 'up'
                    ? position > 1
                    : position < this.getVisibleColumns(groupName).length)
            )
        },

        async moveColumn(column, direction, groupName, button, announcement) {
            if (
                this.isLoading ||
                !this.canMoveColumn(column, direction, groupName)
            ) {
                return
            }

            const columns = this.getVisibleColumns(groupName)
            const index = this.getColumnPosition(column, groupName) - 1
            const nextIndex = index + (direction === 'up' ? -1 : 1)
            ;[columns[index], columns[nextIndex]] = [
                columns[nextIndex],
                columns[index],
            ]

            const hadFocus = document.activeElement === button
            const focusRevision = this.focusRevision
            const controls = button.parentElement
            const sortedIds = columns.map(
                (column) => `${column.type}::${column.name}`,
            )
            this.reorderAnnouncement = ''

            const applied =
                groupName === null
                    ? this.reorderColumns(sortedIds)
                    : this.reorderGroupColumns(sortedIds, groupName)

            this.$nextTick(() => {
                if (
                    !hadFocus ||
                    this.focusRevision !== focusRevision ||
                    !controls.getClientRects().length ||
                    (document.activeElement !== button &&
                        document.activeElement !== document.body)
                ) {
                    return
                }

                if (button.disabled) {
                    controls.querySelector('button:not(:disabled)')?.focus()
                } else {
                    button.focus()
                }
            })

            if (this.isLive && !(await applied)) {
                return
            }

            if (this.getColumnPosition(column, groupName) !== nextIndex + 1) {
                return
            }

            this.reorderAnnouncement = announcement
                .replace(':column', this.getColumnLabel(column))
                .replace(':position', nextIndex + 1)
                .replace(':count', columns.length)
                .replace(
                    ':group',
                    groupName === null
                        ? ''
                        : this.getColumnLabel({ label: groupName }),
                )
        },

        reorderTopLevel(newOrder) {
            this.deferredColumns = reorderItems(
                this.deferredColumns,
                newOrder,
                (column, type, name) => {
                    if (type === 'group') {
                        return column.type === 'group' && column.name === name
                    } else if (type === 'column') {
                        return column.type !== 'group' && column.name === name
                    }
                    return false
                },
            )
        },

        async applyTableColumnManager() {
            this.applyDropdownRevision = this.dropdownRevision
            this.isLoading = true

            try {
                this.columns = JSON.parse(JSON.stringify(this.deferredColumns))

                await this.$wire.call(
                    'applyTableColumnManager',
                    this.columns,
                    this.hasReordered,
                )

                this.hasReordered = false
                this.error = undefined

                return true
            } catch (error) {
                this.error = 'Failed to update column visibility'

                console.error('Table toggle columns error:', error)

                return false
            } finally {
                this.isLoading = false
            }
        },

        closeDropdown() {
            const panel = this.dropdownPanel

            if (
                !this.$el.isConnected ||
                this.$el.closest('.fi-dropdown-panel') !== panel ||
                panel?.style.display !== 'block'
            ) {
                return
            }

            const dropdown = window.Alpine.$data(panel.closest('.fi-dropdown'))
            const shouldFocusTrigger =
                document.activeElement === document.body ||
                panel.contains(document.activeElement)

            dropdown?.close()

            if (shouldFocusTrigger) {
                dropdown?.getTrigger()?.focus()
            }
        },

        resetDeferredColumns() {
            this.deferredColumns = JSON.parse(JSON.stringify(this.columns))
            this.hasReordered = false
            this.reorderAnnouncement = ''
        },

        destroy() {
            this.dropdownRevision++
            this.removeApplyCommitHook?.()
            this.dropdownPanel?.removeEventListener(
                'dropdown-opened',
                this.dropdownOpenedListener,
            )
        },
    }
}
