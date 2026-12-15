export function lcfirstPreservingAcronyms(value: string): string {
    return value.replace(/^.(?!\p{Uppercase})/u, (first) => first.toLowerCase())
}
