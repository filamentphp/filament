import { Fragment, type ReactNode } from 'react'

import type {
    FormProps,
    SchemaComponent,
    SectionProps,
    SelectFieldProps,
    TextInputFieldProps,
    TextProps,
} from '../core/contract'
import { Form } from './form'
import { Section } from './section'
import { SelectField } from './select'
import { Text } from './text'
import { TextInputField } from './text-input'

// Each schema component `type` that the Rust and Go packages send, and how
// to render it from its props. Child components arrive as `children`.
const components: Record<
    string,
    (props: Record<string, unknown>, children: ReactNode) => ReactNode
> = {
    section: (props, children) => (
        <Section {...(props as unknown as SectionProps)}>{children}</Section>
    ),
    text: (props) => <Text {...(props as unknown as TextProps)} />,
    form: (props, children) => (
        <Form {...(props as unknown as FormProps)}>{children}</Form>
    ),
    'text-input': (props) => (
        <TextInputField {...(props as unknown as TextInputFieldProps)} />
    ),
    select: (props) => (
        <SelectField {...(props as unknown as SelectFieldProps)} />
    ),
}

/** Renders the components of a schema that a Rust or Go page sends. */
export function Schema({ schema }: { schema: SchemaComponent[] }) {
    return (
        <div className="fi-sc">
            {schema.map((component, index) => {
                const render = components[component.type]

                if (!render) {
                    throw new Error(
                        `Filament has no component for the schema type \`${component.type}\`.`,
                    )
                }

                return (
                    <Fragment key={index}>
                        {render(
                            component.props,
                            component.schema && (
                                <Schema schema={component.schema} />
                            ),
                        )}
                    </Fragment>
                )
            })}
        </div>
    )
}
