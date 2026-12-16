import DOMPurify from 'dompurify'
import { marked } from 'marked'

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

/** Converts Markdown first, then filters the result before rendering it or reading its text. */
export function sanitizeRichContent(
    source: string,
    { markdown = false, inline = false, links = true } = {},
) {
    if (!DOMPurify.isSupported) {
        return { html: '', plain: '' }
    }

    const parse = inline ? marked.parseInline : marked.parse
    const markup = markdown ? parse(source, { async: false }) : source
    const body = DOMPurify.sanitize(markup, {
        RETURN_DOM: true,
        ALLOWED_TAGS: blockTags,
        ALLOWED_ATTR: ['href'],
        ALLOW_DATA_ATTR: false,
        ALLOW_ARIA_ATTR: false,
    })

    if (!body) {
        return { html: '', plain: '' }
    }

    for (const element of body.querySelectorAll('*')) {
        const tag = element.localName
        if (
            (inline && !inlineTags.includes(tag)) ||
            (tag === 'a' &&
                (!links ||
                    !element.textContent.trim() ||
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
    // Detached DOM trees don't insert line breaks between paragraphs in `innerText`.
    for (const block of body.querySelectorAll(breaks)) {
        block.before(' ')
        block.after(' ')
    }

    return { html, plain: body.textContent.replace(/\s+/g, ' ').trim() }
}
