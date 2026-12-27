import { createContext, type ReactNode, useContext, useMemo } from 'react'

import { placeholderValues } from '../core/choice'
import type { Localization } from '../core/contract'
import { translate, translator } from '../core/translations'

export { translate, type Translate } from '../core/translations'

const TranslationContext = createContext<{
    t: typeof translate
    lang?: string
    dir?: Localization['direction']
}>({ t: translate })

/** Supplies the host's browser translations to a panel or standalone components. */
export function TranslationProvider({
    locale,
    direction,
    translations,
    pluralLocales,
    children,
}: Omit<Localization, 'direction'> & {
    direction?: Localization['direction']
    children: ReactNode
}) {
    const value = useMemo(
        () => ({
            t: translator({ locale, translations, pluralLocales }),
            lang: locale.replaceAll('_', '-'),
            dir: direction,
        }),
        [locale, direction, translations, pluralLocales],
    )

    return (
        <TranslationContext.Provider value={value}>
            {children}
        </TranslationContext.Provider>
    )
}

/** Looks up a label in the current tree without translating application data. */
export function useTranslations() {
    return useContext(TranslationContext).t
}

export function useLocalization() {
    return useContext(TranslationContext)
}

// Keep names and record values isolated, even when the surrounding text is RTL.
export function withDetails(
    text: string,
    details: Record<string, string>,
    dateTime?: string,
) {
    const values = placeholderValues(details)
    return text.split(/:([a-zA-Z_]\w*)/).map((part, index) => {
        if (index % 2 === 0) return part
        const value = values.get(part)
        if (value === undefined) return `:${part}`
        if (dateTime && part.toLowerCase() === 'date')
            return (
                <time key={index} dateTime={dateTime}>
                    {value}
                </time>
            )
        return <bdi key={index}>{value}</bdi>
    })
}
