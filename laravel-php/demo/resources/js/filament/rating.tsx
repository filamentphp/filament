import { type FieldProps, FieldWrapper, useField, withInputAttributes } from '@filament-hq/ui/react';
import type { ReactNode } from 'react';

export interface RatingFieldProps extends FieldProps {
    stars: number;
}

/** The demo's custom star rating field, which `app/Filament/Forms/Rating.php` sends as `rating`. */
export function RatingField({ stars, ...props }: RatingFieldProps & { slots: Record<string, ReactNode> }) {
    const field = useField(props);
    const chosen = typeof field.value === 'number' ? field.value : 0;
    const focusStar = chosen >= 1 && chosen <= stars ? chosen : 1;
    const choose = props.live?.onBlur ? field.setValue : field.commit;

    // Each radio carries the error, since a fieldset can't take focus.
    const describedBy = [props.helperText && field.descriptionId, field.error && field.errorId]
        .filter(Boolean)
        .join(' ');

    return (
        <FieldWrapper {...props} field={field} group className="demo-rating">
            <div
                {...withInputAttributes(props.extraAttributes, { className: 'demo-rating-stars' })}
                onBlur={(event) => {
                    if (!event.currentTarget.contains(event.relatedTarget)) field.blurred();
                }}
            >
                {Array.from({ length: stars }, (_, index) => index + 1).map((star) => (
                    <label key={star} className="demo-rating-star" data-active={star <= chosen ? '' : undefined}>
                        <input
                            {...withInputAttributes(props.extraInputAttributes, {
                                id: star === focusStar ? field.id : undefined,
                                'aria-describedby': describedBy || undefined,
                            })}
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
                ))}
            </div>
        </FieldWrapper>
    );
}
