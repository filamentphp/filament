// Classic's pluralize.js follows Laravel's MessageSelector. Match explicit
// intervals before using the locale's positional forms, which differ from Intl.
const condition = /^\s*[{[]\s*([-?\d*,.]+)\s*[}\]]/

export function placeholderValues(
    replacements: Record<string, string | number>,
) {
    const values = new Map<string, string>()
    for (const [name, value] of Object.entries(replacements)) {
        const text = String(value)
        values.set(name.toUpperCase(), text.toUpperCase())
        values.set(
            name.charAt(0).toUpperCase() + name.slice(1),
            text.charAt(0).toUpperCase() + text.slice(1),
        )
        values.set(name, text)
    }
    return values
}

export function replacePlaceholders(
    line: string,
    replacements: Record<string, string | number>,
): string {
    if (!line.includes(':')) return line
    const values = placeholderValues(replacements)
    return line.replace(
        /:([a-zA-Z_]\w*)/g,
        (placeholder, name: string) => values.get(name) ?? placeholder,
    )
}

export function choose(line: string, count: number, locale: string): string {
    const forms = line.split('|')
    for (const form of forms) {
        const match = condition.exec(form)
        if (!match) continue
        const [from, to] = match[1].split(',')
        if (
            to === undefined
                ? count === Number(from)
                : (from === '*' || count >= Number(from)) &&
                  (to === '*' || count <= Number(to))
        ) {
            return form.slice(match[0].length).trim()
        }
    }

    const index = pluralIndex(locale.split(/[-_]/)[0], Math.abs(count))
    return (forms[index] ?? forms[0]).replace(condition, '')
}

// Laravel's plural rules derive from the Zend Framework (new BSD license,
// https://framework.zend.com/license), Copyright 2005–2010 Zend Technologies USA Inc.
function pluralIndex(language: string, count: number): number {
    const last = count % 10
    const pair = count % 100
    switch (language) {
        case 'be':
        case 'bs':
        case 'hr':
        case 'ru':
        case 'sr':
        case 'uk':
            if (last === 1 && pair !== 11) return 0
            return last >= 2 && last <= 4 && (pair < 10 || pair >= 20) ? 1 : 2
        case 'cs':
        case 'sk':
            return count === 1 ? 0 : count >= 2 && count <= 4 ? 1 : 2
        case 'ga':
            return count === 1 ? 0 : count === 2 ? 1 : 2
        case 'lt':
            if (last === 1 && pair !== 11) return 0
            return last >= 2 && (pair < 10 || pair >= 20) ? 1 : 2
        case 'sl':
            if (pair === 1 || pair === 2) return pair - 1
            return pair === 3 || pair === 4 ? 2 : 3
        case 'mk':
            return last === 1 ? 0 : 1
        case 'mt':
            if (count === 1) return 0
            if (count === 0 || (pair > 1 && pair < 11)) return 1
            return pair > 10 && pair < 20 ? 2 : 3
        case 'lv':
            return count === 0 ? 0 : last === 1 && pair !== 11 ? 1 : 2
        case 'pl':
            if (count === 1) return 0
            return last >= 2 && last <= 4 && (pair < 12 || pair > 14) ? 1 : 2
        case 'cy':
            if (count === 1 || count === 2) return count - 1
            return count === 8 || count === 11 ? 2 : 3
        case 'ro':
            if (count === 1) return 0
            return count === 0 || (pair > 0 && pair < 20) ? 1 : 2
        case 'ar':
            if (count <= 2) return count
            if (pair >= 3 && pair <= 10) return 3
            return pair >= 11 ? 4 : 5
        default:
            if (singularAtOne.has(language)) return count === 1 ? 0 : 1
            if (singularAtZeroAndOne.has(language)) return count <= 1 ? 0 : 1
            return 0
    }
}

const singularAtOne = new Set(
    'af bn bg ca da de el en eo es et eu fa fi fo fur fy gl gu ha he hu is it ku lb ml mn mr nah nb ne nl nn no om or pa pap ps pt so sq sv sw ta te tk ur zu'.split(
        ' ',
    ),
)
const singularAtZeroAndOne = new Set(
    'am bh fil fr gun hi hy ln mg nso ti wa xbr'.split(' '),
)
