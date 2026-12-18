import { Badge, Icon } from '@filament-hq/ui/react';

interface StatusColumnProps {
    state: 'open' | 'closed' | null;
}

export function StatusColumn({ state }: StatusColumnProps) {
    if (!state) return null;

    const open = state === 'open';

    return (
        <Badge color={open ? 'success' : 'gray'}>
            <Icon name={open ? 'heroicon-c-play' : 'heroicon-c-check-circle'} size="sm" />
            {open ? 'Open' : 'Closed'}
        </Badge>
    );
}
