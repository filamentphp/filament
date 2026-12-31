interface TabEntry {
    visit: string
    methodsUrl: string | null
    selected: Record<string, string | undefined>
}

// Inertia replaces history.state when it saves the scroll position. Entry keys survive that replacement.
const entries = new Map<string, TabEntry>()
const groups = new Set<{
    key: string
    value: () => string | undefined
    restore: () => void
}>()

export function tabEntry(methodsUrl?: string | null): TabEntry | undefined {
    const entry = window.navigation?.currentEntry
    const saved = entry
        ? entries.get(entry.key)
        : (history.state?.page?.filamentTabs ?? history.state?.filamentTabs)
    if (methodsUrl === undefined || saved?.methodsUrl === methodsUrl)
        return saved
}

export function trackTabs(
    key: string,
    value: () => string | undefined,
    restore: () => void,
) {
    const group = { key, value, restore }
    groups.add(group)
    return () => {
        groups.delete(group)
    }
}

// A visit to another record can replace the entry instead of pushing a new one.
export function bindTabPage(methodsUrl: string | null) {
    const entry = window.navigation?.currentEntry
    if (
        entry &&
        entries.has(entry.key) &&
        entries.get(entry.key)?.methodsUrl !== methodsUrl
    ) {
        entries.delete(entry.key)
        return true
    }
    return false
}

export function pushTab(url: URL, methodsUrl: string | null) {
    const visit =
        tabEntry(methodsUrl)?.visit ??
        crypto.getRandomValues(new Uint32Array(4)).join('-')
    const selected = Object.fromEntries(
        Array.from(groups, (group) => [group.key, group.value()]),
    )
    const entry = { visit, methodsUrl, selected }
    const from = window.navigation?.currentEntry
    if (from) {
        entries.set(from.key, entry)
        history.pushState(history.state, '', url)
        entries.set(navigation.currentEntry!.key, entry)
        const keys = new Set(navigation.entries().map((entry) => entry.key))
        for (const key of entries.keys())
            if (!keys.has(key)) entries.delete(key)
    } else {
        const { page } = history.state ?? {}
        const state =
            page && !(page instanceof ArrayBuffer)
                ? { ...history.state, page: { ...page, filamentTabs: entry } }
                : { ...history.state, filamentTabs: entry }
        history.replaceState(state, '')
        history.pushState(history.state, '', url)
    }
}

export function restoreTabs(visit?: string, previousPage?: unknown) {
    if (!groups.size) return false
    if (
        !window.navigation?.currentEntry &&
        previousPage instanceof ArrayBuffer
    ) {
        // Inertia drops custom history state on scroll but keeps the same opaque page for all its tabs.
        const page = history.state?.page
        if (
            !(page instanceof ArrayBuffer) ||
            page.byteLength !== previousPage.byteLength
        )
            return false
        const saved = new Uint8Array(previousPage)
        if (!new Uint8Array(page).every((byte, index) => byte === saved[index]))
            return false
    } else if (!visit || visit !== tabEntry()?.visit) return false
    for (const group of groups) group.restore()
    return true
}
