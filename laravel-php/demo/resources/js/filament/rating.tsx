import { type FieldProps, useField } from '@filament-hq/ui/react';

export interface RatingFieldProps extends FieldProps {
    stars: number;
}

/** The demo's custom star rating field, which `app/Filament/Forms/Rating.php` sends as `rating`. */
export function RatingField({ name, label, helperText, required, disabled, live, stars }: RatingFieldProps) {
    const field = useField({ name, live });
    const chosen = typeof field.value === 'number' ? field.value : 0;
    // Each radio carries the error, since a fieldset can't take focus.
    const describedBy = [helperText && field.descriptionId, field.error && field.errorId].filter(Boolean).join(' ');

    return (
        <fieldset className="demo-rating" disabled={disabled} onBlur={field.blurred}>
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
                            aria-invalid={field.error ? true : undefined}
                            aria-describedby={describedBy || undefined}
                        />
                        <span aria-hidden="true">★</span>
                    </label>
                ))}
            </div>
            {helperText && (
                <p id={field.descriptionId} className="fi-fo-field-wrp-helper-text">
                    {helperText}
                </p>
            )}
            {field.error && (
                <p id={field.errorId} className="fi-fo-field-wrp-error-message">
                    {field.error}
                </p>
            )}
        </fieldset>
    );
}
