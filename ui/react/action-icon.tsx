const icons: Record<string, string> = {
    plus: 'M12 5v14M5 12h14',
    trash: 'M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7',
    copy: 'M9 9h12v12H9zM15 9V3H3v12h6',
    'arrow-up': 'M12 20V4M5 11l7-7 7 7',
    'arrow-down': 'M12 4v16M5 13l7 7 7-7',
    'arrow-right': 'M4 12h16M13 5l7 7-7 7',
    'external-link': 'M14 3h7v7M21 3L10 14M10 3H3v18h18v-7',
}

export function hasIcon(icon?: string | null): icon is string {
    return !!icon && Object.hasOwn(icons, icon)
}

export function ActionIcon({ icon }: { icon: string }) {
    if (!hasIcon(icon)) return null
    return (
        <svg
            className="fi-btn-icon"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.5"
            aria-hidden="true"
        >
            <path d={icons[icon]} />
        </svg>
    )
}
