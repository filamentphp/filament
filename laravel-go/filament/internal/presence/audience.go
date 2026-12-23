// Package presence connects schema components to the page's presence handler.
package presence

// Audience resolves the authenticated viewer or a cached identity using the current request.
type Audience[C any] struct {
	ForRecord   bool
	Name        string
	Participant func(ctx *C, identity string) (id, name string, err error)
}
