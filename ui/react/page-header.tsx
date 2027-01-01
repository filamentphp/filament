import { Link } from '@inertiajs/react'

import type { ReactNode } from 'react'

import type { Page, TextContent } from '../core/contract'
import { navigationUrl } from './action-effects'
import { Icon } from './icon'
import { useInlineContent } from './rich-content'
import { Schema } from './schema'
import { useLocalization, useTranslations } from './translations'

function Breadcrumb({
    label,
    url,
    first,
    current,
}: {
    label: TextContent
    url?: string
    first: boolean
    current: boolean
}) {
    const { dir } = useLocalization()
    const content = useInlineContent(label, false)
    const href = navigationUrl(url)
    const props = {
        className: 'fi-breadcrumbs-item-label',
        'aria-current': current ? ('page' as const) : undefined,
        children: <bdi>{content.label}</bdi>,
    }

    return (
        <li className="fi-breadcrumbs-item">
            {!first && (
                <Icon
                    alias={
                        dir === 'rtl'
                            ? 'breadcrumbs.separator.rtl'
                            : 'breadcrumbs.separator'
                    }
                    size="xs"
                    className="fi-breadcrumbs-item-separator"
                />
            )}
            {!href ? (
                <span {...props} />
            ) : /^\/(?![\\/])/.test(href) ? (
                <Link href={href} {...props} />
            ) : (
                <a href={href} {...props} />
            )}
        </li>
    )
}

export function PageHeader({
    page,
    actions,
}: {
    page: Page
    /** Controls after the header actions, such as the page's filters. */
    actions?: ReactNode
}) {
    const t = useTranslations()
    const hasSubheading = page.subheading || page.subheadingSchema?.length

    if (page.header?.length) {
        return (
            <header className="fi-header">
                <h1 className="fi-sr-only">{page.heading}</h1>
                <Schema schema={page.header} layout={page.headerLayout} />
                {actions && (
                    <div className="fi-header-actions-ctn">{actions}</div>
                )}
            </header>
        )
    }

    return (
        <header
            className={[
                'fi-header',
                !!page.breadcrumbs?.length && 'fi-header-has-breadcrumbs',
                hasSubheading && 'fi-header-has-subheading',
            ]
                .filter(Boolean)
                .join(' ')}
        >
            <div>
                {!!page.breadcrumbs?.length && (
                    <nav
                        className="fi-breadcrumbs"
                        aria-label={t('filament::components/breadcrumbs.label')}
                    >
                        <ol className="fi-breadcrumbs-list">
                            {page.breadcrumbs.map((item, index, items) => (
                                <Breadcrumb
                                    key={`${index}:${item.url ?? (typeof item.label === 'string' ? item.label : item.label.plain)}`}
                                    {...item}
                                    first={index === 0}
                                    current={index === items.length - 1}
                                />
                            ))}
                        </ol>
                    </nav>
                )}
                {page.headingSchema?.length ? (
                    <>
                        <h1 className="fi-sr-only">{page.heading}</h1>
                        <Schema
                            className="fi-header-heading"
                            schema={page.headingSchema}
                            layout={{
                                alignment: page.headingLayout?.columns
                                    ? undefined
                                    : 'start',
                                gap: 'compact',
                                ...page.headingLayout,
                            }}
                        />
                    </>
                ) : (
                    <h1 className="fi-header-heading">
                        <bdi>{page.heading}</bdi>
                    </h1>
                )}
                {page.subheadingSchema?.length ? (
                    <Schema
                        className="fi-header-subheading"
                        schema={page.subheadingSchema}
                        layout={page.subheadingLayout}
                    />
                ) : (
                    page.subheading && (
                        <p className="fi-header-subheading">
                            <bdi>{page.subheading}</bdi>
                        </p>
                    )
                )}
            </div>
            {actions ? (
                <div className="fi-header-actions-ctn">
                    {!!page.headerActions?.length && (
                        <Schema
                            schema={page.headerActions}
                            layout={{
                                gap: 'compact',
                                ...page.headerActionsLayout,
                            }}
                        />
                    )}
                    {actions}
                </div>
            ) : (
                !!page.headerActions?.length && (
                    <Schema
                        className="fi-header-actions-ctn"
                        schema={page.headerActions}
                        layout={{
                            gap: 'compact',
                            ...page.headerActionsLayout,
                        }}
                    />
                )
            )}
        </header>
    )
}
