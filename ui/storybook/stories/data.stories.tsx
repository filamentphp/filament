import {
    dataMethods,
    type DataRecord,
    Schema,
    type SchemaComponent,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { useMemo } from 'react'

import { component, form, section, select } from './support/schema'
import { delay } from './support/server'

const source = '/__storybook/data/projects'

const projects: DataRecord[] = [
    ['Website redesign', 'Refresh the marketing site'],
    ['Mobile app', null],
    ['Customer portal', 'Self-service billing and support'],
    ['Data warehouse', null],
    ['Brand guidelines', 'One voice across every channel'],
    ['Partner API', 'Open the catalogue to resellers'],
    ['Billing migration', null],
].map(([name, summary], index) => ({
    key: String(index + 1),
    attributes: { name, 'brief.summary': summary },
}))

/** Answers data requests to {@link source} as a Filament data source would. */
async function answer(body: Record<string, unknown>) {
    await delay()
    const briefed = body.list === 'briefed'
    const matching = projects.filter(
        (project) => !briefed || project.attributes['brief.summary'] !== null,
    )

    if (body.options) {
        const { search } = body.options as { search: string | null }
        return {
            options: matching
                .filter(({ attributes }) =>
                    String(attributes.name)
                        .toLowerCase()
                        .includes((search ?? '').toLowerCase()),
                )
                .map(({ key, attributes }) => ({
                    value: key,
                    label: String(attributes.name),
                })),
            hasMore: false,
        }
    }

    const sorted = [...matching].sort((first, second) =>
        String(first.attributes.name).localeCompare(
            String(second.attributes.name),
        ),
    )
    if (body.direction === 'desc') sorted.reverse()
    const page = Number(body.page ?? 1)
    const perPage = Number(body.perPage ?? 5)

    return {
        records: sorted.slice((page - 1) * perPage, page * perPage),
        page,
        perPage,
        total: sorted.length,
    }
}

const fetchFromNetwork = window.fetch.bind(window)
window.fetch = async (input, init) => {
    const url = new URL(
        input instanceof Request ? input.url : String(input),
        location.href,
    )
    if (url.pathname !== source) return fetchFromNetwork(input, init)

    return Response.json(await answer(JSON.parse(init?.body as string)))
}

const schema: SchemaComponent[] = [
    section({ heading: 'All projects' }, [
        component(
            'table',
            {
                columns: [
                    { name: 'name', label: 'Project', sortable: true },
                    { name: 'brief.summary', label: 'Brief', sortable: false },
                ],
                records: [],
                filters: [],
                sort: 'name',
                direction: 'asc',
                page: 1,
                perPage: 5,
                paginationPageOptions: [5, 10],
                total: 0,
                hasRecordUrl: false,
            },
            { key: 'projects', lazyLoaded: { target: 'component' } },
        ),
    ]),
    form(
        [
            select(
                'project',
                'Project with a brief',
                { searchable: true, searchesServer: true, searchesPages: true },
                { key: 'assignment.project' },
            ),
        ],
        { project: null },
        { key: 'assignment', submitActionLabel: null },
    ),
]

function BrowserBuiltSchema() {
    const methods = useMemo(
        () =>
            dataMethods(schema, {
                projects: { url: source },
                'assignment.project': { url: source, list: 'briefed' },
            }),
        [],
    )

    return (
        <div className="story-stack story-wide">
            <Schema schema={schema} methods={methods} />
        </div>
    )
}

const meta = {
    title: 'Schemas/Data sources',
    render: () => <BrowserBuiltSchema />,
} satisfies Meta

export default meta
type Story = StoryObj<typeof meta>

/** A table and a picker built in the browser, reading from one data source. */
export const BrowserBuilt: Story = {}
