package filament

// Visibility is whether a component shows stored files through permanent or
// temporary URLs. It doesn't change who can read the files on their disk.
type Visibility string

const (
	// VisibilityPublic shows files through the disk's permanent URLs.
	VisibilityPublic Visibility = "public"
	// VisibilityPrivate shows files through temporary URLs.
	VisibilityPrivate Visibility = "private"
)
