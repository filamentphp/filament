package filament

// TimelineSource supplies one independently paginated stream. Page returns
// nil, nil when the viewer cannot see it. Each method must authorize its
// own request, even when Page would omit the source.
type TimelineSource interface {
	Key() string
	Type() string
	Methods() map[string]Method
	Page(ctx *Context, cursor, focus *string) (*TimelinePage, error)
}

// TimelinePage contains visible entries and the cursor for the next page,
// or a nil cursor when there are no older entries.
type TimelinePage struct {
	Entries    []TimelineEntry
	NextCursor *string
	Props      map[string]any
}

// TimelineEntry has an ID unique within its source and a UTC OccurredAt
// timestamp formatted as 2006-01-02T15:04:05.000000Z.
type TimelineEntry struct {
	ID         string
	OccurredAt string
	Data       map[string]any
}
