import type { TextContent } from '../core/contract'
import { sanitizeRichContent } from './rich-content'

export function OptionLabel({ label }: { label: TextContent }) {
    if (typeof label === 'string') {
        return label
    }

    const { html } = sanitizeRichContent(label.html, {
        inline: true,
        links: false,
        applicationHtml: true,
    })

    return html ? (
        <>
            <span className="fi-sr-only">{label.plain}</span>
            <span
                aria-hidden="true"
                dangerouslySetInnerHTML={{ __html: html }}
            />
        </>
    ) : (
        label.plain
    )
}
