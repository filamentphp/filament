import {
    Autocomplete,
    AutocompleteContent,
    AutocompleteGroup,
    AutocompleteGroupLabel,
    AutocompleteInput,
    AutocompleteItem,
    AutocompleteList,
} from '@ui-sdk/react/autocomplete'
import { useShortcut } from '@ui-sdk/react/shortcuts'
import { useEffect, useId, useRef, useState } from 'react'

import type { GlobalSearchGroup, GlobalSearchProps } from '../core/contract'
import { callMethod } from './call-method'
import { isSafeUrl } from './infolists/entry'
import { inputClassName, InputWrapper } from './input-wrapper'
import { useTranslations } from './translations'

interface Props extends GlobalSearchProps {
    methodsUrl: string
}

type ResultGroup = Omit<GlobalSearchGroup, 'results'> & {
    results: (GlobalSearchGroup['results'][number] & { id: string })[]
}

/** Searches the panel's resources from the current page. */
export function GlobalSearch({ methodsUrl, debounce, keyBindings }: Props) {
    const t = useTranslations()
    const instructions = useId()
    const input = useRef<HTMLInputElement>(null)
    const [value, setValue] = useState('')
    const [open, setOpen] = useState(false)
    const [groups, setGroups] = useState<ResultGroup[] | null>()
    const nextId = useRef(0)
    const label = t('filament-panels::global-search.field.label')
    const affix = {
        prefixIcon: 'panels::global-search.field',
        inlinePrefix: true,
    }
    const search = open ? value.trim() : ''

    useShortcut(
        keyBindings.join(' ') || null,
        () => {
            input.current?.focus()
            input.current?.select()
            setOpen(true)
        },
        { description: label },
    )

    useEffect(() => {
        if (!search) return
        const controller = new AbortController()
        const timer = setTimeout(async () => {
            try {
                const { result } = await callMethod<GlobalSearchGroup[]>(
                    methodsUrl,
                    {
                        component: 'filament:globalSearch',
                        method: 'getResults',
                        arguments: { search },
                        state: {},
                    },
                    controller.signal,
                    'manual',
                )
                if (!controller.signal.aborted) {
                    setGroups(
                        result
                            ?.map((group) => ({
                                ...group,
                                // Titles and destinations can both repeat across matches.
                                results: group.results
                                    .filter(({ url }) => isSafeUrl(url))
                                    .map((item) => ({
                                        ...item,
                                        id: `result-${nextId.current++}`,
                                    })),
                            }))
                            .filter((group) => group.results.length) ?? null,
                    )
                }
            } catch {
                if (!controller.signal.aborted) setGroups(null)
            }
        }, debounce)

        return () => {
            clearTimeout(timer)
            controller.abort()
        }
    }, [methodsUrl, search, debounce])

    const count = groups?.reduce(
        (count, group) => count + group.results.length,
        0,
    )
    const message =
        groups === undefined
            ? t('filament-panels::global-search.loading_message')
            : groups === null
              ? t('filament-panels::global-search.failure_message')
              : count
                ? t('filament-panels::global-search.results_count', { count })
                : t('filament-panels::global-search.no_results_message')

    return (
        <div className="fi-global-search-ctn">
            <Autocomplete
                filter={false}
                value={value}
                open={!!search}
                onOpenChange={(next) => {
                    setOpen(next)
                    if (!next) setGroups(undefined)
                }}
                announcement={() => null}
                onValueChange={(next, details) => {
                    if (next.trim() !== search) setGroups(undefined)
                    setValue(next)
                    setOpen(!details.composing)
                }}
            >
                <InputWrapper className="fi-global-search" {...affix}>
                    <AutocompleteInput
                        ref={input}
                        aria-label={label}
                        aria-describedby={instructions}
                        placeholder={t(
                            'filament-panels::global-search.field.placeholder',
                        )}
                        className={inputClassName(affix)}
                        size={1}
                        maxLength={1000}
                        onFocus={() => setOpen(true)}
                    />
                </InputWrapper>
                <span
                    id={instructions}
                    className="fi-global-search-instructions"
                >
                    {t(
                        'filament-panels::global-search.field.navigation_instructions',
                    )}
                </span>
                <span role="status" className="fi-global-search-status">
                    {search && message}
                </span>
                <AutocompleteContent
                    align="end"
                    sideOffset={6}
                    collisionPadding={12}
                    className="fi-dropdown-panel fi-global-search-results-ctn"
                >
                    {!count && (
                        <div className="fi-global-search-no-results-message">
                            {message}
                        </div>
                    )}
                    <AutocompleteList
                        className="fi-global-search-results"
                        aria-label={t(
                            'filament-panels::global-search.results_label',
                        )}
                    >
                        {groups?.map(({ resource, label, results }) => (
                            <AutocompleteGroup
                                key={resource}
                                className="fi-global-search-result-group"
                            >
                                <AutocompleteGroupLabel className="fi-global-search-result-group-header">
                                    {label}
                                </AutocompleteGroupLabel>
                                {results.map(({ id, title, url, details }) => (
                                    <AutocompleteItem
                                        key={id}
                                        value={id}
                                        label={title}
                                        render={<a href={url} />}
                                        className="fi-global-search-result"
                                    >
                                        <span className="fi-global-search-result-heading">
                                            {title}
                                        </span>
                                        {!!details.length && (
                                            <span className="fi-global-search-result-details">
                                                {details.map(
                                                    ({ label, value }) => (
                                                        <span
                                                            key={label}
                                                            className="fi-global-search-result-detail"
                                                        >
                                                            <span className="fi-global-search-result-detail-label">
                                                                {label}:{' '}
                                                            </span>
                                                            <span className="fi-global-search-result-detail-value">
                                                                {value}
                                                            </span>
                                                        </span>
                                                    ),
                                                )}
                                            </span>
                                        )}
                                    </AutocompleteItem>
                                ))}
                            </AutocompleteGroup>
                        ))}
                    </AutocompleteList>
                </AutocompleteContent>
            </Autocomplete>
        </div>
    )
}
