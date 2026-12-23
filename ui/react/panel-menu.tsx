import {
    Avatar as AvatarRoot,
    AvatarFallback,
    AvatarImage,
} from '@ui-sdk/react/avatar'
import { Menu, MenuContent, MenuTrigger } from '@ui-sdk/react/menu'
import { Popover, PopoverContent, PopoverTrigger } from '@ui-sdk/react/popover'
import {
    cloneElement,
    type ReactElement,
    type ReactNode,
    useRef,
    useState,
} from 'react'

import type { SchemaComponent } from '../core/contract'
import { ButtonScopeContext } from './action'
import { ActionMenuContext, wrapMenuItem } from './action-group'
import type { ButtonProps } from './button'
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
            <AvatarFallback>{initials}</AvatarFallback>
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
    className,
    container,
    searchLabel,
    before = [],
    groups,
    children,
}: {
    trigger: ReactNode
    indicator?: ReactNode
    className: string
    container?: HTMLElement | null
    searchLabel?: string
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

    if (!children && !hasBefore && !sections.length) {
        return <span className={triggerClass}>{trigger}</span>
    }

    const Root = searchLabel ? Popover : Menu
    const Trigger = searchLabel ? PopoverTrigger : MenuTrigger
    const Content = searchLabel ? PopoverContent : MenuContent
    return (
        <Root>
            <Trigger
                ref={button}
                className={triggerClass}
                render={<button type="button" />}
            >
                {trigger}
                {indicator}
            </Trigger>
            <Content
                container={container}
                className="fi-dropdown-panel fi-panel-menu"
                align="start"
                aria-label={searchLabel}
                {...(searchLabel && { initialFocus: 'input[type="search"]' })}
            >
                <ButtonScopeContext.Provider
                    value={{ inertia: true, color: 'gray' }}
                >
                    <ActionMenuContext.Provider
                        value={{
                            activity: null,
                            trigger: () => button.current,
                            wrap: searchLabel ? wrapPopoverItem : wrapMenuItem,
                            tooltips,
                        }}
                    >
                        {hasBefore && (
                            <div className="fi-dropdown-list">
                                <Schema schema={before} unwrapped />
                            </div>
                        )}
                        {children}
                        {sections.map((group, index) => (
                            <div
                                className="fi-dropdown-list"
                                key={group[0].key ?? index}
                            >
                                <Schema schema={group} unwrapped />
                            </div>
                        ))}
                    </ActionMenuContext.Provider>
                </ButtonScopeContext.Provider>
            </Content>
            <div ref={setTooltips} className="fi-action-group-tooltips" />
        </Root>
    )
}
