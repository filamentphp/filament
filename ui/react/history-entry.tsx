import type { FormValue } from '../core/contract'
import { Badge } from './badge'
import type { TimelineEntryProps } from './timeline-source'

function actor(value: FormValue) {
    if (!value || typeof value !== 'object' || Array.isArray(value))
        return 'Unknown actor'
    const name = value.name
    if (typeof name !== 'string') return 'Unknown actor'
    if (value.kind === 'user') {
        const guard = value.guard
        return typeof guard === 'string' && guard !== 'web'
            ? `User #${name} (${guard})`
            : `User #${name}`
    }
    return `${value.kind === 'agent' ? 'Agent' : 'Process'}: ${name}`
}

function valueLabel(value: FormValue | undefined) {
    if (value === undefined) return <em>Unavailable</em>
    if (value === null) return <em>Not set</em>
    if (value === '') return <em>Blank</em>
    return typeof value === 'string' ? value : JSON.stringify(value)
}

export function HistoryEntry({ entry }: TimelineEntryProps) {
    const { source, requestedBy, performedBy, group, reason, fields } =
        entry.data
    return (
        <div className="fi-sc-history-entry">
            <div>
                <strong>{actor(performedBy)}</strong>
                {typeof source === 'string' && (
                    <Badge color="gray">
                        {source === 'model'
                            ? 'Model change'
                            : source === 'panel'
                              ? 'Panel'
                              : source}
                    </Badge>
                )}
                {typeof group === 'string' && <Badge>Group: {group}</Badge>}
            </div>
            {requestedBy != null && <p>Requested by {actor(requestedBy)}</p>}
            {typeof reason === 'string' && (
                <p>
                    <bdi>{reason}</bdi>
                </p>
            )}
            <dl>
                {Array.isArray(fields) &&
                    fields.map((field) => {
                        if (
                            !field ||
                            typeof field !== 'object' ||
                            Array.isArray(field) ||
                            typeof field.name !== 'string'
                        )
                            return null
                        return (
                            <div key={field.name}>
                                <dt>{field.name.replaceAll('_', ' ')}</dt>
                                <dd>
                                    {field.before === undefined &&
                                    field.after === undefined ? (
                                        <em>Changed · Values hidden</em>
                                    ) : (
                                        <>
                                            <span>
                                                <span className="fi-sr-only">
                                                    Before:{' '}
                                                </span>
                                                {valueLabel(field.before)}
                                            </span>
                                            <span aria-hidden="true">→</span>
                                            <span>
                                                <span className="fi-sr-only">
                                                    After:{' '}
                                                </span>
                                                {valueLabel(field.after)}
                                            </span>
                                        </>
                                    )}
                                </dd>
                            </div>
                        )
                    })}
            </dl>
        </div>
    )
}
