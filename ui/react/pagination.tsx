import {
    Pagination as PaginationRoot,
    PaginationEllipsis,
    PaginationItem,
    PaginationLink,
    PaginationList,
    PaginationNext,
    PaginationPrevious,
} from '@ui-sdk/react/pagination'
import { type ReactElement, useLayoutEffect, useRef } from 'react'

import { Button } from './button'
import { Icon } from './icon'
import { Select } from './select'
import { useTranslations } from './translations'

type NumberedPages = { page: number } & (
    | { total: number; perPage: number; count?: number; compact?: boolean }
    | { hasMore: boolean }
) &
    (
        | { getHref: (page: number) => string; onPageChange?: never }
        | { getHref?: never; onPageChange: (page: number) => void }
    )

type CursorPages = {
    previousCursor: string | null
    nextCursor: string | null
} & (
    | { getHref: (cursor: string) => string; onCursorChange?: never }
    | { getHref?: never; onCursorChange: (cursor: string) => void }
)

type PageOptions = {
    label?: string
    loading?: boolean
} & (
    | {
          perPage: number
          pageOptions: number[]
          onPerPageChange: (perPage: number) => void
      }
    | { perPage?: number; pageOptions?: never; onPerPageChange?: never }
)

export type PaginationProps = (NumberedPages | CursorPages) & PageOptions

function destination<Value>(
    value: Value | null,
    getHref?: (value: Value) => string,
    change?: (value: Value) => void,
) {
    if (value === null) return null

    return getHref
        ? { render: <a href={getHref(value)} /> }
        : { onClick: () => change?.(value) }
}

/** Navigate counted, simple or cursor pages, optionally choosing a page size. */
export function Pagination(
    props: NumberedPages & PageOptions,
): ReactElement | null
export function Pagination(
    props: CursorPages & PageOptions,
): ReactElement | null
export function Pagination(props: PaginationProps): ReactElement | null
export function Pagination(props: PaginationProps) {
    const t = useTranslations()
    const {
        label = t('filament::components/pagination.label'),
        loading,
        pageOptions,
    } = props
    const perPageLabel = t(
        'filament::components/pagination.fields.records_per_page.label',
    )
    const previousLabel = t(
        'filament::components/pagination.actions.previous.label',
    )
    const nextLabel = t('filament::components/pagination.actions.next.label')
    const navigation = useRef<HTMLElement>(null)
    const focused = useRef<HTMLElement | null>(null)

    useLayoutEffect(() => {
        // At either end of the list the button that loaded the page disappears.
        if (focused.current && !focused.current.isConnected) {
            focused.current = null
            if (document.activeElement === document.body) {
                navigation.current
                    ?.querySelector<HTMLElement>('button, a[href]')
                    ?.focus()
            }
        }
    })

    const size = pageOptions && pageOptions.length > 1 && (
        <div className="fi-pagination-records-per-page-select-ctn">
            <Select
                label={perPageLabel}
                name="perPage"
                wrapper={{ hiddenLabel: true }}
                prefix={perPageLabel}
                extraInputAttributes={{ form: '' }}
                selectablePlaceholder={false}
                disabled={loading}
                options={pageOptions.map((size) => ({
                    label: String(size),
                    value: String(size),
                }))}
                value={String(props.perPage)}
                onValueChange={(value) => props.onPerPageChange(Number(value))}
            />
        </div>
    )

    if (!('total' in props)) {
        const previous =
            'page' in props
                ? props.page > 1 &&
                  destination(props.page - 1, props.getHref, props.onPageChange)
                : destination(
                      props.previousCursor,
                      props.getHref,
                      props.onCursorChange,
                  )
        const next =
            'page' in props
                ? props.hasMore &&
                  destination(props.page + 1, props.getHref, props.onPageChange)
                : destination(
                      props.nextCursor,
                      props.getHref,
                      props.onCursorChange,
                  )

        if (!previous && !next && !size) return null

        return (
            <nav
                ref={navigation}
                className="fi-pagination fi-simple"
                aria-label={label}
                onFocus={(event) => (focused.current = event.target)}
                onBlur={() => (focused.current = null)}
            >
                {previous && (
                    <Button
                        color="gray"
                        className="fi-pagination-previous-btn"
                        disabled={loading}
                        focusableWhenDisabled
                        {...previous}
                    >
                        <Icon
                            alias="pagination.previous-button"
                            size="sm"
                            fallback="‹"
                        />
                        {previousLabel}
                    </Button>
                )}
                {size}
                {next && (
                    <Button
                        color="gray"
                        className="fi-pagination-next-btn"
                        disabled={loading}
                        focusableWhenDisabled
                        {...next}
                    >
                        {nextLabel}
                        <Icon
                            alias="pagination.next-button"
                            size="sm"
                            fallback="›"
                        />
                    </Button>
                )}
            </nav>
        )
    }

    const { page, total, compact, perPage } = props
    const offset = (page - 1) * perPage
    const count = props.count ?? Math.min(perPage, total - offset)
    // Keep Previous available when records disappeared since the last request.
    const pageCount = Math.max(page, Math.ceil(total / perPage))

    return (
        <PaginationRoot
            className={compact ? 'fi-pagination fi-compact' : 'fi-pagination'}
            aria-label={label}
            page={page}
            pageCount={pageCount}
            disabled={loading}
            getHref={props.getHref}
            onPageChange={(page) => props.onPageChange?.(page)}
        >
            <span className="fi-pagination-overview" role="status">
                {compact
                    ? t('filament::components/pagination.page_count', {
                          page,
                          pageCount,
                      })
                    : count > 0
                      ? t('filament::components/pagination.overview', {
                            first: offset + 1,
                            last: offset + count,
                            total,
                            count: total,
                        })
                      : t('filament::components/pagination.total', {
                            total,
                            count: total,
                        })}
            </span>
            {size}
            {pageCount > 1 && (
                <PaginationList className="fi-pagination-items">
                    {({ items }) => (
                        <>
                            <PaginationItem className="fi-pagination-item">
                                <PaginationPrevious
                                    className="fi-pagination-item-btn"
                                    aria-label={previousLabel}
                                >
                                    <Icon
                                        alias="pagination.previous-button"
                                        size="sm"
                                        fallback="‹"
                                    />
                                </PaginationPrevious>
                            </PaginationItem>
                            {!compact && (
                                <PaginationItem className="fi-pagination-page-count">
                                    <bdi dir="ltr">
                                        {page} / {pageCount}
                                    </bdi>
                                </PaginationItem>
                            )}
                            {!compact &&
                                items.map((item) => (
                                    <PaginationItem
                                        key={item}
                                        className="fi-pagination-item"
                                    >
                                        {typeof item === 'number' ? (
                                            <PaginationLink
                                                className="fi-pagination-item-btn"
                                                page={item}
                                                aria-label={t(
                                                    'filament::components/pagination.actions.go_to_page.label',
                                                    { page: item },
                                                )}
                                            />
                                        ) : (
                                            <PaginationEllipsis />
                                        )}
                                    </PaginationItem>
                                ))}
                            <PaginationItem className="fi-pagination-item">
                                <PaginationNext
                                    className="fi-pagination-item-btn"
                                    aria-label={nextLabel}
                                >
                                    <Icon
                                        alias="pagination.next-button"
                                        size="sm"
                                        fallback="›"
                                    />
                                </PaginationNext>
                            </PaginationItem>
                        </>
                    )}
                </PaginationList>
            )}
        </PaginationRoot>
    )
}
