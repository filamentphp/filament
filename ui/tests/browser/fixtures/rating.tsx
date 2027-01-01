import {
    type FieldProps,
    FieldWrapper,
    useField,
    withInputAttributes,
} from '@filament-hq/ui/react'
import type { ReactNode } from 'react'

export interface RatingFieldProps extends FieldProps {
    stars: number
}

/** A custom star rating field, built only on the public APIs an app's own field uses. */
export function RatingField({
    stars,
    ...props
}: RatingFieldProps & { slots: Record<string, ReactNode> }) {
    const field = useField(props)
    const chosen = typeof field.value === 'number' ? field.value : 0
    const focusStar = chosen >= 1 && chosen <= stars ? chosen : 1
    const choose = props.live?.onBlur ? field.setValue : field.commit

    // Each radio carries the error, since a fieldset can't take focus.
    const describedBy = [
        props.helperText && field.descriptionId,
        field.error && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')

    return (
        <FieldWrapper {...props} field={field} group>
            <div
                {...withInputAttributes(props.extraAttributes, {})}
                onBlur={(event) => {
                    if (!event.currentTarget.contains(event.relatedTarget))
                        field.blurred()
                }}
            >
                {Array.from({ length: stars }, (_, index) => index + 1).map(
                    (star) => (
                        <label key={star}>
                            <input
                                {...withInputAttributes(
                                    props.extraInputAttributes,
                                    {
                                        id:
                                            star === focusStar
                                                ? field.id
                                                : undefined,
                                        'aria-describedby':
                                            describedBy || undefined,
                                    },
                                )}
                                type="radio"
                                name={props.name}
                                value={star}
                                checked={star === chosen}
                                onChange={() => choose(star)}
                                aria-label={`${star} of ${stars} stars`}
                                aria-invalid={field.error ? true : undefined}
                            />
                            <span aria-hidden="true">★</span>
                        </label>
                    ),
                )}
            </div>
        </FieldWrapper>
    )
}
