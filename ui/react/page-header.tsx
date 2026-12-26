import type { Page } from '../core/contract'
import { Schema } from './schema'

export function PageHeader({ page }: { page: Page }) {
    if (page.header?.length) {
        return (
            <header className="fi-header">
                <h1 className="fi-sr-only">{page.heading}</h1>
                <Schema schema={page.header} layout={page.headerLayout} />
            </header>
        )
    }

    return (
        <header
            className={
                page.subheading
                    ? 'fi-header fi-header-has-subheading'
                    : 'fi-header'
            }
        >
            <div>
                <h1 className="fi-header-heading">
                    <bdi>{page.heading}</bdi>
                </h1>
                {page.subheading && (
                    <p className="fi-header-subheading">
                        <bdi>{page.subheading}</bdi>
                    </p>
                )}
            </div>
            {!!page.headerActions?.length && (
                <Schema
                    className="fi-header-actions-ctn"
                    schema={page.headerActions}
                    layout={{ alignment: 'start', gap: 'compact' }}
                />
            )}
        </header>
    )
}
