import {
    type Command,
    type Extensions,
    findParentNode,
    Mark,
    Node,
    type Range,
} from '@tiptap/core'
import {
    Details,
    DetailsContent,
    DetailsSummary,
} from '@tiptap/extension-details'
import Highlight from '@tiptap/extension-highlight'
import Subscript from '@tiptap/extension-subscript'
import Superscript from '@tiptap/extension-superscript'
import {
    Table,
    TableCell,
    TableHeader,
    TableRow,
} from '@tiptap/extension-table'
import TextAlign from '@tiptap/extension-text-align'
import { Fragment, type Node as DocumentNode, Slice } from '@tiptap/pm/model'
import { Plugin, Selection } from '@tiptap/pm/state'
import { findTable, TableMap } from '@tiptap/pm/tables'
import { AttrStep } from '@tiptap/pm/transform'

import { safeColor } from './rich-content'
import type { Translate } from './translations'

interface GridOptions {
    columns?: number[]
    fromBreakpoint?: string
    coordinates?: Range | null
}

declare module '@tiptap/core' {
    interface Commands<ReturnType> {
        grid: {
            insertGrid: (options?: GridOptions) => ReturnType
            addGridColumnBefore: () => ReturnType
            addGridColumnAfter: () => ReturnType
            deleteGridColumn: () => ReturnType
            deleteGrid: () => ReturnType
        }
        lead: { toggleLead: () => ReturnType }
        small: {
            setSmall: () => ReturnType
            toggleSmall: () => ReturnType
            unsetSmall: () => ReturnType
        }
        textColor: {
            setTextColor: (options: { color: string }) => ReturnType
            unsetTextColor: () => ReturnType
        }
    }
}

function positiveInteger(value: unknown, maximum: number, fallback = 1) {
    const number =
        typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : value
    return typeof number === 'number' &&
        Number.isInteger(number) &&
        number > 0 &&
        number <= maximum
        ? number
        : fallback
}

const maximumColumns = 12
const breakpoints = ['default', 'sm', 'md', 'lg', 'xl', '2xl']

function breakpoint(value: unknown) {
    return typeof value === 'string' && breakpoints.includes(value)
        ? value
        : 'md'
}

const gridColumn = Node.create({
    name: 'gridColumn',
    content: 'block+',
    isolating: true,
    addAttributes: () => ({
        'data-col-span': {
            default: 1,
            parseHTML: (element) =>
                positiveInteger(
                    element.getAttribute('data-col-span'),
                    maximumColumns,
                ),
        },
    }),
    parseHTML: () => [{ tag: 'div.grid-layout-col' }],
    renderHTML({ node }) {
        const span = columnSpan(node)
        return [
            'div',
            {
                class: 'grid-layout-col',
                'data-col-span': span,
                style: `--col-span: span ${span} / span ${span}`,
            },
            0,
        ]
    },
})

function columnSpan(column: DocumentNode) {
    return positiveInteger(column.attrs['data-col-span'], maximumColumns)
}

const findGrid = findParentNode((node) => node.type.name === 'grid')

function gridContext(selection: Selection) {
    const grid = findGrid(selection)
    if (!grid) return
    const index = selection.$from.index(grid.depth)
    const column = grid.node.maybeChild(index)
    if (!column) return
    const position = selection.$from.before(grid.depth + 1)
    return { grid, column, index, position }
}

function addGridColumn(after: boolean): Command {
    return ({ tr, dispatch, editor }) => {
        const context = gridContext(tr.selection)
        if (!context) return false
        const { grid, column, position } = context
        if (
            grid.node.childCount >= maximumColumns ||
            grid.node.children.some((child) => columnSpan(child) !== 1)
        )
            return false

        if (dispatch) {
            const newColumn = editor.schema.nodes.gridColumn.createAndFill()
            if (!newColumn) return false
            tr.setNodeAttribute(grid.pos, 'data-cols', grid.node.childCount + 1)
                .insert(
                    after ? position + column.nodeSize : position,
                    newColumn,
                )
                .scrollIntoView()
        }
        return true
    }
}

function greatestCommonDivisor(first: number, second: number): number {
    return second ? greatestCommonDivisor(second, first % second) : first
}

const grid = Node.create({
    name: 'grid',
    group: 'block',
    content: `gridColumn{1,${maximumColumns}}`,
    defining: true,
    isolating: true,
    allowGapCursor: false,
    addAttributes: () => ({
        'data-cols': {
            default: 2,
            parseHTML: (element) =>
                positiveInteger(
                    element.getAttribute('data-cols'),
                    maximumColumns * 2,
                    2,
                ),
        },
        'data-from-breakpoint': {
            default: 'md',
            parseHTML: (element) =>
                breakpoint(element.getAttribute('data-from-breakpoint')),
        },
    }),
    parseHTML: () => [{ tag: 'div.grid-layout' }],
    renderHTML({ node }) {
        const columns = positiveInteger(
            node.attrs['data-cols'],
            maximumColumns * 2,
            2,
        )
        return [
            'div',
            {
                class: 'grid-layout',
                'data-cols': columns,
                'data-from-breakpoint': breakpoint(
                    node.attrs['data-from-breakpoint'],
                ),
                style: `--cols: repeat(${columns}, minmax(0, 1fr))`,
            },
            0,
        ]
    },
    addCommands() {
        return {
            insertGrid:
                ({ columns = [1, 1], fromBreakpoint, coordinates } = {}) =>
                ({ tr, dispatch, editor }) => {
                    if (
                        !columns.length ||
                        columns.length > maximumColumns ||
                        columns.some(
                            (span) =>
                                positiveInteger(span, maximumColumns) !== span,
                        )
                    )
                        return false
                    const total = columns.reduce((sum, span) => sum + span, 0)
                    if (total > maximumColumns * 2) return false
                    if (!dispatch) return true

                    const children: DocumentNode[] = []
                    for (const span of columns) {
                        const column =
                            editor.schema.nodes.gridColumn.createAndFill({
                                'data-col-span': span,
                            })
                        if (!column) return false
                        children.push(column)
                    }
                    const node = editor.schema.nodes.grid.createChecked(
                        {
                            'data-cols': total,
                            'data-from-breakpoint': breakpoint(fromBreakpoint),
                        },
                        children,
                    )
                    const offset = coordinates?.from ?? tr.selection.from + 1
                    if (coordinates)
                        tr.replaceRangeWith(
                            coordinates.from,
                            coordinates.to,
                            node,
                        )
                    else tr.replaceSelectionWith(node)
                    tr.setSelection(
                        Selection.near(tr.doc.resolve(offset)),
                    ).scrollIntoView()
                    return true
                },
            addGridColumnBefore: () => addGridColumn(false),
            addGridColumnAfter: () => addGridColumn(true),
            deleteGridColumn:
                () =>
                ({ tr, dispatch }) => {
                    const context = gridContext(tr.selection)
                    if (!context || context.grid.node.childCount <= 1)
                        return false
                    if (!dispatch) return true

                    const { grid, column, position, index } = context
                    const spans = grid.node.children.map(columnSpan)
                    spans.splice(index, 1)
                    const divisor = spans.reduce(greatestCommonDivisor)
                    const total = spans.reduce(
                        (sum, span) => sum + span / divisor,
                        0,
                    )
                    if (divisor > 1) {
                        grid.node.forEach((child, offset, childIndex) => {
                            if (childIndex !== index)
                                tr.setNodeAttribute(
                                    grid.start + offset,
                                    'data-col-span',
                                    columnSpan(child) / divisor,
                                )
                        })
                    }
                    tr.setNodeAttribute(
                        grid.pos,
                        'data-cols',
                        Math.min(total, maximumColumns * 2),
                    )
                        .delete(position, position + column.nodeSize)
                        .setSelection(Selection.near(tr.doc.resolve(position)))
                        .scrollIntoView()
                    return true
                },
            deleteGrid:
                () =>
                ({ tr, dispatch }) => {
                    const grid = findGrid(tr.selection)
                    if (!grid) return false
                    if (dispatch) {
                        const blocks = grid.node.children.flatMap(
                            (column) => column.children,
                        )
                        tr.replaceWith(
                            grid.pos,
                            grid.pos + grid.node.nodeSize,
                            blocks,
                        )
                            .setSelection(
                                Selection.near(tr.doc.resolve(grid.pos)),
                            )
                            .scrollIntoView()
                    }
                    return true
                },
        }
    },
})

const small = Mark.create({
    name: 'small',
    parseHTML: () => [{ tag: 'small' }],
    renderHTML: () => ['small', 0],
    addCommands() {
        return {
            setSmall:
                () =>
                ({ commands }) =>
                    commands.setMark(this.name),
            toggleSmall:
                () =>
                ({ commands }) =>
                    commands.toggleMark(this.name),
            unsetSmall:
                () =>
                ({ commands }) =>
                    commands.unsetMark(this.name),
        }
    },
})

const lead = Node.create({
    name: 'lead',
    group: 'block',
    content: 'block+',
    parseHTML: () => [{ tag: 'div.lead' }],
    renderHTML: () => ['div', { class: 'lead' }, 0],
    addCommands() {
        return {
            toggleLead:
                () =>
                ({ commands }) =>
                    commands.toggleWrap(this.name),
        }
    },
})

interface TextColors {
    current: Record<string, { color: string; darkColor: string }>
}

// Keep the palette on the field so changes also affect marks TipTap hasn't redrawn.
export function paletteStyle(colors: TextColors['current']) {
    const style: Record<string, string> = {}
    for (const [key, { color, darkColor }] of Object.entries(colors)) {
        if (!safeColor(color) || !safeColor(darkColor)) continue
        style[`--fi-editor-light-${key}`] = color
        style[`--fi-editor-dark-${key}`] = darkColor
    }
    return style
}

function textColor(colors: TextColors) {
    function resolve(value: unknown) {
        if (typeof value !== 'string' || !value) return
        const literal = safeColor(value)
        if (
            !literal &&
            !(
                Object.hasOwn(colors.current, value) &&
                /^[a-z\d_-]{1,128}$/i.test(value)
            )
        )
            return
        const key = CSS.escape(value)
        const fallback = literal ? value : 'inherit'
        return {
            class: 'color',
            'data-color': value,
            style: `--color: var(--fi-editor-light-${key}, ${fallback}); --dark-color: var(--fi-editor-dark-${key}, ${fallback})`,
        }
    }

    return Mark.create({
        name: 'textColor',
        addAttributes: () => ({
            'data-color': {
                default: null,
                parseHTML: (element) => element.getAttribute('data-color'),
            },
        }),
        parseHTML: () => [
            {
                tag: 'span.color[data-color]',
                getAttrs: (element) =>
                    resolve(element.getAttribute('data-color')) ? null : false,
            },
        ],
        renderHTML: ({ mark }) => [
            'span',
            resolve(mark.attrs['data-color']) ?? {},
            0,
        ],
        addCommands() {
            return {
                setTextColor:
                    ({ color }) =>
                    ({ commands }) =>
                        !!resolve(color) &&
                        commands.setMark(this.name, { 'data-color': color }),
                unsetTextColor:
                    () =>
                    ({ commands }) =>
                        commands.unsetMark(this.name),
            }
        },
    })
}

const maximumTableSpan = 100
const maximumColumnWidth = 10_000

function tableSpan(name: string) {
    return {
        default: 1,
        parseHTML: (element: HTMLElement) =>
            positiveInteger(element.getAttribute(name), maximumTableSpan),
    }
}

const cellAttributes = {
    colspan: tableSpan('colspan'),
    rowspan: tableSpan('rowspan'),
    colwidth: {
        default: null,
        parseHTML(element: HTMLElement) {
            const value =
                element.getAttribute('data-colwidth') ??
                element.getAttribute('colwidth')
            if (
                !value ||
                value.length > maximumTableSpan * 6 ||
                !/^\d+(,\d+)*$/.test(value)
            )
                return null
            const widths = value.split(',').map(Number)
            const span = positiveInteger(
                element.getAttribute('colspan'),
                maximumTableSpan,
            )
            return widths.length === span &&
                widths.every((width) => width <= maximumColumnWidth)
                ? widths
                : null
        },
    },
}

// ProseMirror expands pasted rows to a rectangle before dispatching a transaction.
// Count cells covered by earlier rows, including those in a partial table selection.
function tableFits(rows: readonly DocumentNode[], checkWidths = true) {
    const widths: number[] = []
    let maximum = 0
    for (const [index, row] of rows.entries()) {
        for (const cell of row.children) {
            const { colspan, rowspan, colwidth } = cell.attrs
            if (
                positiveInteger(colspan, maximumTableSpan) !== colspan ||
                positiveInteger(rowspan, maximumTableSpan) !== rowspan
            )
                return false
            if (
                checkWidths &&
                colwidth !== null &&
                (!Array.isArray(colwidth) ||
                    colwidth.length !== colspan ||
                    !colwidth.every(
                        (width) =>
                            Number.isInteger(width) &&
                            width >= 0 &&
                            width <= maximumColumnWidth,
                    ))
            )
                return false
            for (let offset = index; offset < index + rowspan; offset++) {
                widths[offset] = (widths[offset] ?? 0) + colspan
                maximum = Math.max(maximum, widths[offset])
            }
            if (
                maximum > maximumTableSpan ||
                maximum * Math.max(rows.length, widths.length) > 10_000
            )
                return false
        }
    }
    return true
}

function growTable(command: Command, axis: 'row' | 'column'): Command {
    return (props) => {
        const table = findTable(props.state.selection.$head)
        if (!table) return false
        const { width, height } = TableMap.get(table.node)
        const columns = axis === 'column' ? width + 1 : width
        const rows = axis === 'row' ? height + 1 : height
        return (
            columns <= maximumTableSpan &&
            columns * rows <= 10_000 &&
            command(props)
        )
    }
}

const table = Table.extend({
    addCommands() {
        const commands = this.parent!()
        return {
            ...commands,
            addColumnBefore: () =>
                growTable(commands.addColumnBefore!(), 'column'),
            addColumnAfter: () =>
                growTable(commands.addColumnAfter!(), 'column'),
            addRowBefore: () => growTable(commands.addRowBefore!(), 'row'),
            addRowAfter: () => growTable(commands.addRowAfter!(), 'row'),
        }
    },
    addProseMirrorPlugins() {
        return [
            ...(this.parent?.() ?? []),
            new Plugin({
                filterTransaction(transaction, state) {
                    if (!transaction.docChanged) return true
                    const { doc } = transaction
                    let range = transaction.changedRange()
                    // Attribute steps have no position map, even when they change a span.
                    for (const [index, step] of transaction.steps.entries()) {
                        if (
                            !(step instanceof AttrStep) ||
                            (step.attr !== 'colspan' && step.attr !== 'rowspan')
                        )
                            continue
                        const position = transaction.mapping
                            .slice(index + 1)
                            .map(step.pos)
                        range = {
                            from: Math.min(range?.from ?? position, position),
                            to: Math.max(range?.to ?? position, position),
                        }
                    }
                    if (!range) return true
                    const start = doc.resolve(range.from)
                    if (start.parent.inlineContent && range.to <= start.end())
                        return true

                    // Pasting into a cell can enlarge the destination beyond the pasted rectangle.
                    let valid = true
                    doc.nodesBetween(range.from, range.to, (node) => {
                        if (
                            node.type === state.schema.nodes.table &&
                            !tableFits(node.children, false)
                        )
                            valid = false
                        return valid
                    })
                    return valid
                },
                props: {
                    transformPasted(slice, view) {
                        const { schema } = view.state
                        const { content } = slice
                        const role = content.firstChild?.type.spec.tableRole
                        let valid = true
                        if (role === 'row') valid = tableFits(content.content)
                        if (role === 'cell' || role === 'header_cell')
                            valid = tableFits([
                                schema.nodes.tableRow.create(null, content),
                            ])
                        content.descendants((node) => {
                            if (
                                node.type === schema.nodes.table &&
                                !tableFits(node.children)
                            )
                                valid = false
                            return valid
                        })
                        if (valid) return slice
                        const text = content.textBetween(0, content.size, '\n')
                        return text
                            ? new Slice(Fragment.from(schema.text(text)), 0, 0)
                            : Slice.empty
                    },
                },
                appendTransaction(_, previous, state) {
                    if (previous.doc === state.doc) return
                    const from = previous.doc.content.findDiffStart(
                        state.doc.content,
                    )
                    if (from === null) return
                    const end = previous.doc.content.findDiffEnd(
                        state.doc.content,
                    )
                    const transaction = state.tr
                    // Resizing a merged cell can produce fractional widths. Zero is an unsized column.
                    state.doc.nodesBetween(
                        from,
                        Math.max(from, end?.b ?? from),
                        (node, position) => {
                            if (
                                node.type !== state.schema.nodes.tableCell &&
                                node.type !== state.schema.nodes.tableHeader
                            )
                                return
                            const widths = node.attrs.colwidth
                            if (!Array.isArray(widths)) return
                            const bounded = widths.map((width) =>
                                Number.isFinite(width)
                                    ? Math.min(
                                          maximumColumnWidth,
                                          Math.max(0, Math.round(width)),
                                      )
                                    : 0,
                            )
                            if (
                                bounded.some(
                                    (width, index) => width !== widths[index],
                                )
                            )
                                transaction.setNodeAttribute(
                                    position,
                                    'colwidth',
                                    bounded,
                                )
                        },
                    )
                    if (transaction.docChanged) return transaction
                },
            }),
        ]
    },
}).configure({ resizable: true })

export function formattingExtensions(
    colors: TextColors,
    t: Translate,
): Extensions {
    return [
        Details.configure({
            renderToggleButton({ element, isOpen }) {
                element.setAttribute('contenteditable', 'false')
                element.setAttribute('aria-expanded', String(isOpen))
                element.setAttribute(
                    'aria-label',
                    t(
                        isOpen
                            ? 'filament-forms::components.rich_editor.details.collapse'
                            : 'filament-forms::components.rich_editor.details.expand',
                    ),
                )
                // Let the button handle activation before the editor's keymap sees it.
                element.onkeydown = (event) => {
                    if (event.key === 'Enter' || event.key === ' ')
                        event.stopPropagation()
                }
            },
        }),
        DetailsSummary,
        DetailsContent,
        grid,
        gridColumn,
        Highlight,
        lead,
        small,
        Subscript,
        Superscript,
        table,
        TableRow,
        TableCell.extend({
            addAttributes() {
                return { ...this.parent?.(), ...cellAttributes }
            },
        }),
        TableHeader.extend({
            addAttributes() {
                return { ...this.parent?.(), ...cellAttributes }
            },
        }),
        TextAlign.configure({
            types: ['heading', 'paragraph'],
            alignments: ['start', 'center', 'end', 'justify', 'left', 'right'],
            defaultAlignment: 'start',
        }),
        textColor(colors),
    ]
}
