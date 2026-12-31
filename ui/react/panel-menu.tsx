import {
    Avatar as AvatarRoot,
    AvatarFallback,
    AvatarImage,
} from '@ui-sdk/react/avatar'
import { Popover, PopoverContent, PopoverTrigger } from '@ui-sdk/react/popover'
import {
    cloneElement,
    type ReactElement,
    type ReactNode,
    useRef,
    useState,
} from 'react'

import type { ActionGroupProps, SchemaComponent } from '../core/contract'
import { ButtonScopeContext } from './action'
import type { ButtonProps } from './button'
import { ActionMenuContext, Dropdown } from './dropdown'
import { Schema, useSchemaVisibility } from './schema'

export function Avatar({
    name,
    avatarUrl,
    className,
}: {
    name: string
    avatarUrl?: string
    className: string
}) {
    const initials = name
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((word) => Array.from(word)[0])
        .join('')
        .toUpperCase()

    return (
        <AvatarRoot className={`fi-avatar ${className}`} aria-hidden="true">
            {avatarUrl && <AvatarImage src={avatarUrl} alt="" />}
            <AvatarFallback data-initials={initials} />
        </AvatarRoot>
    )
}

// Searchable popovers use ordinary tab stops, not a menu's roving focus.
function wrapPopoverItem(trigger: ReactElement) {
    const button = trigger as ReactElement<ButtonProps>
    return cloneElement(button, {
        className: [button.props.className, 'fi-action-group-item']
            .filter(Boolean)
            .join(' '),
        variant: 'outlined',
    })
}

export function PanelMenu({
    trigger,
    indicator,
    label,
    className,
    container,
    placement = 'bottom-start',
    searchLabel,
    header,
    before = [],
    groups,
    children,
}: {
    trigger: ReactNode
    indicator?: ReactNode
    /** The trigger's accessible name, when its content doesn't give one. */
    label?: string
    className: string
    container?: HTMLElement | null
    placement?: ActionGroupProps['dropdownPlacement']
    searchLabel?: string
    /** Shown first, above the actions. */
    header?: ReactNode
    before?: SchemaComponent[]
    groups: SchemaComponent[][]
    children?: ReactNode
}) {
    const button = useRef<HTMLButtonElement>(null)
    const [tooltips, setTooltips] = useState<HTMLElement | null>(null)
    const visible = useSchemaVisibility()
    const hasItem = (items: SchemaComponent[]) =>
        items.some(
            (item) =>
                visible(item) &&
                !('hiddenTrigger' in item.props && item.props.hiddenTrigger),
        )
    const sections = groups.filter(hasItem)
    const hasBefore = hasItem(before)
    const triggerClass = `${className}-trigger`

    // The header only repeats the trigger, so a menu without anything to choose stays closed.
    if (!children && !hasBefore && !sections.length) {
        return <span className={triggerClass}>{trigger}</span>
    }

    const control = (
        <button type="button" className={triggerClass} aria-label={label}>
            {trigger}
            {indicator}
        </button>
    )
    const content = (
        <ButtonScopeContext.Provider value={{ inertia: true, color: 'gray' }}>
            {header}
            {hasBefore && (
                <div className="fi-dropdown-list">
                    <Schema schema={before} unwrapped />
                </div>
            )}
            {children}
            {sections.map((group, index) => (
                <div className="fi-dropdown-list" key={group[0].key ?? index}>
                    <Schema schema={group} unwrapped />
                </div>
            ))}
        </ButtonScopeContext.Provider>
    )

    if (!searchLabel) {
        return (
            <Dropdown
                trigger={control}
                container={container}
                className="fi-panel-menu"
                placement={placement}
                keepMounted
            >
                {content}
            </Dropdown>
        )
    }

    return (
        <Popover>
            <PopoverTrigger ref={button} render={control} />
            <PopoverContent
                container={container}
                className="fi-dropdown-panel fi-panel-menu"
                align="start"
                aria-label={searchLabel}
                initialFocus='input[type="search"]'
                keepMounted
            >
                <ActionMenuContext.Provider
                    value={{
                        activity: null,
                        trigger: () => button.current,
                        wrap: wrapPopoverItem,
                        tooltips,
                    }}
                >
                    {content}
                </ActionMenuContext.Provider>
            </PopoverContent>
            <div ref={setTooltips} className="fi-action-group-tooltips" />
        </Popover>
    )
}
