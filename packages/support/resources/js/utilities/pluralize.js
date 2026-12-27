// https://github.com/laravel/framework/blob/5299c22321c0f1ea8ff770b84a6c6469c4d6edec/src/Illuminate/Translation/MessageSelector.php#L15
export default (text, number, variables, locale = 'en') => {
    const extract = (segments, number) => {
        for (const part of segments) {
            const line = extractFromString(part, number)

            if (line !== null) {
                return line
            }
        }
    }

    const extractFromString = (part, number) => {
        const matches = part.match(/^[\{\[]([^\[\]\{\}]*)[\}\]](.*)/s)

        if (matches === null || matches.length !== 3) {
            return null
        }

        const condition = matches[1]

        const value = matches[2]

        if (condition.includes(',')) {
            const [from, to] = condition.split(',', 2)

            if (to === '*' && number >= from) {
                return value
            } else if (from === '*' && number <= to) {
                return value
            } else if (number >= from && number <= to) {
                return value
            }
        }

        return condition == number ? value : null
    }

    const ucfirst = (string) => {
        return (
            string.toString().charAt(0).toUpperCase() +
            string.toString().slice(1)
        )
    }

    const replace = (line, replace) => {
        if (replace.length === 0) {
            return line
        }

        const shouldReplace = {}

        for (let [key, value] of Object.entries(replace)) {
            shouldReplace[':' + ucfirst(key ?? '')] = ucfirst(value ?? '')
            shouldReplace[':' + key.toUpperCase()] = value
                .toString()
                .toUpperCase()
            shouldReplace[':' + key] = value
        }

        Object.entries(shouldReplace).forEach(([key, value]) => {
            line = line.replaceAll(key, value)
        })

        return line
    }

    const stripConditions = (segments) => {
        return segments.map((part) =>
            part.replace(/^[\{\[]([^\[\]\{\}]*)[\}\]]/, ''),
        )
    }

    let segments = text.split('|')

    const value = extract(segments, number)

    if (value !== undefined) {
        return replace(value.trim(), variables)
    }

    segments = stripConditions(segments)

    const pluralIndex = getPluralIndex(locale, number)

    return replace(
        segments.length === 1 || segments[pluralIndex] === undefined
            ? segments[0]
            : segments[pluralIndex],
        variables,
    )
}

// https://github.com/laravel/framework/blob/f0d2a18ff7f856fc4b7a3a902af1829aa1b5c29f/src/Illuminate/Translation/MessageSelector.php#L111
// The rules of each language there are the same for all of its regions.
const getPluralIndex = (locale, number) => {
    number = Math.abs(number)

    switch (locale.split(/[-_]/)[0]) {
        case 'az':
        case 'bo':
        case 'dz':
        case 'id':
        case 'ja':
        case 'jv':
        case 'ka':
        case 'km':
        case 'kn':
        case 'ko':
        case 'ms':
        case 'th':
        case 'tr':
        case 'vi':
        case 'zh':
            return 0
        case 'af':
        case 'bn':
        case 'bg':
        case 'ca':
        case 'da':
        case 'de':
        case 'el':
        case 'en':
        case 'eo':
        case 'es':
        case 'et':
        case 'eu':
        case 'fa':
        case 'fi':
        case 'fo':
        case 'fur':
        case 'fy':
        case 'gl':
        case 'gu':
        case 'ha':
        case 'he':
        case 'hu':
        case 'is':
        case 'it':
        case 'ku':
        case 'lb':
        case 'ml':
        case 'mn':
        case 'mr':
        case 'nah':
        case 'nb':
        case 'ne':
        case 'nl':
        case 'nn':
        case 'no':
        case 'om':
        case 'or':
        case 'pa':
        case 'pap':
        case 'ps':
        case 'pt':
        case 'so':
        case 'sq':
        case 'sv':
        case 'sw':
        case 'ta':
        case 'te':
        case 'tk':
        case 'ur':
        case 'zu':
            return number == 1 ? 0 : 1
        case 'am':
        case 'bh':
        case 'fil':
        case 'fr':
        case 'gun':
        case 'hi':
        case 'hy':
        case 'ln':
        case 'mg':
        case 'nso':
        case 'ti':
        case 'wa':
        case 'xbr':
            return number == 0 || number == 1 ? 0 : 1
        case 'be':
        case 'bs':
        case 'hr':
        case 'ru':
        case 'sr':
        case 'uk':
            return number % 10 == 1 && number % 100 != 11
                ? 0
                : number % 10 >= 2 &&
                    number % 10 <= 4 &&
                    (number % 100 < 10 || number % 100 >= 20)
                  ? 1
                  : 2
        case 'cs':
        case 'sk':
            return number == 1 ? 0 : number >= 2 && number <= 4 ? 1 : 2
        case 'ga':
            return number == 1 ? 0 : number == 2 ? 1 : 2
        case 'lt':
            return number % 10 == 1 && number % 100 != 11
                ? 0
                : number % 10 >= 2 && (number % 100 < 10 || number % 100 >= 20)
                  ? 1
                  : 2
        case 'sl':
            return number % 100 == 1
                ? 0
                : number % 100 == 2
                  ? 1
                  : number % 100 == 3 || number % 100 == 4
                    ? 2
                    : 3
        case 'mk':
            return number % 10 == 1 ? 0 : 1
        case 'mt':
            return number == 1
                ? 0
                : number == 0 || (number % 100 > 1 && number % 100 < 11)
                  ? 1
                  : number % 100 > 10 && number % 100 < 20
                    ? 2
                    : 3
        case 'lv':
            return number == 0
                ? 0
                : number % 10 == 1 && number % 100 != 11
                  ? 1
                  : 2
        case 'pl':
            return number == 1
                ? 0
                : number % 10 >= 2 &&
                    number % 10 <= 4 &&
                    (number % 100 < 12 || number % 100 > 14)
                  ? 1
                  : 2
        case 'cy':
            return number == 1
                ? 0
                : number == 2
                  ? 1
                  : number == 8 || number == 11
                    ? 2
                    : 3
        case 'ro':
            return number == 1
                ? 0
                : number == 0 || (number % 100 > 0 && number % 100 < 20)
                  ? 1
                  : 2
        case 'ar':
            return number == 0
                ? 0
                : number == 1
                  ? 1
                  : number == 2
                    ? 2
                    : number % 100 >= 3 && number % 100 <= 10
                      ? 3
                      : number % 100 >= 11 && number % 100 <= 99
                        ? 4
                        : 5
        default:
            return 0
    }
}
