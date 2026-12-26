import {
    Badge,
    Button,
    Dropdown,
    DropdownDivider,
    DropdownItem,
    IconButton,
    Link,
    LoadingIndicator,
    Pagination,
    registerComponents,
    Section,
    useComponentMethod,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { useState } from 'react'

import { SchemaStory } from './support/schema'
import { delay } from './support/server'

function AssignTeam({ componentKey }: { componentKey: string }) {
    const { write } = useComponentMethod(componentKey)
    const [team, setTeam] = useState('Unassigned')
    const [pending, setPending] = useState(false)

    async function assign(team: string) {
        setPending(true)
        try {
            await write('assign', { team })
            setTeam(team)
        } catch {
            setTeam('Could not assign team')
        } finally {
            setPending(false)
        }
    }

    return (
        <div className="story-row">
            {pending ? (
                <LoadingIndicator label="Assigning…" />
            ) : (
                <Badge color="gray">{team}</Badge>
            )}
            <Dropdown
                placement="bottom-end"
                trigger={
                    <IconButton
                        label="Assign to team"
                        tooltip="Choose a team to review invoices"
                        icon="heroicon-o-user-plus"
                        disabled={pending}
                        focusableWhenDisabled
                    />
                }
            >
                <DropdownItem
                    icon="heroicon-o-banknotes"
                    badge={3}
                    badgeColor="success"
                    onClick={() => assign('Finance')}
                >
                    Finance
                </DropdownItem>
                <DropdownItem
                    icon="heroicon-o-lifebuoy"
                    badge={1}
                    onClick={() => assign('Support')}
                >
                    Support
                </DropdownItem>
                <DropdownDivider />
                <DropdownItem
                    icon="heroicon-o-user-group"
                    href="#teams"
                    color="primary"
                >
                    Manage teams
                </DropdownItem>
            </Dropdown>
        </div>
    )
}

registerComponents({
    'assign-team': (_props, { key }) => <AssignTeam componentKey={key} />,
})

const invoices = Array.from({ length: 23 }, (_, index) => ({
    number: 1074 - index,
    customer: [
        'Oak Studio',
        'Northstar',
        'Maple & Co.',
        'Fieldwork',
        'Summit Labs',
    ][index % 5],
    amount: [1250, 680, 340, 850, 460][index % 5],
}))

function RecentInvoices() {
    const [page, setPage] = useState(1)
    const [perPage, setPerPage] = useState(3)
    const [loading, setLoading] = useState(false)

    async function load(page: number, size = perPage) {
        setLoading(true)
        await delay(900)
        setPage(page)
        setPerPage(size)
        setLoading(false)
    }

    return (
        <div className="story-stack story-wide">
            <Section
                heading="Invoice review"
                description="Assign a team to review outstanding invoices"
                slots={{
                    afterHeader: (
                        <SchemaStory
                            schema={[
                                {
                                    type: 'assign-team',
                                    key: 'assignment',
                                    props: {},
                                },
                            ]}
                        />
                    ),
                }}
            />
            <Section
                heading="Recent invoices"
                description={null}
                slots={{
                    afterHeader: (
                        <div className="story-row">
                            {loading && (
                                <LoadingIndicator label="Loading invoices…" />
                            )}
                            <Button render={<a href="#new" />}>
                                New invoice
                            </Button>
                        </div>
                    ),
                    footer: (
                        <Pagination
                            label="Invoices"
                            page={page}
                            total={invoices.length}
                            perPage={perPage}
                            pageOptions={[3, 5, 10]}
                            loading={loading}
                            onPageChange={load}
                            onPerPageChange={(size) => load(1, size)}
                        />
                    ),
                }}
            >
                <div className="story-rows">
                    {invoices
                        .slice((page - 1) * perPage, page * perPage)
                        .map(({ number, customer, amount }) => (
                            <div key={number} className="story-invoice">
                                <Link href={`#invoice-${number}`}>
                                    INV-{number}
                                </Link>
                                <span>
                                    <bdi>{customer}</bdi>
                                </span>
                                <span>
                                    ${amount.toLocaleString('en-US')}.00
                                </span>
                            </div>
                        ))}
                </div>
            </Section>
        </div>
    )
}

const meta = {
    title: 'Foundations/Shared controls',
    component: RecentInvoices,
} satisfies Meta<typeof RecentInvoices>
export default meta

export const Invoices: StoryObj<typeof meta> = {
    parameters: {
        server: async () => {
            await delay(700)
            return { result: null }
        },
    },
}
