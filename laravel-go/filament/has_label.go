package filament

import "context"

// HasLabel is a value that labels itself, such as a constant of an enum-like
// type passed to forms.SelectOptions.
type HasLabel interface {
	Label() string
}

// HasLabelContext provides a request-specific label in preference to [HasLabel].
type HasLabelContext interface {
	LabelContext(ctx context.Context) string
}

// HasColor supplies a named color for a displayed value, or "" for none.
type HasColor interface {
	Color() Color
}

// HasIcon supplies an icon name for a displayed value, or "" for none.
type HasIcon interface {
	Icon() string
}

// HasDescription supplies supporting text for an option.
type HasDescription interface {
	Description() string
}

// HasDescriptionContext provides a request-specific description in preference to [HasDescription].
type HasDescriptionContext interface {
	DescriptionContext(ctx context.Context) string
}
