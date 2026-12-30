import type {
    BuiltInSchemaComponent,
    DataListRequest,
    DataListResponse,
    DataOptionLabelsRequest,
    DataOptionLabelsResponse,
    DataOptionsRequest,
    DataOptionsResponse,
    DataRecordRequest,
    DataRecordResponse,
    DataRequest,
    MethodResponse,
    SchemaComponent,
    TableProps,
} from '../core/contract'
import { xsrfToken } from '../core/xsrf'
import type { FormTransport } from './form'

/** Answers the component reads of a schema built in the browser. Pass it to `<Schema>`'s `methods`. */
export type SchemaMethods = FormTransport
import { MethodError } from './method-error'

type DataResponse<Request extends DataRequest> =
    Request extends DataRecordRequest
        ? DataRecordResponse
        : Request extends DataOptionsRequest
          ? DataOptionsResponse
          : Request extends DataOptionLabelsRequest
            ? DataOptionLabelsResponse
            : DataListResponse

/**
 * Sends one read to an approved data source, such as
 * `/admin/_data/projects`, and resolves to its response. Use only a
 * same-origin path from your own code, never one from a user or model.
 * A rejected read throws a {@link MethodError} with its status.
 */
export async function readData<Request extends DataRequest>(
    url: string,
    request: Request,
    signal?: AbortSignal,
): Promise<DataResponse<Request>> {
    if (!/^\/(?![\\/])/.test(url) || /[\r\n\t]/.test(url)) {
        throw new Error('A data source needs a same-origin path.')
    }

    signal?.throwIfAborted()
    const token = xsrfToken()
    const response = await fetch(url, {
        method: 'POST',
        signal,
        redirect: 'manual',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(token && { 'X-XSRF-TOKEN': token }),
        },
        body: JSON.stringify(request),
    }).catch((error: unknown) => {
        if (signal?.aborted) throw error
        throw new MethodError('The server did not respond.', 0)
    })

    if (!response.ok) {
        throw new MethodError(
            `Filament couldn't read the data source: ${response.status}`,
            response.status,
            {
                csrfTokenMismatch:
                    response.status === 403 &&
                    response.headers.get('X-CSRF-Error') === 'token-mismatch',
                redirected: response.type === 'opaqueredirect',
            },
        )
    }

    const data: unknown = await response.json().catch(() => null)
    if (typeof data !== 'object' || data === null) {
        throw new MethodError('The server response was incomplete.', 0)
    }

    return data as DataResponse<Request>
}

/** Which source answers a component in a browser-built schema. */
export interface DataBinding {
    /** The source's same-origin path, such as `/admin/_data/projects`. */
    url: string
    /** A named list the source publishes, instead of its default list. */
    list?: string
}

/**
 * Answers the reads of a schema built in the browser from data sources,
 * keyed by component key. A `table` requests only its columns' values when
 * it loads, sorts, filters or changes page. A searchable `select` with
 * `searchesPages` browses the source's options, valued by record key and
 * labelled by record title. Pass the result to `<Schema>`'s `methods`.
 */
export function dataMethods(
    schema: SchemaComponent[],
    bindings: Record<string, DataBinding>,
    read: typeof readData = readData,
): SchemaMethods {
    const nodes = new Map<string, SchemaComponent>()
    const visit = (components: SchemaComponent[]) => {
        for (const node of components) {
            if (node.key !== undefined && Object.hasOwn(bindings, node.key))
                nodes.set(node.key, node)
            if ('schema' in node && node.schema) visit(node.schema)
        }
    }
    visit(schema)

    return async (request, signal, mode): Promise<MethodResponse<unknown>> => {
        const binding = Object.hasOwn(bindings, request.component)
            ? bindings[request.component]
            : undefined
        const node = nodes.get(request.component)

        if (
            binding &&
            node &&
            mode === 'read' &&
            request.method === 'readData'
        ) {
            const input = request.arguments as DataRequest
            return {
                result: await read(
                    binding.url,
                    'key' in input ? input : { ...input, list: binding.list },
                    signal,
                ),
            }
        }

        if (binding && node && isTable(node)) {
            const table = node.props
            const selection = request.arguments as TableSelection

            if (request.method === 'getRecords') {
                return {
                    result: await readTable(
                        read,
                        binding,
                        table,
                        selection,
                        signal,
                    ),
                }
            }

            if (request.method === 'filament:load') {
                const { lazyLoaded: _, ...loaded } = node
                return {
                    result: {
                        ...loaded,
                        props: await readTable(
                            read,
                            binding,
                            table,
                            {
                                filters: table.appliedFilters,
                                page: 'page' in table ? table.page : undefined,
                                cursor: table.cursor,
                                search: table.search,
                                columnSearches: table.columnSearches,
                            },
                            signal,
                        ),
                    },
                }
            }
        }

        if (
            binding &&
            node?.type === 'select' &&
            request.method === 'optionsPage'
        ) {
            const { search, page } = request.arguments as {
                search: string | null
                page: number
            }
            const response = await read(
                binding.url,
                { list: binding.list, options: { search, page } },
                signal,
            )

            return { result: response }
        }

        throw new MethodError(
            `No data source answers \`${request.method}\` on \`${request.component}\`.`,
            404,
        )
    }
}

type TableNode = Extract<BuiltInSchemaComponent, { type: 'table' }>
type TableSelection = Pick<
    DataListRequest,
    | 'filters'
    | 'page'
    | 'cursor'
    | 'perPage'
    | 'direction'
    | 'grouping'
    | 'groupingDirection'
    | 'search'
    | 'columnSearches'
> & { sort?: string | null }

function isTable(node: SchemaComponent): node is TableNode {
    return (
        node.type === 'table' &&
        !node.hidden &&
        Array.isArray((node.props as Partial<TableProps>).columns)
    )
}

async function readTable(
    read: typeof readData,
    binding: DataBinding,
    table: TableProps,
    selection: TableSelection,
    signal?: AbortSignal,
): Promise<TableProps> {
    const filters: DataListRequest['filters'] = {}

    for (const [name, value] of Object.entries(selection.filters ?? {})) {
        if (value !== null && value !== '') filters[name] = value
    }

    const sort = 'sort' in selection ? (selection.sort ?? null) : table.sort
    const direction = selection.direction ?? table.direction
    const grouping = selection.grouping ?? table.grouping
    const groupingDirection = grouping
        ? (selection.groupingDirection ?? table.groupingDirection ?? 'asc')
        : undefined
    const page = await read(
        binding.url,
        {
            list: binding.list,
            attributes: table.columns.map((column) => column.name),
            filters,
            search: selection.search,
            columnSearches: selection.columnSearches,
            ...(sort !== null && { sort, direction }),
            grouping,
            groupingDirection,
            page: selection.page,
            cursor: selection.cursor,
            perPage: selection.perPage ?? table.perPage,
        },
        signal,
    )

    if (
        !page.records.length &&
        !('total' in page) &&
        (selection.cursor || (selection.page ?? 1) > 1)
    ) {
        return readTable(
            read,
            binding,
            table,
            { ...selection, page: undefined, cursor: undefined },
            signal,
        )
    }

    // The source's pagination replaces the placeholder's, even when their modes differ.
    const definition = { ...table }
    for (const key of [
        'page',
        'total',
        'hasMore',
        'previousCursor',
        'nextCursor',
    ]) {
        Reflect.deleteProperty(definition, key)
    }

    return {
        ...definition,
        ...page,
        appliedFilters: filters,
        search: selection.search,
        columnSearches: selection.columnSearches,
        sort,
        direction: sort === null ? 'asc' : direction,
        grouping: page.grouping ?? grouping,
        groupingDirection: page.groupingDirection ?? groupingDirection,
        cursor: selection.cursor,
        records: page.records.map((record) => ({
            key: record.key,
            group: record.group,
            cells: table.columns.map((column) => ({
                type: 'text-column',
                props: { state: cellState(record.attributes[column.name]) },
            })),
        })),
    }
}

function cellState(value: unknown): string | number | boolean | null {
    return typeof value === 'string' ||
        typeof value === 'number' ||
        typeof value === 'boolean'
        ? value
        : value == null
          ? null
          : JSON.stringify(value)
}
