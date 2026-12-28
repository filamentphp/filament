import { dataMethods, readData, Schema, type SchemaComponent, type SchemaComponentProps } from '@filament-hq/ui/react';
import { useEffect, useMemo, useState } from 'react';

interface ProjectViewsProps {
    projects: string;
    countries: string;
}

const projectsTable: SchemaComponent = {
    type: 'table',
    key: 'projects',
    lazyLoaded: { target: 'component' },
    props: {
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
};

function picker(name: string, label: string): SchemaComponent {
    const props: SchemaComponentProps['select'] = {
        name,
        label,
        helperText: null,
        required: false,
        disabled: false,
        live: null,
        prefix: null,
        suffix: null,
        prefixIcon: null,
        suffixIcon: null,
        prefixIconColor: 'gray',
        suffixIconColor: 'gray',
        inlinePrefix: false,
        inlineSuffix: false,
        placeholder: 'Select an option',
        native: false,
        loadingPlaceholder: null,
        multiple: false,
        searchable: true,
        searchesServer: true,
        searchesPages: true,
        options: [],
        optionLabels: {},
        searchDebounce: 300,
        optionsLimit: 5,
        searchLabels: true,
        searchValues: false,
        wrapOptionLabels: true,
        minItems: null,
        maxItems: null,
        maxItemsMessage: null,
        selectablePlaceholder: true,
        noOptionsMessage: null,
        noSearchResultsMessage: null,
        searchPrompt: null,
        searchingMessage: null,
    };

    return { type: 'select', key: `assignment.${name}`, props };
}

const assignment: SchemaComponent = {
    type: 'form',
    key: 'assignment',
    props: { state: { project: null, country: null }, submitActionLabel: null },
    schema: [picker('project', 'Project with a brief'), picker('country', 'Launch country')],
    schemaLayout: { columns: { default: 1, md: 2 } },
};

function section(heading: string, description: string, schema: SchemaComponent[]): SchemaComponent {
    return { type: 'section', props: { heading, description }, schema };
}

function entry(label: string, state: string | null): SchemaComponent {
    return {
        type: 'text-entry',
        props: {
            label,
            state,
            hiddenLabel: false,
            inlineLabel: false,
            alignment: 'start',
            tooltip: null,
            url: null,
            openUrlInNewTab: false,
            placeholder: '—',
        },
    };
}

/** Builds three views in the browser. The server only answers their data requests. */
export function ProjectViews({ projects, countries }: ProjectViewsProps) {
    const [newest, setNewest] = useState<SchemaComponent[]>([entry('Project', null)]);

    useEffect(() => {
        const controller = new AbortController();

        void (async () => {
            const page = await readData(
                projects,
                { attributes: [], sort: 'created_at', direction: 'desc', perPage: 5 },
                controller.signal,
            );
            const key = page.records[0]?.key;

            if (key === undefined) return;

            const { record } = await readData(
                projects,
                { key, attributes: ['name', 'created_at', 'brief.summary'] },
                controller.signal,
            );
            const created = record.attributes.created_at;

            setNewest([
                entry('Project', typeof record.attributes.name === 'string' ? record.attributes.name : null),
                entry('Created', typeof created === 'string' ? new Date(created).toLocaleDateString() : null),
                entry(
                    'Brief',
                    typeof record.attributes['brief.summary'] === 'string' ? record.attributes['brief.summary'] : null,
                ),
            ]);
        })().catch(() => undefined);

        return () => controller.abort();
    }, [projects]);

    const schema = useMemo(
        () => [
            section('Newest project', 'An infolist built from one record request.', newest),
            section('All projects', 'A table that requests only its columns as you sort and page.', [projectsTable]),
            section('Pickers', 'Only projects with a brief can be chosen. Countries come from a standalone source.', [
                assignment,
            ]),
        ],
        [newest],
    );

    const methods = useMemo(
        () =>
            dataMethods(schema, {
                projects: { url: projects },
                'assignment.project': { url: projects, list: 'briefed' },
                'assignment.country': { url: countries },
            }),
        [schema, projects, countries],
    );

    return <Schema schema={schema} methods={methods} />;
}
