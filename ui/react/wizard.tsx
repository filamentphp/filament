import { Button } from '@ui-sdk/react/button'
import {
    createContext,
    type ReactNode,
    useCallback,
    useContext,
    useId,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'
import { createPortal } from 'react-dom'

import type {
    FormValue,
    SchemaComponent,
    SchemaLayout,
    WizardProps,
    WizardStepProps,
} from '../core/contract'
import { ButtonScopeContext } from './action'
import { FormContext, useFieldState } from './form'
import { FormActionsContext } from './form-actions'
import { hasValidationErrors } from './form-updates'
import { hasIcon, Icon } from './icon'
import { withAttributes } from './input-attributes'
import { type OperationScope, OperationScopeContext } from './operation-scope'
import { Schema, useSchemaProps, useSchemaVisibility } from './schema'
import { PanelActiveContext, SchemaPanel } from './schema-panel'
import { useTranslations } from './translations'

interface Step extends WizardStepProps {
    key: string
    id: string
}

interface StepContext {
    current: string
    panel: (element: HTMLDivElement | null) => void
    reveal: (key: string) => void
    id: string
    hiddenHeader: boolean
    navigation: {
        getCurrentStepIndex: () => number
        goToStep: (key: string) => void
    }
}

const StepContext = createContext<StepContext | null>(null)

export function useWizard() {
    const wizard = useContext(StepContext)
    if (!wizard) throw new Error('useWizard() must be called inside a wizard.')
    return wizard.navigation
}

export function WizardStep({
    componentKey,
    gridContainer,
    label,
    extraAttributes,
    children,
}: WizardStepProps & {
    componentKey: string
    gridContainer?: boolean
    children: ReactNode
}) {
    const wizard = useContext(StepContext)!
    const active = wizard.current === componentKey
    const key = encodeURIComponent(componentKey)

    return (
        <SchemaPanel
            {...withAttributes(extraAttributes, {
                className: [
                    'fi-sc-wizard-step',
                    active && 'fi-active',
                    gridContainer && 'fi-grid-ctn',
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
            ref={active ? wizard.panel : undefined}
            id={String(extraAttributes?.id || `${wizard.id}-panel-${key}`)}
            role="group"
            aria-label={wizard.hiddenHeader ? label : undefined}
            aria-labelledby={
                wizard.hiddenHeader ? undefined : `${wizard.id}-label-${key}`
            }
            tabIndex={-1}
            active={active}
            onReveal={() => wizard.reveal(componentKey)}
        >
            {children}
        </SchemaPanel>
    )
}

function focusStep(panel: HTMLElement) {
    const document = panel.ownerDocument
    for (const element of panel.querySelectorAll<HTMLElement>(
        '[data-fi-autofocus], [autofocus]',
    )) {
        const control = element.dataset.fiAutofocus
            ? document.getElementById(element.dataset.fiAutofocus)
            : element
        if (!control || !panel.contains(control)) continue
        control.focus()
        if (document.activeElement === control) return
    }
    panel.focus()
}

function startSelection(
    steps: Step[],
    start: number,
    name?: string | null,
    reset?: number,
) {
    const value =
        name && typeof window !== 'undefined'
            ? new URLSearchParams(location.search).get(name)
            : null
    const saved = value
        ? (steps.find((step) => step.key === value) ??
          steps.find((step) => step.extraAttributes?.id === value))
        : undefined
    const step = saved ?? steps[start - 1] ?? steps[0]
    return { key: step?.key, index: steps.indexOf(step), reset }
}

function StepIndicator({
    step,
    index,
    completed,
}: {
    step: Step
    index: number
    completed: boolean
}) {
    return (
        <>
            <span
                className="fi-sc-wizard-header-step-icon-ctn"
                aria-hidden="true"
            >
                {completed ? (
                    hasIcon(step.completedIcon) ? (
                        <Icon name={step.completedIcon} />
                    ) : (
                        <Icon alias="schema::components.wizard.completed-step" />
                    )
                ) : hasIcon(step.icon) ? (
                    <Icon name={step.icon} />
                ) : (
                    <span className="fi-sc-wizard-header-step-number">
                        {index + 1}
                    </span>
                )}
            </span>
            <span className="fi-sc-wizard-header-step-text">
                <span
                    id={step.id}
                    className={[
                        'fi-sc-wizard-header-step-label',
                        step.hiddenLabel && 'fi-sr-only',
                    ]
                        .filter(Boolean)
                        .join(' ')}
                >
                    {step.label}
                </span>
                {step.description && (
                    <span className="fi-sc-wizard-header-step-description">
                        {step.description}
                    </span>
                )}
            </span>
        </>
    )
}

export function Wizard({
    schema,
    layout,
    label,
    startStep = 1,
    stepQueryStringKey,
    skippable = false,
    contained = true,
    hiddenHeader = false,
    usesFormActions = false,
    extraAttributes,
}: WizardProps & {
    schema: SchemaComponent[]
    layout?: SchemaLayout
}) {
    const id = useId()
    const t = useTranslations()
    const resolveProps = useSchemaProps()
    const form = useContext(FormContext)
    const fields = useFieldState()
    const operation = useContext(OperationScopeContext)
    const parentActive = useContext(PanelActiveContext)
    const actions = useContext(FormActionsContext)
    const visible = useSchemaVisibility()
    const slots: Record<string, ReactNode> = Object.create(null)
    let previousDisabled = false
    const panels: SchemaComponent[] = []
    const steps: Step[] = []
    for (const node of schema) {
        if (node.hidden) continue
        if (node.type === 'slot' && typeof node.props.slot === 'string') {
            const name = node.props.slot
            slots[name] =
                visible(node) && node.schema?.some(visible) ? (
                    <Schema schema={[node]} />
                ) : null
            const button = node.schema?.[0]
            if (name === 'previousAction' && button && !button.hidden) {
                const props = resolveProps(button)
                previousDisabled =
                    'disabled' in props && props.disabled === true
            }
            continue
        }
        if (node.type !== 'wizard-step' || !node.key || !visible(node)) continue
        panels.push(
            layout?.columns && !node.schemaLayout?.columns
                ? {
                      ...node,
                      schemaLayout: {
                          ...node.schemaLayout,
                          columns: layout.columns,
                      },
                  }
                : node,
        )
        const props = resolveProps(node) as WizardStepProps
        steps.push({
            ...props,
            key: node.key,
            id: `${id}-label-${encodeURIComponent(node.key)}`,
        })
    }

    const reset = form?.resetVersion
    const initial = () =>
        startSelection(steps, startStep, stepQueryStringKey, reset)
    const [selection, setSelection] = useState(initial)
    const found = steps.findIndex((step) => step.key === selection.key)
    const index =
        found < 0
            ? Math.min(Math.max(0, selection.index), steps.length - 1)
            : found
    const current = steps[index]?.key
    if (selection.reset !== reset || (!selection.key && current))
        setSelection(initial())
    else if (selection.key !== current || selection.index !== index)
        setSelection({ key: current, index, reset })

    const first = index <= 0
    const last = index >= steps.length - 1
    const customSubmit = Object.hasOwn(slots, 'submitAction')
    const customCancel = Object.hasOwn(slots, 'cancelAction')
    const register = actions?.register
    useLayoutEffect(() => {
        if (
            !register ||
            !parentActive ||
            !current ||
            !(usesFormActions || customSubmit || customCancel)
        )
            return
        return register(id, {
            first,
            last,
            usesFormActions,
            customSubmit,
            customCancel,
        })
    }, [
        id,
        register,
        parentActive,
        current,
        first,
        last,
        usesFormActions,
        customSubmit,
        customCancel,
    ])

    const panel = useRef<HTMLDivElement>(null)
    const header = useRef<HTMLOListElement>(null)
    const forward = useRef<HTMLElement | null>(null)
    const pending = useRef(false)
    const [busy, setBusy] = useState(false)
    const focus = useRef(false)
    const detached = useRef<HTMLDivElement | null>(null)
    const activePanel = useCallback((element: HTMLDivElement | null) => {
        const previous = panel.current
        if (previous?.contains(previous.ownerDocument.activeElement)) {
            detached.current = previous
        }
        panel.current = element
    }, [])
    const blocked = !!(
        operation.disabled ||
        operation.busy ||
        fields?.submitting ||
        busy ||
        !parentActive
    )
    const canJump = (position: number) =>
        !blocked && !previousDisabled && (position < index || skippable)
    const snapshot = { steps, current, index, reset, parentActive, canJump }
    const latest = useRef(snapshot)
    useLayoutEffect(() => {
        latest.current = snapshot
        const removed = detached.current
        detached.current = null
        if (
            !focus.current &&
            (!removed ||
                removed.isConnected ||
                removed.ownerDocument.activeElement !==
                    removed.ownerDocument.body)
        )
            return
        focus.current = false
        if (panel.current && parentActive) focusStep(panel.current)
    })

    const previous = useRef(current)
    useLayoutEffect(() => {
        const list = header.current
        const item = list?.children[index]
        if (!list || !item || !parentActive) return
        const observer = new ResizeObserver(() => {
            if (list.scrollWidth <= list.clientWidth) return
            const bounds = list.getBoundingClientRect()
            const step = item.getBoundingClientRect()
            if (step.left < bounds.left)
                list.scrollLeft += step.left - bounds.left
            else if (step.right > bounds.right)
                list.scrollLeft += step.right - bounds.right
        })
        observer.observe(list)
        observer.observe(item)
        return () => observer.disconnect()
    }, [current, index, hiddenHeader, parentActive])

    useLayoutEffect(() => {
        if (!stepQueryStringKey) return
        const restore = () => {
            const { steps, reset } = latest.current
            const restored = startSelection(
                steps,
                startStep,
                stepQueryStringKey,
                reset,
            )
            previous.current = restored.key
            setSelection(restored)
        }
        window.addEventListener('popstate', restore)
        return () => window.removeEventListener('popstate', restore)
    }, [stepQueryStringKey, startStep])

    useLayoutEffect(() => {
        if (previous.current === current) return
        previous.current = current
        if (!stepQueryStringKey || !current) return
        const url = new URL(location.href)
        url.searchParams.set(stepQueryStringKey, current)
        history.replaceState(history.state, '', url)
    }, [current, stepQueryStringKey])

    function select(key: string, moveFocus = true) {
        const { steps, reset } = latest.current
        const index = steps.findIndex((step) => step.key === key)
        if (index < 0) return
        focus.current = moveFocus
        setSelection({ key, index, reset })
    }

    function goToStep(key: string) {
        const state = latest.current
        if (pending.current || state.reset !== reset || key === state.current)
            return
        if (state.canJump(state.steps.findIndex((step) => step.key === key)))
            select(key)
    }

    if (!current) return null
    let sent: Record<string, FormValue> | undefined
    const next: OperationScope = {
        ...operation,
        arguments: {
            ...operation.arguments,
            currentStepIndex: index,
            currentStepKey: current,
        },
        disabled:
            operation.disabled ||
            fields?.submitting ||
            form?.uploading ||
            !parentActive,
        busy: operation.busy || busy,
        isCurrent: (values) => {
            // The queue checks before sending and again before installing a response.
            sent ??= values
            return (
                sent === values &&
                (operation.isCurrent?.(values) ?? true) &&
                latest.current.parentActive &&
                latest.current.current === current &&
                latest.current.index === index &&
                latest.current.reset === reset
            )
        },
        run: async (execute) => {
            if (pending.current || blocked)
                return { result: null, outcome: 'halt' }
            pending.current = true
            setBusy(true)
            try {
                const response = await execute()
                if (
                    response.result !== true ||
                    response.outcome ||
                    response.conflict ||
                    hasValidationErrors(response)
                )
                    return response

                // The write already installed its schema. A hook can insert a new next step or remove this one.
                const updated = latest.current
                if (
                    updated.reset !== reset ||
                    !updated.parentActive ||
                    (updated.current !== current &&
                        updated.steps.some((step) => step.key === current))
                )
                    return response
                const from = updated.steps.findIndex(
                    (step) => step.key === current,
                )
                const destination =
                    from < 0
                        ? (updated.steps.find(
                              (step) => step.key === steps[index + 1]?.key,
                          )?.key ?? updated.current)
                        : updated.steps[from + 1]?.key
                if (destination) select(destination)
                return response
            } finally {
                pending.current = false
                setBusy(false)
            }
        },
    }
    const back = first ? slots.cancelAction : slots.previousAction
    const proceed = last ? slots.submitAction : slots.nextAction
    const footer = (back || proceed) && (
        <div className="fi-sc-wizard-footer">
            {back && (
                <OperationScopeContext.Provider
                    value={{ ...operation, busy: blocked }}
                >
                    <ButtonScopeContext.Provider
                        value={{
                            onPress: first
                                ? undefined
                                : () => select(steps[index - 1].key),
                        }}
                    >
                        {back}
                    </ButtonScopeContext.Provider>
                </OperationScopeContext.Provider>
            )}
            {proceed && (
                <OperationScopeContext.Provider value={last ? operation : next}>
                    <ButtonScopeContext.Provider
                        value={
                            last
                                ? {}
                                : {
                                      validationRoot: panel,
                                      attributes: {
                                          ref: (element) => {
                                              forward.current = element
                                          },
                                      },
                                  }
                        }
                    >
                        <div className="fi-sc-wizard-forward">{proceed}</div>
                    </ButtonScopeContext.Provider>
                </OperationScopeContext.Provider>
            )}
        </div>
    )

    return (
        <div
            {...withAttributes(extraAttributes, {
                className: [
                    'fi-sc-wizard',
                    contained && 'fi-contained',
                    hiddenHeader && 'fi-sc-wizard-header-hidden',
                ]
                    .filter(Boolean)
                    .join(' '),
            })}
            onKeyDown={(event) => {
                if (
                    event.key !== 'Enter' ||
                    event.defaultPrevented ||
                    event.nativeEvent.isComposing ||
                    !(event.target instanceof HTMLInputElement) ||
                    !panel.current?.contains(event.target) ||
                    ![
                        'text',
                        'email',
                        'url',
                        'search',
                        'password',
                        'number',
                        'tel',
                        'date',
                        'time',
                        'datetime-local',
                        'week',
                        'month',
                    ].includes(event.target.type)
                )
                    return
                if (last && !blocked && !event.repeat) return
                event.preventDefault()
                if (!last && !blocked && !event.repeat) forward.current?.click()
            }}
        >
            {!hiddenHeader && (
                <ol
                    ref={header}
                    className="fi-sc-wizard-header"
                    aria-label={label || undefined}
                >
                    {steps.map((step, position) => {
                        const active = position === index
                        const completed = position < index
                        const customId = step.extraAttributes?.id
                        const panelId =
                            typeof customId === 'string' && customId
                                ? customId
                                : `${id}-panel-${encodeURIComponent(step.key)}`
                        return (
                            <li
                                key={step.key}
                                className={[
                                    'fi-sc-wizard-header-step',
                                    active && 'fi-active',
                                    completed && 'fi-completed',
                                ]
                                    .filter(Boolean)
                                    .join(' ')}
                            >
                                <Button
                                    type="button"
                                    className="fi-sc-wizard-header-step-btn"
                                    aria-controls={panelId}
                                    aria-current={active ? 'step' : undefined}
                                    disabled={!canJump(position)}
                                    onClick={() => goToStep(step.key)}
                                >
                                    <StepIndicator
                                        step={step}
                                        index={position}
                                        completed={completed}
                                    />
                                    {!active && (
                                        <span className="fi-sr-only">
                                            {completed
                                                ? t(
                                                      'filament-schemas::components.wizard.header.step.statuses.completed',
                                                  )
                                                : t(
                                                      'filament-schemas::components.wizard.header.step.statuses.upcoming',
                                                  )}
                                        </span>
                                    )}
                                </Button>
                                {position < steps.length - 1 && (
                                    <span
                                        aria-hidden="true"
                                        className="fi-sc-wizard-header-step-separator"
                                    />
                                )}
                            </li>
                        )
                    })}
                </ol>
            )}
            <StepContext.Provider
                value={{
                    current,
                    panel: activePanel,
                    id,
                    hiddenHeader,
                    reveal: (key) => select(key, false),
                    navigation: { getCurrentStepIndex: () => index, goToStep },
                }}
            >
                <Schema schema={panels} layout={layout} unwrapped />
                {usesFormActions && actions
                    ? actions.target && createPortal(footer, actions.target)
                    : footer}
            </StepContext.Provider>
        </div>
    )
}
