import type { WizardProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    checkbox,
    component,
    form,
    SchemaStory,
    slot,
    textInput,
} from './support/schema'
import type { Server } from './support/server'

function projectWizard(props: WizardProps) {
    return component('wizard', props, {
        key: 'form.project',
        schema: [
            component(
                'wizard-step',
                {
                    label: 'Project',
                    description: 'Name and reference',
                    completedIcon: 'heroicon-o-folder-open',
                },
                {
                    key: 'form.project.details',
                    schemaLayout: { columns: { md: 2 } },
                    schema: [
                        textInput('name', 'Project name', {
                            required: true,
                        }),
                        textInput('reference', 'Reference'),
                    ],
                },
            ),
            component(
                'wizard-step',
                {
                    label: 'Team',
                    description: 'Invite a collaborator',
                    icon: 'heroicon-o-user-plus',
                },
                {
                    key: 'form.project.team',
                    schema: [
                        textInput('email', 'Email address', {
                            type: 'email',
                            autofocus: true,
                        }),
                    ],
                },
            ),
            component(
                'wizard-step',
                {
                    label: 'Notifications',
                    hiddenLabel: props.skippable,
                    description: 'Email updates',
                    icon: 'heroicon-o-bell',
                },
                {
                    key: 'form.project.notifications',
                    schema: [
                        checkbox('notify', 'Send weekly progress reports'),
                    ],
                },
            ),
            slot('previousAction', [button('Previous', { color: 'gray' })]),
            slot('nextAction', [
                button(
                    'Next',
                    {
                        action: { method: 'action', writing: true },
                    },
                    { key: 'form.project.nextAction.next' },
                ),
            ]),
            ...(props.usesFormActions
                ? []
                : [
                      slot('cancelAction', [
                          button('Cancel', {
                              color: 'gray',
                              url: '#projects',
                          }),
                      ]),
                      slot('submitAction', [
                          button(
                              'Create project',
                              { submit: true },
                              { key: 'form.project.submitAction.create' },
                          ),
                      ]),
                  ]),
        ],
    })
}

const defaults = {
    label: 'Create a project',
    startStep: 1,
    contained: true,
    skippable: false,
    hiddenHeader: false,
    usesFormActions: false,
    stepQueryStringKey: null,
}

const server =
    (props: WizardProps): Server =>
    ({ method, arguments: input, state }) => {
        if (
            method === 'action' &&
            (input.currentStepIndex !== 0 || props.skippable)
        )
            return { result: true }
        if (!state.name)
            return {
                result: null,
                errors: { name: 'Enter a project name.' },
                ...(method === 'action' && { validatedPaths: ['name'] }),
            }
        return method === 'submit'
            ? {
                  result: null,
                  submitted: { state, schema: [projectWizard(props)] },
              }
            : { result: true, validatedPaths: ['name'] }
    }

const meta = {
    title: 'Layout/Wizard',
    args: defaults,
    parameters: { server: server(defaults) },
    render: (props) => {
        return (
            <SchemaStory
                key={JSON.stringify(props)}
                wide
                schema={[
                    form(
                        [projectWizard(props)],
                        { name: '', reference: '', email: '', notify: true },
                        {
                            submitActionLabel: props.usesFormActions
                                ? 'Create project'
                                : null,
                        },
                    ),
                ]}
            />
        )
    },
} satisfies Meta<WizardProps>

export default meta
type Story = StoryObj<typeof meta>

/** Try Next with an empty project name, then enter one and press Enter. */
export const Playground: Story = {}

/** Jump between steps. Creating the project still requires a name. */
export const Skippable: Story = {
    args: { skippable: true, contained: false, startStep: 2 },
    parameters: {
        server: server({
            ...defaults,
            skippable: true,
            contained: false,
            startStep: 2,
        }),
    },
}

export const FormActions: Story = {
    args: { usesFormActions: true, contained: false },
    parameters: {
        server: server({
            ...defaults,
            usesFormActions: true,
            contained: false,
        }),
    },
}

export const HiddenHeader: Story = {
    args: { hiddenHeader: true },
    parameters: { server: server({ ...defaults, hiddenHeader: true }) },
}
