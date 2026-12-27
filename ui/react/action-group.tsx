import {
    MenuGroup,
    MenuSub,
    MenuSubContent,
    MenuSubTrigger,
} from '@ui-sdk/react/menu'
import { type ReactNode, useContext } from 'react'

import type { ActionGroupProps } from '../core/contract'
import { ButtonScopeContext } from './action'
import {
    actionAttributes,
    actionTrigger,
    IconButton,
    withBadge,
} from './action-trigger'
import { Button } from './button'
import { Dropdown, position, useActionGroup } from './dropdown'
import { hasIcon, Icon } from './icon'
import { OperationScopeContext } from './operation-scope'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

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
    const t = useTranslations()
    const parent = useActionGroup()
    const { labelSuffix, dropdownPlacement: defaultPlacement } =
        useContext(ButtonScopeContext)
    const name = [
        label.trim() || t('filament-actions::group.trigger.label'),
        labelSuffix,
    ]
        .filter(Boolean)
        .join(' ')
    const operation = useContext(OperationScopeContext)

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
                aria-label={name}
            >
                {content}
            </div>
        )
    }

    if (parent && !dropdown) {
        return (
            <MenuGroup className="fi-action-group-section" aria-label={name}>
                {content}
            </MenuGroup>
        )
    }

    const buttonColor = color ?? 'gray'
    const unavailable = blocked || operation.busy
    const menuProps = {
        ...actionAttributes(extraDropdownAttributes),
        className: [
            parent && 'fi-dropdown-panel fi-action-group-menu',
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
                            'fi-dropdown-list-item fi-action-group-item fi-action-group-subtrigger',
                            extraAttributes?.class,
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        disabled={unavailable}
                        aria-label={withBadge(name, look.badge)}
                        render={
                            <Button color={buttonColor} variant="outlined" />
                        }
                    >
                        {item.content}
                    </MenuSubTrigger>,
                    tooltip,
                    { container: parent.tooltips },
                )}
                <MenuSubContent {...menuProps} {...position(dropdownPlacement)}>
                    {content}
                </MenuSubContent>
            </MenuSub>
        )
    }

    const attributes = {
        ...actionAttributes(extraAttributes),
        disabled: unavailable,
        color: buttonColor,
        size: look.size,
        'aria-label': withBadge(name, look.badge),
    }
    const button =
        kind !== 'iconButton' &&
        actionTrigger(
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
        <Dropdown
            {...menuProps}
            placement={dropdownPlacement ?? defaultPlacement}
            tooltip={tooltip}
            trigger={
                button ? (
                    <Button
                        {...attributes}
                        variant={button.variant}
                        className={[button.className, extraAttributes?.class]
                            .filter(Boolean)
                            .join(' ')}
                    >
                        {button.content}
                    </Button>
                ) : (
                    <IconButton
                        {...attributes}
                        label={label}
                        className={extraAttributes?.class?.toString()}
                        icon={
                            hasIcon(look.icon)
                                ? look.icon
                                : 'actions::action-group'
                        }
                        iconSize={look.iconSize}
                        badge={look.badge}
                        badgeColor={look.badgeColor}
                        variant={look.outlined ? 'outlined' : 'solid'}
                    />
                )
            }
        >
            {content}
        </Dropdown>
    )
}
