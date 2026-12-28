import type { Reorder, ReorderDraft } from '@ui-sdk/core'
import {
    createMenuController,
    Menu,
    MenuContent,
    MenuItem,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import { createParts, usePart, usePrimitive } from '@ui-sdk/react/primitive'
import {
    Component,
    createRef,
    type ReactNode,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import { reorderList } from '../core/reorder-list'
import { Icon } from './icon'
import { useTranslations } from './translations'
import type { Entry } from './upload-queue'

const { Item } = createParts(reorderList, { root: 'ul', item: 'li' })

// Measure before React moves the DOM nodes, including when rows have different heights.
class FileRow extends Component<{
    id: string
    index: number
    grid: boolean
    children: ReactNode
}> {
    element = createRef<HTMLLIElement>()
    animation?: Animation

    getSnapshotBeforeUpdate(previous: FileRow['props']) {
        if (
            previous.index === this.props.index ||
            matchMedia('(prefers-reduced-motion: reduce)').matches
        )
            return null
        return this.element.current!.getBoundingClientRect()
    }

    componentDidUpdate(
        _previous: FileRow['props'],
        _state: unknown,
        before: DOMRect | null,
    ) {
        const item = this.element.current!
        if (before) this.animation?.cancel()
        if (!before || item.hasAttribute('data-dragging')) return
        const after = item.getBoundingClientRect()
        this.animation = item.animate(
            [
                {
                    translate: `${before.left - after.left}px ${before.top - after.top}px`,
                },
                { translate: '0 0' },
            ],
            { duration: 150, easing: 'ease-out' },
        )
    }

    render() {
        return (
            <Item
                ref={this.element}
                value={this.props.id}
                data-grid={this.props.grid || undefined}
                className="fi-fo-file-upload-item"
            >
                {this.props.children}
            </Item>
        )
    }
}

interface HandleProps {
    id: string
    name: string
    index: number
    count: number
    reorder: Reorder
    moving: ReorderDraft | null
}

function ReorderHandle({
    id,
    name,
    index,
    count,
    reorder,
    moving,
}: HandleProps) {
    const t = useTranslations()
    const [menu] = useState(() => createMenuController())
    const dragged = useRef(false)
    const keyboardMove = moving?.key === id && !moving.pointer

    useLayoutEffect(() => {
        if (moving?.pointer && moving.key === id) dragged.current = true
    }, [moving, id])

    useLayoutEffect(() => {
        if (!keyboardMove) return

        // A press on another handle prevents the default focus change.
        const cancel = () => reorder.cancel()
        document.addEventListener('pointerdown', cancel, true)
        return () => document.removeEventListener('pointerdown', cancel, true)
    }, [keyboardMove, reorder])

    return (
        <Menu
            controller={menu}
            onAction={(action) => {
                reorder.move(id, index + (action === 'earlier' ? -1 : 1))
            }}
        >
            <MenuTrigger
                className="fi-fo-file-upload-item-handle"
                aria-label={t(
                    'filament-forms::components.file_upload.actions.reorder.label',
                    { name },
                )}
                title={t(
                    'filament-forms::components.file_upload.actions.reorder.tooltip',
                )}
                aria-description={t(
                    'filament-forms::components.file_upload.actions.reorder.description',
                )}
                onPointerDown={(event) => {
                    dragged.current = false
                    reorder.pointerdown(event.nativeEvent, id)
                    // Wait for a click before opening the menu. A press can still become a drag.
                    event.preventDefault()
                }}
                onClick={(event) => {
                    event.preventDefault()
                    if (event.detail && dragged.current) return
                    if (menu.isOpen()) menu.close()
                    else
                        void menu.open({
                            focus: event.detail ? 'popup' : 'first',
                        })
                }}
                onBlur={(event) => {
                    if (keyboardMove && event.relatedTarget) reorder.cancel()
                }}
                onKeyDown={(event) => {
                    if (event.key === ' ' || moving?.key === id) {
                        if (event.key === 'Tab') reorder.cancel()
                        else if (reorder.keydown(event.nativeEvent, id))
                            event.preventDefault()
                    }
                }}
            >
                <Icon alias="forms::components.file-upload.actions.reorder" />
            </MenuTrigger>
            <MenuContent
                className="fi-dropdown-panel fi-fo-file-upload-item-menu"
                sideOffset={4}
            >
                <MenuItem value="earlier" disabled={index === 0}>
                    {t(
                        'filament-forms::components.file_upload.actions.move_earlier.label',
                    )}
                </MenuItem>
                <MenuItem value="later" disabled={index === count - 1}>
                    {t(
                        'filament-forms::components.file_upload.actions.move_later.label',
                    )}
                </MenuItem>
            </MenuContent>
        </Menu>
    )
}

interface UploadListProps {
    label: string
    entries: Entry[]
    grid: boolean
    reorderable: boolean
    onReorder: (order: string[]) => void
    children: (entry: Entry, name: string, handle: ReactNode) => ReactNode
}

export function UploadList({
    label,
    entries,
    grid,
    reorderable,
    onReorder,
    children,
}: UploadListProps) {
    const t = useTranslations()
    const files = new Map(entries.map((entry) => [String(entry.id), entry]))
    const value = [...files.keys()]
    const list = usePrimitive(reorderList, {
        value,
        grid,
        translate: t,
        onValueChange: onReorder,
        labelFor: (key) =>
            files.get(key)?.transfer?.name ?? files.get(key)?.saved?.name,
    })
    const reorder = list.api
    const membership = value.toSorted().join(',')
    useLayoutEffect(
        () => () => reorder.cancel(),
        [reorder, membership, reorderable],
    )

    return usePart(
        list,
        'root',
        {},
        {
            className: 'fi-fo-file-upload-list',
            'aria-label': label,
            children: ({ order, moving }) => {
                const visible =
                    order.length === files.size &&
                    order.every((id) => files.has(id))
                        ? order
                        : value
                return visible.map((id, index) => {
                    const entry = files.get(id)!
                    const name =
                        entry.transfer?.name ??
                        entry.saved?.name ??
                        t(
                            'filament-forms::components.file_upload.file_position',
                            { position: index + 1 },
                        )
                    const handle = reorderable && (
                        <ReorderHandle
                            id={id}
                            name={name}
                            index={index}
                            count={entries.length}
                            reorder={reorder}
                            moving={moving}
                        />
                    )
                    return (
                        <FileRow key={id} id={id} index={index} grid={grid}>
                            {children(entry, name, handle)}
                        </FileRow>
                    )
                })
            },
        },
        'ul',
    )
}
