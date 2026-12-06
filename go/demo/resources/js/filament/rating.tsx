import { type FieldProps, useField } from '@filament-hq/ui/react';

export interface RatingFieldProps extends FieldProps {
    stars: number;
}

/** The demo's custom star rating field, which `filament/rating/rating.go` sends as `rating`. */
export function RatingField({
    name,
    label,
    helperText,
    required,
    disabled,
    afterStateUpdated,
    live,
    stars,
}: RatingFieldProps) {
    const field = useField({ name, afterStateUpdated, live });
    const chosen = typeof field.value === 'number' ? field.value : 0;

    return (
        <fieldset
            className="demo-rating"
            disabled={disabled}
            aria-invalid={field.error ? true : undefined}
            onBlur={field.blurred}
        >
            <legend className="fi-fo-field-label" data-required={required ? '' : undefined}>
                {label}
            </legend>
            <div className="demo-rating-stars">
                {Array.from({ length: stars }, (_, index) => index + 1).map((star) => (
                    <label key={star} className="demo-rating-star" data-active={star <= chosen ? '' : undefined}>
                        <input
                            type="radio"
                            name={name}
                            value={star}
                            checked={star === chosen}
                            onChange={() => field.commit(star)}
                            aria-label={`${star} of ${stars} stars`}
                        />
                        <span aria-hidden="true">★</span>
                    </label>
                ))}
            </div>
            {helperText && <p className="fi-fo-field-wrp-helper-text">{helperText}</p>}
            {field.error && <p className="fi-fo-field-wrp-error-message">{field.error}</p>}
        </fieldset>
    );
}
