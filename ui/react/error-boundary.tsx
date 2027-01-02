import { Component, type ReactNode } from 'react'

import { Icon } from './icon'
import { useTranslations } from './translations'

interface ErrorBoundaryProps {
    fallback: ReactNode
    /** Tries the children again when this changes, such as when the server sends a new component. */
    resetKey?: unknown
    children?: ReactNode
}

interface ErrorBoundaryState {
    failed: boolean
    resetKey?: unknown
}

/** Shows `fallback` instead of children that failed to render, so the rest of the page stays usable. */
export class ErrorBoundary extends Component<
    ErrorBoundaryProps,
    ErrorBoundaryState
> {
    state: ErrorBoundaryState = {
        failed: false,
        resetKey: this.props.resetKey,
    }

    static getDerivedStateFromError(): Partial<ErrorBoundaryState> {
        return { failed: true }
    }

    static getDerivedStateFromProps(
        props: ErrorBoundaryProps,
        state: ErrorBoundaryState,
    ): Partial<ErrorBoundaryState> | null {
        return Object.is(props.resetKey, state.resetKey)
            ? null
            : { failed: false, resetKey: props.resetKey }
    }

    render() {
        return this.state.failed ? this.props.fallback : this.props.children
    }
}

/** Stands in for a component the browser couldn't render. */
export function LoadingError() {
    const t = useTranslations()

    return (
        <p role="alert" className="fi-async-component-error">
            <Icon alias="async-component.error" size="sm" />
            <span>{t('filament::loading.error')}</span>
        </p>
    )
}
