/** The CSRF token that the server sets in the `XSRF-TOKEN` cookie, as Inertia sends it. */
export function xsrfToken(): string | undefined {
    const cookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith('XSRF-TOKEN='))

    return cookie && decodeURIComponent(cookie.slice('XSRF-TOKEN='.length))
}
