import { type ContextType, useMemo } from 'react'

import type { FieldProps, SchemaComponent } from '../core/contract'
import { FormContext, LocalFieldContext } from './form'
import { Schema } from './schema'
import { fieldNames, shownValues } from './schema-values'

// Keep local controls out of a surrounding HTML form's submission too.
function localField(node: SchemaComponent): SchemaComponent {
    if (node.hidden) return node
    const { extraInputAttributes } = node.props as Partial<FieldProps>

    return {
        ...node,
        ...(node.schema && { schema: node.schema.map(localField) }),
        props: {
            ...node.props,
            extraInputAttributes: { ...extraInputAttributes, form: '' },
        },
    }
}

type LocalFieldsProps = Omit<
    NonNullable<ContextType<typeof LocalFieldContext>>,
    'shownValues' | 'errors'
> & {
    schema: SchemaComponent[]
    expressionFields?: Set<string>
    errors?: NonNullable<ContextType<typeof LocalFieldContext>>['errors']
    errorPrefix: string
}

export function LocalFields({
    schema,
    expressionFields,
    errors,
    errorPrefix,
    ...state
}: LocalFieldsProps) {
    const fields = useMemo(() => schema.map(localField), [schema])
    const messages = useMemo(
        () =>
            Object.fromEntries(
                Object.entries(errors ?? {})
                    .filter(([key]) => key.startsWith(errorPrefix))
                    .map(([key, value]) => [
                        key.slice(errorPrefix.length),
                        value,
                    ]),
            ),
        [errors, errorPrefix],
    )

    return (
        <FormContext.Provider value={null}>
            <LocalFieldContext.Provider
                value={{
                    ...state,
                    shownValues: shownValues(
                        state.values,
                        expressionFields ?? fieldNames(schema),
                    ),
                    errors: messages,
                }}
            >
                <Schema schema={fields} />
            </LocalFieldContext.Provider>
        </FormContext.Provider>
    )
}
