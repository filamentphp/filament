import {
    createChange,
    createReorder,
    definePrimitive,
    type ReorderDraft,
} from '@ui-sdk/core'

interface ReorderListOptions {
    value: string[]
    grid: boolean
    labelFor: (key: string) => string | undefined
    onValueChange: (order: string[]) => void
}

/** A list or grid of keyed items that the pointer or keyboard can reorder. */
export const reorderList = definePrimitive({
    name: 'reorder-list',
    options: {
        value: 'list',
        grid: 'boolean',
        labelFor: 'action',
        onValueChange: 'callback',
    },
    controlled: ['value'],
    state: ({ value }: ReorderListOptions) => ({
        value,
        moving: null as ReorderDraft | null,
    }),
    sync: ({ value }) => ({ value }),
    api: (context) => {
        const change = createChange(context)
        return createReorder(context, {
            slot: 'item',
            key: 'value',
            draft: 'moving',
            preview: true,
            orientation: () => (context.options().grid ? 'grid' : 'vertical'),
            label: (key) => context.options().labelFor(key),
            set: (order, details) => change('value', order, details),
        })
    },
    slots: (slot) => ({
        root: slot<{}, { order: string[]; moving: ReorderDraft | null }>({
            state: (state, { api }) => ({
                order: api.order(state),
                moving: state.moving,
            }),
        }),
        item: slot<{ value: string }>({
            props: { value: 'string' },
            attrs: (state, { key, api }) => ({
                'data-moving': api.moving(state, key) ? '' : undefined,
                'data-dragging': api.dragging(state, key) ? '' : undefined,
            }),
            bind: (element, part) => part.api.bind(element, part),
        }),
    }),
    agent: { actions: [] },
})
