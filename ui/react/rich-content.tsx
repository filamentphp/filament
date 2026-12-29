import DOMPurify from 'dompurify'
import { marked } from 'marked'
import { useMemo, useSyncExternalStore } from 'react'

import type { TextContent } from '../core/contract'
import { isSafeUrl } from './infolists/entry'

const inlineTags = ['a', 'b', 'br', 'code', 'em', 'i', 'strong']
const breaks =
    'br, hr, p, div, ul, ol, li, blockquote, pre, h1, h2, h3, h4, h5, h6, table, td, th'
const blockTags = [
    ...inlineTags,
    ...breaks.split(', '),
    'del',
    's',
    'span',
    'sub',
    'sup',
    'tbody',
    'tfoot',
    'thead',
    'tr',
    'u',
]

const editorBlocks =
    'details, summary, aside, section, article, figure, figcaption'
const editorTags = [
    ...blockTags,
    ...editorBlocks.split(', '),
    'img',
    'mark',
    'small',
    'ins',
    'kbd',
    'abbr',
    'time',
    'cite',
    'q',
]
const editorAttributes = [
    'href',
    'target',
    'src',
    'alt',
    'width',
    'class',
    'style',
    'data-color',
    'data-cols',
    'data-col-span',
    'data-from-breakpoint',
    'data-type',
    'rowspan',
    'colspan',
    'data-colwidth',
    'start',
]

export function isSafeImageUrl(url: string | null | undefined): url is string {
    return (
        isSafeUrl(url) &&
        !/[\p{Cc}\p{Z}\\]/u.test(url) &&
        !url.startsWith('//') &&
        (!/^[^:/?#]*:/.test(url) || /^https?:\/\/[^/?#]+/i.test(url))
    )
}

export function safeColor(value: unknown) {
    return (
        typeof value === 'string' &&
        value.length <= 128 &&
        /^(?:#(?:[a-f\d]{3,4}|[a-f\d]{6}|[a-f\d]{8})|[a-z]+|(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([a-z\d.,%+ /-]+\))$/i.test(
            value,
        )
    )
}

// Rebuild only the editor's formatting on the detached, sanitized tree.
function formatEditorElement(element: HTMLElement) {
    const tag = element.localName
    if (!element.attributes.length && tag !== 'img') return
    const attributes = Object.fromEntries(
        Array.from(element.attributes, ({ name, value }) => [name, value]),
    )
    const color = element.style.getPropertyValue('--color').trim()
    const darkColor = element.style.getPropertyValue('--dark-color').trim()
    const alignment = element.style.textAlign
    const highlight = element.style.backgroundColor
    for (const name of Object.keys(attributes)) element.removeAttribute(name)

    if (tag === 'img') {
        if (!isSafeImageUrl(attributes.src)) {
            element.replaceWith(attributes.alt ?? '')
            return
        }
        element.setAttribute('src', attributes.src)
        element.setAttribute('alt', attributes.alt ?? '')
        const width = Number(attributes.width)
        if (Number.isInteger(width) && width > 0 && width <= 10000)
            element.setAttribute('width', String(width))
    } else if (tag === 'a' && attributes.href) {
        element.setAttribute('href', attributes.href)
        if (attributes.target === '_blank') {
            element.setAttribute('target', '_blank')
            element.setAttribute('rel', 'noopener noreferrer')
        }
    } else if (
        /^(p|h[1-6])$/.test(tag) &&
        /^(start|center|end|justify|left|right)$/.test(alignment)
    ) {
        element.style.textAlign = alignment
    } else if (tag === 'mark' && safeColor(highlight)) {
        element.style.backgroundColor = highlight
    } else if (
        tag === 'span' &&
        attributes.class === 'color' &&
        attributes['data-color']
    ) {
        if (safeColor(color) && safeColor(darkColor)) {
            element.className = 'color'
            element.dataset.color = attributes['data-color']
            element.style.setProperty('--color', color)
            element.style.setProperty('--dark-color', darkColor)
        }
    } else if (tag === 'div') {
        const columns = Number(attributes['data-cols'])
        const span = Number(attributes['data-col-span'])
        const breakpoint = attributes['data-from-breakpoint']
        if (
            attributes.class === 'grid-layout' &&
            Number.isInteger(columns) &&
            columns > 0 &&
            columns <= 24 &&
            ['default', 'sm', 'md', 'lg', 'xl', '2xl'].includes(breakpoint)
        ) {
            element.className = 'grid-layout'
            element.dataset.fromBreakpoint = breakpoint
            element.style.setProperty(
                '--cols',
                `repeat(${columns}, minmax(0, 1fr))`,
            )
        } else if (
            attributes.class === 'grid-layout-col' &&
            Number.isInteger(span) &&
            span > 0 &&
            span <= 12
        ) {
            element.className = 'grid-layout-col'
            element.style.setProperty(
                '--col-span',
                `span ${span} / span ${span}`,
            )
        } else if (attributes.class === 'lead') element.className = 'lead'
        else if (attributes['data-type'] === 'detailsContent')
            element.dataset.type = 'detailsContent'
    } else if (tag === 'td' || tag === 'th') {
        for (const name of ['rowspan', 'colspan']) {
            const span = Number(attributes[name])
            if (Number.isInteger(span) && span > 1 && span <= 100)
                element.setAttribute(name, String(span))
        }
        const widths = attributes['data-colwidth']?.split(',', 101).map(Number)
        if (
            widths?.length === Number(element.getAttribute('colspan') ?? 1) &&
            widths.every(
                (width) =>
                    Number.isInteger(width) && width > 0 && width <= 10000,
            )
        ) {
            element.style.width = `${widths.reduce((sum, width) => sum + width, 0)}px`
        }
    } else if (tag === 'ol' && /^-?\d{1,10}$/.test(attributes.start))
        element.setAttribute('start', attributes.start)
}

/** Converts Markdown first, then filters the result before rendering it or reading its text. */
export function sanitizeRichContent(
    source: string,
    {
        markdown = false,
        inline = false,
        links = true,
        richContent = false,
    } = {},
) {
    if (!DOMPurify.isSupported) {
        return { html: '', plain: '', blocks: false }
    }

    const parse = inline ? marked.parseInline : marked.parse
    const markup = markdown ? parse(source, { async: false }) : source
    const editor = richContent && !inline && !markdown
    const body = DOMPurify.sanitize(markup, {
        RETURN_DOM: true,
        ALLOWED_TAGS: editor ? editorTags : blockTags,
        ALLOWED_ATTR: editor ? editorAttributes : ['href'],
        ALLOW_DATA_ATTR: false,
        ALLOW_ARIA_ATTR: false,
    })

    if (!body) {
        return { html: '', plain: '', blocks: false }
    }

    for (const element of body.querySelectorAll<HTMLElement>('*')) {
        if (editor) formatEditorElement(element)
        const tag = element.localName
        if (
            (inline && !inlineTags.includes(tag)) ||
            (tag === 'a' &&
                (!links ||
                    (!element.textContent.trim() &&
                        !element.querySelector('img[alt]:not([alt=""])')) ||
                    !isSafeUrl(element.getAttribute('href'))))
        ) {
            // Keep adjacent paragraphs and list items separate when flattening blocks.
            if (element.matches(breaks)) {
                element.before(' ')
                element.after(' ')
            }
            while (element.firstChild) {
                element.before(element.firstChild)
            }
            element.remove()
        } else if (tag !== 'a') {
            element.removeAttribute('href')
        }
    }

    const html = body.innerHTML
    const blockSelector = editor ? `${breaks}, ${editorBlocks}` : breaks
    // A link or button must cover blocks, such as paragraphs and lists, instead of wrapping them.
    const blocks = !!body.querySelector(
        blockSelector
            .split(', ')
            .filter((tag) => tag !== 'br')
            .join(', '),
    )
    // Detached DOM trees don't insert line breaks between paragraphs in `innerText`.
    for (const block of body.querySelectorAll(blockSelector)) {
        block.before(' ')
        block.after(' ')
    }
    for (const image of body.querySelectorAll('img'))
        image.replaceWith(image.alt)

    return {
        html,
        plain: body.textContent.replace(/\s+/g, ' ').trim(),
        blocks,
    }
}

const subscribe = () => () => {}

// DOMPurify needs the browser. Keep the server's fallback until React hydrates it.
export function useHydratedHtml(html?: string | null) {
    return useSyncExternalStore(
        subscribe,
        () => html,
        () => null,
    )
}

export function useInlineContent(content: TextContent | null, links = true) {
    const plain = typeof content === 'string' ? content : (content?.plain ?? '')
    const source = useHydratedHtml(
        typeof content === 'string' ? null : content?.html,
    )
    const html = useMemo(
        () =>
            source && sanitizeRichContent(source, { inline: true, links }).html,
        [source, links],
    )

    return {
        plain,
        label: html ? (
            <span dangerouslySetInnerHTML={{ __html: html }} />
        ) : (
            plain
        ),
    }
}
