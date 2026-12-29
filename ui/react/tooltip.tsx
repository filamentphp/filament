import {
    Tooltip,
    TooltipContent,
    type TooltipProps,
    TooltipTrigger,
} from '@ui-sdk/react/tooltip'
import { type ComponentProps, isValidElement, type ReactElement } from 'react'

type TriggerProps = ComponentProps<typeof TooltipTrigger>

/**
 * Adds a tooltip to a trigger. Every Filament tooltip goes through here, so they share one look and behaviour.
 * Without text it returns the trigger, unless `open` controls the tooltip, such as one that shows a copy result later.
 */
export function withTooltip(
    /** The trigger, or a render function that merges the trigger's props itself. */
    trigger: ReactElement | Extract<TriggerProps['render'], Function>,
    text: string | null | undefined,
    {
        container,
        side,
        triggerProps,
        ...options
    }: Omit<TooltipProps, 'children'> & {
        /** Where to render the tooltip, such as outside a menu, whose items can't contain one. */
        container?: HTMLElement | null
        side?: ComponentProps<typeof TooltipContent>['side']
        /** Props for the trigger part itself, such as a `ref`. */
        triggerProps?: Omit<TriggerProps, 'render'>
    } = {},
) {
    if (!text?.trim() && options.open === undefined && isValidElement(trigger))
        return trigger

    return (
        <Tooltip {...options}>
            <TooltipTrigger {...triggerProps} render={trigger} />
            {/* A `<span>`, since the trigger may sit inside a paragraph. */}
            <TooltipContent
                className="fi-tooltip"
                container={container ?? undefined}
                side={side}
                render={<span />}
            >
                <bdi>{text}</bdi>
            </TooltipContent>
        </Tooltip>
    )
}
