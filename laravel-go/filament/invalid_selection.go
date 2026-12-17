package filament

// InvalidSelection identifies a rejected list input, as distinct from a failure
// loading its options or running a query.
type InvalidSelection string

func (field InvalidSelection) Error() string {
	return "filament: invalid selection for " + string(field)
}
