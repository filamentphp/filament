import type { Reorder, ReorderDraft } from '@ui-sdk/core'
import { Component, type HTMLAttributes } from 'react'

import { sameValue } from '../core/expression'

export function reorderHandle(
    reorder: Reorder,
    moving: ReorderDraft | null,
    item: string,
    busy: boolean,
    pickUp?: () => void,
): HTMLAttributes<HTMLElement> {
    return {
        onPointerDown(event) {
            if (
                busy ||
                moving ||
                event.currentTarget.matches(':disabled, [aria-disabled=true]')
            )
                return
            pickUp?.()
            reorder.pointerdown(event.nativeEvent, item)
        },
        onBlur(event) {
            if (moving?.key === item && event.relatedTarget) reorder.cancel()
        },
        onKeyDown(event) {
            if (
                busy ||
                event.currentTarget.matches(':disabled, [aria-disabled=true]')
            )
                return
            if (
                event.key === ' ' ||
                event.key === 'Enter' ||
                moving?.key === item
            ) {
                if (!moving) pickUp?.()
                if (event.key === 'Tab') reorder.cancel()
                else if (reorder.keydown(event.nativeEvent, item)) {
                    // The toolbar's arrow keys would move focus off the picked-up item.
                    event.preventDefault()
                    event.stopPropagation()
                }
            }
        },
    }
}

// Measure immediately before React moves the rows. A collapse or validation error can change their heights between moves.
export class ReorderAnimation extends Component<{
    elements: Map<string, HTMLElement>
    order: string[]
}> {
    animations: Animation[] = []

    getSnapshotBeforeUpdate(previous: ReorderAnimation['props']) {
        const { order, elements } = this.props
        if (sameValue(previous.order, order)) return null
        if (
            previous.order.length !== order.length ||
            matchMedia('(prefers-reduced-motion: reduce)').matches
        )
            return []

        return Array.from(elements.values(), (element) => ({
            element,
            position: element.getBoundingClientRect(),
        }))
    }

    componentDidUpdate(
        _previous: ReorderAnimation['props'],
        _state: unknown,
        before: ReturnType<ReorderAnimation['getSnapshotBeforeUpdate']>,
    ) {
        if (!before) return
        this.cancel()
        for (const { element, position } of before) {
            if (!element.isConnected || element.hasAttribute('data-dragging'))
                continue
            const after = element.getBoundingClientRect()
            const x = position.left - after.left
            const y = position.top - after.top
            if (x || y)
                this.animations.push(
                    element.animate(
                        [{ translate: `${x}px ${y}px` }, { translate: '0 0' }],
                        { duration: 300, easing: 'ease-out' },
                    ),
                )
        }
    }

    cancel() {
        for (const animation of this.animations) animation.cancel()
        this.animations = []
    }

    componentWillUnmount() {
        this.cancel()
    }

    render() {
        return null
    }
}
