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

import { uploadList } from '../core/upload-list'
import type { Entry } from './upload-queue'

const { Item } = createParts(uploadList, { root: 'ul', item: 'li' })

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
                aria-label={`Reorder ${name}`}
                title="Drag to reorder or click for options"
                aria-description="Press Space to pick up, use the arrow keys to move, then Space to drop or Escape to cancel. Enter opens the menu."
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
                <svg
                    width="18"
                    height="18"
                    viewBox="0 0 18 18"
                    fill="currentColor"
                    aria-hidden="true"
                >
                    {[4, 9, 14].map((y) => (
                        <g key={y}>
                            <circle cx="6" cy={y} r="1.5" />
                            <circle cx="12" cy={y} r="1.5" />
                        </g>
                    ))}
                </svg>
            </MenuTrigger>
            <MenuContent
                className="fi-dropdown-panel fi-fo-file-upload-item-menu"
                sideOffset={4}
            >
                <MenuItem value="earlier" disabled={index === 0}>
                    Move earlier
                </MenuItem>
                <MenuItem value="later" disabled={index === count - 1}>
                    Move later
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
    const files = new Map(entries.map((entry) => [String(entry.id), entry]))
    const value = [...files.keys()]
    const list = usePrimitive(uploadList, {
        value,
        grid,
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
                        `file ${index + 1}`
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
