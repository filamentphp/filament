import { Badge } from '@filament-hq/ui/react';

interface StatusColumnProps {
    state: 'open' | 'closed' | null;
}

export function StatusColumn({ state }: StatusColumnProps) {
    if (!state) return null;

    return <Badge color={state === 'open' ? 'success' : 'gray'}>{state === 'open' ? 'Open' : 'Closed'}</Badge>;
}
