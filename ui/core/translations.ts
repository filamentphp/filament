import { en, type TranslationKey } from './lang/en'
import { ownValue } from './object'

/** Values for a line's placeholders, such as `{ label: 'Avatar' }` for `:label`. */
export type TranslationReplacements = Record<string, string | number>

function replace(text: string, replacements: TranslationReplacements) {
    return text.replace(/:([A-Za-z_]+)/g, (placeholder, name: string) => {
        const value = ownValue(replacements, name)
        return value === undefined ? placeholder : String(value)
    })
}

/**
 * The built-in text for a Classic translation key, with its `:name`
 * placeholders filled, such as
 * `__('filament-forms::components.select.actions.remove_option.label', { label })`.
 */
export function __(
    key: TranslationKey,
    replacements: TranslationReplacements = {},
): string {
    return replace(en[key], replacements)
}

/**
 * The singular or plural form of a `singular|plural` line for `count`, with
 * `:count` and the other placeholders filled.
 */
export function transChoice(
    key: TranslationKey,
    count: number,
    replacements: TranslationReplacements = {},
): string {
    const [singular, plural = singular] = en[key].split('|')
    return replace(Math.abs(count) === 1 ? singular : plural, {
        count,
        ...replacements,
    })
}
