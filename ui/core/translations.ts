import { choose, replacePlaceholders } from './choice'
import type { Localization } from './contract'
import { english } from './english'
import { ownValue } from './object'

export type Translate = (
    key: string,
    replacements?: Record<string, string | number>,
) => string

export function translator({
    locale,
    translations,
    pluralLocales = {},
}: Pick<Localization, 'locale' | 'translations' | 'pluralLocales'>): Translate {
    return (key, replacements = {}) => {
        const translation = ownValue(translations, key)
        const text = translation ?? ownValue(english, key) ?? key
        const count = replacements.count
        const line =
            typeof count === 'number'
                ? choose(
                      text,
                      count,
                      translation === undefined
                          ? 'en'
                          : (ownValue(pluralLocales, key) ?? locale),
                  )
                : text

        return replacePlaceholders(line, replacements)
    }
}

export const translate = translator({ locale: 'en', translations: {} })
