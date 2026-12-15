import { type FieldProps, FieldWrapper, useField } from '@filament-hq/ui/react';

export interface RatingFieldProps extends FieldProps {
    stars: number;
}

/** The demo's custom star rating field, which `app/Filament/Forms/Rating.php` sends as `rating`. */
export function RatingField({ stars, ...props }: RatingFieldProps) {
    const field = useField(props);
    const chosen = typeof field.value === 'number' ? field.value : 0;
    // Each radio carries the error, since a fieldset can't take focus.
    const describedBy = [props.helperText && field.descriptionId, field.error && field.errorId]
        .filter(Boolean)
        .join(' ');

    return (
        <FieldWrapper {...props} field={field} group className="demo-rating" rootProps={{ onBlur: field.blurred }}>
            <div className="demo-rating-stars">
                {Array.from({ length: stars }, (_, index) => index + 1).map((star) => (
                    <label key={star} className="demo-rating-star" data-active={star <= chosen ? '' : undefined}>
                        <input
                            type="radio"
                            name={props.name}
                            value={star}
                            checked={star === chosen}
                            onChange={() => field.commit(star)}
                            aria-label={`${star} of ${stars} stars`}
                            aria-invalid={field.error ? true : undefined}
                            aria-describedby={describedBy || undefined}
                        />
                        <span aria-hidden="true">★</span>
                    </label>
                ))}
            </div>
        </FieldWrapper>
    );
}
