import { createContext } from 'react'

import type {
    AgentProps,
    AgentTableChange,
    FieldProps,
    FormValue,
    SchemaComponent,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { ownValue } from '../core/object'
import { callMethod } from './call-method'
import { componentProps } from './schema-values'

export interface AgentForm {
    session: symbol
    read: (name: string, editing: boolean) => FormValue | undefined
    apply: (name: string, value: string | null) => boolean
}

export function draftField(
    schema: SchemaComponent[],
    shown: Record<string, FormValue>,
    name: string,
    editing: boolean,
): { value: FormValue; live?: FieldProps['live'] } | undefined {
    for (const node of schema) {
        if (
            node.hidden ||
            node.lazyLoaded ||
            (node.hiddenWhen && evaluate(node.hiddenWhen, shown) === true)
        )
            continue
        const props = componentProps(node, shown)
        if (
            props.disabled ||
            props.readOnly ||
            node.type === 'hidden' ||
            node.type === 'file-upload' ||
            props.type === 'password'
        )
            continue
        if (
            props.name === name &&
            (!editing || node.type === 'text-input' || node.type === 'textarea')
        ) {
            const value = ownValue(shown, name)
            if (
                value === null ||
                typeof value === 'string' ||
                (!editing &&
                    (typeof value === 'number' || typeof value === 'boolean'))
            )
                return {
                    value,
                    live: (props as Partial<FieldProps>).live,
                }
        }
        if (node.schema) {
            const field = draftField(node.schema, shown, name, editing)
            if (field) return field
        }
    }
}

export interface AgentTable {
    isLoading: () => boolean
    read: () => Record<string, string> | undefined
    describe: (
        change: AgentTableChange,
    ) => { text: string; before: string; after: string } | undefined
    apply: (change: AgentTableChange) => boolean
}

export interface AgentWorkspace {
    agent: AgentProps
    methodsUrl: string
    forms: Map<string, AgentForm>
    tables: Map<string, AgentTable>
    selected?: string
    open: (id?: string) => void
}

export const AgentWorkspaceContext = createContext<AgentWorkspace | null>(null)

export async function request<Result>(
    workspace: AgentWorkspace,
    method: string,
    data: Record<string, unknown>,
    signal?: AbortSignal,
) {
    const { result } = await callMethod<Result>(
        workspace.methodsUrl,
        {
            component: 'filament:agent',
            method,
            arguments: { ...data, scope: workspace.agent.scope },
            state: {},
        },
        signal,
        'manual',
    )
    if (!result) throw new Error('Missing conversation response.')
    return result
}
