import {
    Menu,
    MenuContent,
    MenuGroup,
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
    useState,
} from 'react'

import type { ActionGroupProps } from '../core/contract'
import { actionAttributes, actionTrigger, withBadge } from './action-trigger'
import { Button, type ButtonProps } from './button'
import { Icon } from './icon'
import { OperationScopeContext } from './operation-scope'
import { type SurfaceActivity, SurfaceActivityContext } from './surface-context'
import { withTooltip } from './tooltip'

interface ActionMenu {
    activity: SurfaceActivity | null
    trigger: () => HTMLElement | null
    wrap: (trigger: ReactElement, link: boolean) => ReactElement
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

export function wrapMenuItem(trigger: ReactElement, link: boolean) {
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

const placements = {
    top: ['top', 'center'],
    right: ['inline-end', 'center'],
    bottom: ['bottom', 'center'],
    left: ['inline-start', 'center'],
} as const

/** Maps Classic's placement, such as `bottom-start`, to the menu's side and alignment. */
function position(placement: ActionGroupProps['dropdownPlacement']) {
    if (!placement || placement === 'auto') return {}
    const [side, align] = placement.split('-') as [
        keyof typeof placements,
        'start' | 'end' | undefined,
    ]
    return { side: placements[side][0], align: align ?? placements[side][1] }
}

/** Arranges actions inline, as a section of the parent menu, or in a menu with nested submenus. */
export function ActionGroup({
    label,
    buttonGroup,
    color,
    disabled,
    tooltip,
    trigger: kind = 'iconButton',
    dropdown = true,
    dropdownPlacement,
    dropdownWidth,
    dropdownMaxHeight,
    extraAttributes,
    extraDropdownAttributes,
    children,
    ...look
}: ActionGroupProps & { children: ReactNode }) {
    const parent = useActionGroup()
    const activity = useContext(SurfaceActivityContext)
    const operation = useContext(OperationScopeContext)
    const trigger = useRef<HTMLButtonElement>(null)
    const [tooltips, setTooltips] = useState<HTMLElement | null>(null)

    if (!children) return null

    const blocked = disabled || operation.disabled
    const content = (
        <OperationScopeContext.Provider
            value={{ ...operation, disabled: blocked }}
        >
            {children}
        </OperationScopeContext.Provider>
    )

    if (!parent && (buttonGroup || !dropdown)) {
        return (
            <div
                className={
                    buttonGroup
                        ? 'fi-action-group fi-btn-group'
                        : 'fi-action-group'
                }
                role="group"
                aria-label={label}
            >
                {content}
            </div>
        )
    }

    if (parent && !dropdown) {
        return (
            <MenuGroup className="fi-action-group-section" aria-label={label}>
                {content}
            </MenuGroup>
        )
    }

    const buttonColor = color ?? 'gray'
    const unavailable = blocked || operation.busy
    const menuProps = {
        ...actionAttributes(extraDropdownAttributes),
        className: [
            'fi-action-group-menu',
            dropdownWidth && `fi-width-${dropdownWidth}`,
            extraDropdownAttributes?.class,
        ]
            .filter(Boolean)
            .join(' '),
        style: dropdownMaxHeight
            ? {
                  maxHeight: `min(${dropdownMaxHeight}, var(--available-height))`,
              }
            : undefined,
        ...position(dropdownPlacement),
        keepMounted: true,
    }

    if (parent) {
        const item = actionTrigger(
            { ...look, trigger: kind },
            {
                text: label,
                color: buttonColor,
                inMenu: true,
                after: (
                    <Icon
                        alias="actions::action-group.submenu-indicator"
                        size="sm"
                    />
                ),
            },
        )
        return (
            <MenuSub>
                {withTooltip(
                    <MenuSubTrigger
                        {...actionAttributes(extraAttributes)}
                        className={[
                            'fi-action-group-item fi-action-group-subtrigger',
                            extraAttributes?.class,
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        disabled={unavailable}
                        aria-label={withBadge(label, look.badge)}
                        render={
                            <Button color={buttonColor} variant="outlined" />
                        }
                    >
                        {item.content}
                    </MenuSubTrigger>,
                    tooltip,
                    { container: parent.tooltips },
                )}
                <MenuSubContent {...menuProps}>{content}</MenuSubContent>
            </MenuSub>
        )
    }

    const button = actionTrigger(
        { ...look, trigger: kind },
        {
            text: label,
            color: buttonColor,
            defaultIcon: 'actions::action-group',
            after: kind === 'button' && (
                <Icon
                    alias="actions::action-group.dropdown-indicator"
                    size="sm"
                />
            ),
        },
    )

    return (
        <Menu>
            {withTooltip(
                <MenuTrigger
                    {...actionAttributes(extraAttributes)}
                    ref={trigger}
                    disabled={unavailable}
                    aria-label={withBadge(
                        label.trim() || 'Actions',
                        look.badge,
                    )}
                    render={
                        <Button
                            color={buttonColor}
                            size={button.size}
                            variant={button.variant}
                            className={[
                                button.className,
                                extraAttributes?.class,
                            ]
                                .filter(Boolean)
                                .join(' ')}
                        />
                    }
                >
                    {button.content}
                </MenuTrigger>,
                tooltip,
            )}
            <MenuContent {...menuProps}>
                <ActionMenuContext.Provider
                    value={{
                        activity,
                        trigger: () => trigger.current,
                        wrap: wrapMenuItem,
                        tooltips,
                    }}
                >
                    {content}
                </ActionMenuContext.Provider>
            </MenuContent>
            <div ref={setTooltips} className="fi-action-group-tooltips" />
        </Menu>
    )
}
