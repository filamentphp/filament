import {
    Menu,
    MenuContent,
    MenuItem,
    MenuSeparator,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import {
    cloneElement,
    type ComponentProps,
    createContext,
    type ReactElement,
    type ReactNode,
    useContext,
    useRef,
    useState,
} from 'react'

import type { ActionGroupProps, ActionTriggerProps } from '../core/contract'
import {
    actionTrigger,
    type Destination,
    linkAttributes,
} from './action-trigger'
import { Button, type ButtonProps } from './button'
import { type SurfaceActivity, SurfaceActivityContext } from './surface-context'
import { withTooltip } from './tooltip'

interface ActionMenu {
    activity: SurfaceActivity | null
    trigger: () => HTMLElement | null
    wrap: (trigger: ReactElement) => ReactElement
    /** Holds the items' tooltips, which can't be children of the menu. */
    tooltips: HTMLElement | null
}

export const ActionMenuContext = createContext<ActionMenu | null>(null)

export function useActionGroup() {
    const menu = useContext(ActionMenuContext)
    const activity = useContext(SurfaceActivityContext)

    // A dialog belongs to its opening action, but its buttons aren't menu items.
    return menu?.activity === activity ? menu : null
}

function wrapMenuItem(trigger: ReactElement) {
    const button = trigger as ReactElement<ButtonProps>
    return (
        <MenuItem
            className="fi-dropdown-list-item fi-action-group-item"
            disabled={button.props.disabled}
            label={button.props['aria-label']}
            onSelect={(event) => {
                // The SDK follows links but selects commands without a native keyboard click.
                if (
                    event instanceof KeyboardEvent &&
                    event.target instanceof HTMLElement &&
                    !event.target.matches('a[href]')
                ) {
                    event.target.click()
                }
            }}
            render={cloneElement(button, {
                variant: 'outlined',
                focusableWhenDisabled: true,
            })}
        />
    )
}

const placements = {
    top: ['top', 'center'],
    right: ['inline-end', 'center'],
    bottom: ['bottom', 'center'],
    left: ['inline-start', 'center'],
} as const

/** Maps Classic's placement, such as `bottom-start`, to the menu's side and alignment. */
export function position(placement: ActionGroupProps['dropdownPlacement']) {
    if (!placement || placement === 'auto') return {}
    const [side, align] = placement.split('-') as [
        keyof typeof placements,
        'start' | 'end' | undefined,
    ]
    return { side: placements[side][0], align: align ?? placements[side][1] }
}

export interface DropdownProps extends Pick<
    ComponentProps<typeof MenuContent>,
    'container' | 'finalFocus' | 'keepMounted' | 'style'
> {
    trigger: ReactElement<
        Pick<ButtonProps, 'disabled' | 'focusableWhenDisabled'>
    >
    placement?: ActionGroupProps['dropdownPlacement']
    tooltip?: string | null
    className?: string
    children: ReactNode
}

/** A menu of actions and links opened by a button. */
export function Dropdown({
    trigger,
    placement,
    tooltip,
    className,
    children,
    ...props
}: DropdownProps) {
    const activity = useContext(SurfaceActivityContext)
    const button = useRef<HTMLButtonElement>(null)
    const [tooltips, setTooltips] = useState<HTMLElement | null>(null)

    return (
        <Menu>
            {withTooltip(
                <MenuTrigger
                    ref={button}
                    disabled={trigger.props.disabled}
                    focusableWhenDisabled={trigger.props.focusableWhenDisabled}
                    render={trigger}
                />,
                tooltip,
            )}
            <MenuContent
                {...props}
                {...position(placement)}
                className={[
                    'fi-dropdown-panel',
                    'fi-action-group-menu',
                    className,
                ]
                    .filter(Boolean)
                    .join(' ')}
            >
                <ActionMenuContext.Provider
                    value={{
                        activity,
                        trigger: () => button.current,
                        wrap: wrapMenuItem,
                        tooltips,
                    }}
                >
                    {children}
                </ActionMenuContext.Provider>
            </MenuContent>
            <div ref={setTooltips} className="fi-action-group-tooltips" />
        </Menu>
    )
}

export type DropdownItemProps = Omit<
    ButtonProps,
    'children' | 'render' | 'variant' | 'ref'
> &
    Destination &
    Pick<ActionTriggerProps, 'icon' | 'badge' | 'badgeColor' | 'tooltip'> & {
        children: string
    }

/** A menu command, or a link when given an `href`. */
export function DropdownItem({
    children,
    icon,
    badge,
    badgeColor,
    tooltip,
    color = 'gray',
    ...props
}: DropdownItemProps) {
    const menu = useActionGroup()
    const item = actionTrigger(
        { trigger: 'dropdownItem', icon, badge, badgeColor, size: props.size },
        { text: children, color },
    )
    const button = (
        <Button {...linkAttributes(props)} color={color}>
            {item.content}
        </Button>
    )

    return withTooltip(wrapMenuItem(button), tooltip, {
        container: menu?.tooltips,
    })
}

/** Separates groups of dropdown items. */
export function DropdownDivider() {
    return <MenuSeparator className="fi-dropdown-divider" />
}
