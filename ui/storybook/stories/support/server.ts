import type {
    FormValue,
    MethodResponse,
    TableProps,
} from '@filament-hq/ui/react'

/** Where stories send component methods, which {@link installServer} answers. */
export const methodsUrl = '/__storybook/methods'

/** The body Filament posts to a page's methods URL. */
export interface MethodRequest {
    component: string
    form?: string
    table?: Pick<TableProps, 'cursor' | 'perPage' | 'sort' | 'direction'> & {
        component: string
        page?: number
        filters: Record<string, FormValue>
    } & ({ key: string } | { selection: string })
    method: string
    arguments: Record<string, unknown>
    state: Record<string, FormValue>
    updated?: string[]
}

/** Answers a story's component methods in place of a Filament backend. */
export type Server = (
    request: MethodRequest,
) => MethodResponse | Promise<MethodResponse>

/** Rejects every submission with messages by field state path. */
export const rejectWith =
    (
        errors: Record<string, string | string[]>,
        formErrors?: string[],
    ): Server =>
    ({ method }) =>
        method === 'submit'
            ? { result: null, errors, ...(formErrors && { formErrors }) }
            : { result: null }

const respondWithNothing: Server = () => ({ result: null })
let server = respondWithNothing
let installed = false

/** Waits long enough for pending states to show. */
export const delay = (milliseconds = 400) =>
    new Promise((resolve) => setTimeout(resolve, milliseconds))

/**
 * Answers requests to {@link methodsUrl} with the story's `server` parameter,
 * or with an empty success.
 */
export function installServer(storyServer: Server | undefined) {
    server = storyServer ?? respondWithNothing

    if (installed) return
    installed = true

    const fetchFromNetwork = window.fetch.bind(window)
    window.fetch = async (input, init) => {
        const url = new URL(
            input instanceof Request ? input.url : String(input),
            location.href,
        )
        if (url.pathname !== methodsUrl) return fetchFromNetwork(input, init)

        // Filament posts its methods as JSON text.
        const request = JSON.parse(init?.body as string) as MethodRequest
        await delay()

        return Response.json(await server(request))
    }
}
