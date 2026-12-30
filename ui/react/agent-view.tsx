import { useId, useMemo, useState } from 'react'
import { flushSync } from 'react-dom'

import type { AgentView, SchemaComponent } from '../core/contract'
import {
    AgentWorkspaceContext,
    request,
    type AgentWorkspace,
} from './agent-context'
import { dataMethods, readData, type DataBinding } from './data'
import { MethodError } from './method-error'
import { denied } from './realtime'
import { Schema } from './schema'
import { useTranslations } from './translations'

interface ViewDefinition {
    schema: SchemaComponent[]
    bindings?: Record<string, DataBinding>
}

type ViewBuilder = (inputs: AgentView['inputs']) => ViewDefinition
const views = new Map<string, ViewBuilder>()

/** Registers application-owned schemas and data sources for named conversation views. */
export function registerAgentViews(builders: Record<string, ViewBuilder>) {
    for (const [name, build] of Object.entries(builders)) views.set(name, build)
}

export function ConversationView({
    workspace,
    id,
    message,
    position,
    view,
}: {
    workspace: AgentWorkspace
    id: string
    message: number
    position: number
    view: AgentView | null
}) {
    const t = useTranslations()
    const labelId = useId()
    const [unavailable, setUnavailable] = useState(false)
    // Saved turns are immutable. Keep their table state when a follow-up returns the history again.
    const [built] = useState(() => view && views.get(view.name)?.(view.inputs))
    const definition = useMemo(() => {
        if (!built || (view?.result && built.bindings)) return

        const read: typeof readData = async (url, input, signal) => {
            try {
                const { available } = await request<{ available: boolean }>(
                    workspace,
                    'view',
                    { id, message, view: position },
                    signal,
                )
                if (available !== true) {
                    throw new MethodError(
                        t('filament-panels::agent.view.unavailable'),
                        404,
                    )
                }

                return await readData(url, input, signal)
            } catch (error) {
                // A 422 can mean a column or filter is no longer permitted.
                const withdrawn =
                    error instanceof MethodError && error.status === 422
                // Unmount before the table can offer to retry a refused read.
                if (!signal?.aborted && (denied(error) || withdrawn))
                    flushSync(() => setUnavailable(true))
                throw error
            }
        }

        return {
            schema: built.schema,
            methods: dataMethods(built.schema, built.bindings ?? {}, read),
        }
    }, [workspace, id, message, position, built, view?.result, t])

    if (!view || !definition || unavailable) {
        return (
            <p className="fi-agent-hint" dir="auto">
                {t('filament-panels::agent.view.unavailable')}
            </p>
        )
    }

    return (
        <div
            className="fi-agent-view"
            role="group"
            aria-labelledby={labelId}
            data-result={view.result || undefined}
        >
            <strong id={labelId}>
                {t(
                    view.result
                        ? 'filament-panels::agent.view.result'
                        : 'filament-panels::agent.view.live',
                )}
            </strong>
            <AgentWorkspaceContext.Provider value={null}>
                <Schema {...definition} />
            </AgentWorkspaceContext.Provider>
            {view.result && (
                <p className="fi-agent-hint" dir="auto">
                    {t('filament-panels::agent.view.explanation')}
                </p>
            )}
        </div>
    )
}
