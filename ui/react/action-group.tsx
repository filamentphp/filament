import {
    Menu,
    MenuContent,
    MenuItem,
    MenuSub,
    MenuSubContent,
    MenuSubTrigger,
    MenuTrigger,
} from '@ui-sdk/react/menu'
import {
    cloneElement,
    createContext,
    type ReactElement,
    type ReactNode,
    useContext,
    useRef,
} from 'react'

import type { ActionGroupProps } from '../core/contract'
import { Button, type ButtonProps } from './button'
import { Icon } from './icon'
import { OperationScopeContext } from './operation-scope'
import { type SurfaceActivity, SurfaceActivityContext } from './surface-context'

interface ActionMenu {
    activity: SurfaceActivity | null
    trigger: () => HTMLElement | null
    wrap: (trigger: ReactElement, link: boolean) => ReactElement
}

const ActionMenuContext = createContext<ActionMenu | null>(null)

export function useActionGroup() {
    const menu = useContext(ActionMenuContext)
    const activity = useContext(SurfaceActivityContext)

    // A dialog belongs to its opening action, but its buttons aren't menu items.
    return menu?.activity === activity ? menu : null
}

function wrap(trigger: ReactElement, link: boolean) {
    const button = trigger as ReactElement<ButtonProps>
    return (
        <MenuItem
            className="fi-action-group-item"
            disabled={button.props.disabled}
            label={button.props['aria-label']}
            onSelect={(event) => {
                // The SDK follows links but selects commands without a native keyboard click.
                if (
                    !link &&
                    event instanceof KeyboardEvent &&
                    event.target instanceof HTMLElement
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

/** Arranges actions inline or in a menu with nested submenus. */
export function ActionGroup({
    label,
    buttonGroup,
    icon,
    color,
    disabled,
    children,
}: ActionGroupProps & { children: ReactNode }) {
    const parent = useActionGroup()
    const activity = useContext(SurfaceActivityContext)
    const operation = useContext(OperationScopeContext)
    const trigger = useRef<HTMLButtonElement>(null)

    if (!children) return null

    const blocked = disabled || operation.disabled
    const content = (
        <OperationScopeContext.Provider
            value={{ ...operation, disabled: blocked }}
        >
            {children}
        </OperationScopeContext.Provider>
    )

    if (buttonGroup && !parent) {
        return (
            <div className="fi-action-group" role="group" aria-label={label}>
                {content}
            </div>
        )
    }

    const title = (
        <>
            {icon && <Icon name={icon} className="fi-btn-icon" />}
            {label}
            <Icon
                alias={
                    parent
                        ? 'actions::action-group.submenu-indicator'
                        : 'actions::action-group.dropdown-indicator'
                }
                size="sm"
            />
        </>
    )
    const unavailable = blocked || operation.busy

    if (parent) {
        return (
            <MenuSub>
                <MenuSubTrigger
                    className="fi-action-group-item fi-action-group-subtrigger"
                    disabled={unavailable}
                    render={
                        <Button color={color ?? 'gray'} variant="outlined" />
                    }
                >
                    {title}
                </MenuSubTrigger>
                <MenuSubContent className="fi-action-group-menu" keepMounted>
                    {content}
                </MenuSubContent>
            </MenuSub>
        )
    }

    return (
        <Menu>
            <MenuTrigger
                ref={trigger}
                disabled={unavailable}
                render={<Button color={color ?? 'gray'} />}
            >
                {title}
            </MenuTrigger>
            <MenuContent className="fi-action-group-menu" keepMounted>
                <ActionMenuContext.Provider
                    value={{ activity, trigger: () => trigger.current, wrap }}
                >
                    {content}
                </ActionMenuContext.Provider>
            </MenuContent>
        </Menu>
    )
}
