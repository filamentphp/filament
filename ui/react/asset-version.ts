let loaded: { version: string | null } | undefined

/**
 * Remembers the Inertia asset version of the first page this document
 * loaded, which is the version of its JavaScript until a full reload.
 */
export function rememberAssetVersion(version: string | null | undefined) {
    loaded ??= { version: version || null }
}

/** The asset version this document's JavaScript was built with, if the host sends one. */
export function loadedAssetVersion() {
    return loaded?.version ?? null
}
