package filament

import (
	"context"
	"errors"
	"slices"
	"strings"

	"go.laravel.com/web"
)

// pageState is what one request's components read from the page's state,
// such as the applied page filters: the outermost method body, the reads
// each rendered component made and the values resolved from it.
type pageState struct {
	// request is the method request whose body holds the state, or nil
	// for a visit.
	request *web.Request
	body    map[string]any
	bound   bool

	unclaimed []string
	frames    [][]string

	filters map[string]any
	charts  map[string]*chartFilterValues
}

var errUnclaimedPageState = errors.New("filament: a component that reads page state, such as page filters, needs a Key() and must be read-only, so it can refresh when the state changes")

func pageStateOf(ctx context.Context) *pageState {
	if memo := memoOf(ctx); memo != nil {
		return memo.pageState
	}

	return nil
}

// ReadPageState reads one page-state field that the browser sends with each
// method request, such as "pageFilters" or "chartFilters.orders::chart",
// splitting the path at its first dot, and records the read on the
// component being rendered, which then refreshes when the field changes. It
// returns nil on a visit. The value isn't validated: read page filters with
// [Context.PageFilters] instead.
func (c *Context) ReadPageState(path string) (any, error) { return c.readPageState(path, true) }

func (c *Context) readPageState(path string, track bool) (any, error) {
	state := pageStateOf(c)
	if state == nil {
		return nil, nil
	}
	if track {
		state.record(path)
	}
	if state.request == nil {
		return nil, nil
	}
	// Nested surface requests carry their own body, but page state stays on the outermost one.
	if !state.bound {
		body, err := state.request.Bind[map[string]any]()
		if err != nil {
			return nil, err
		}
		state.body, state.bound = body, true
	}

	field, key, nested := strings.Cut(path, ".")
	value := state.body[field]
	if nested {
		object, _ := value.(map[string]any)
		value = object[key]
	}

	return cloneValue(value), nil
}

func (s *pageState) record(path string) {
	if len(s.frames) == 0 {
		if !slices.Contains(s.unclaimed, path) {
			s.unclaimed = append(s.unclaimed, path)
		}

		return
	}
	frame := &s.frames[len(s.frames)-1]
	if !slices.Contains(*frame, path) {
		*frame = append(*frame, path)
	}
}

// enter starts recording the reads of a component, returning its frame for
// leave.
func (s *pageState) enter() int {
	s.frames = append(s.frames, nil)

	return len(s.frames) - 1
}

// leave returns the reads recorded since enter, discarding the frames of
// any render inside it that failed without leaving.
func (s *pageState) leave(frame int) []string {
	if frame >= len(s.frames) {
		return nil
	}
	paths := s.frames[frame]
	s.frames = s.frames[:frame]

	return paths
}

func (s *pageState) propagate(paths []string) {
	for _, path := range paths {
		s.record(path)
	}
}

// takeUnclaimed returns the reads that no keyed, read-only component claimed.
func (s *pageState) takeUnclaimed() []string {
	if s == nil {
		return nil
	}
	paths := s.unclaimed
	s.unclaimed = nil

	return paths
}

// render renders a component and gives the page-state paths it and
// the components inside it read to the nearest component the browser can
// refresh on its own.
func (t *tree) render(ctx context.Context, index int, state *FormState, read *targetRead) (wireNode, error) {
	reads := pageStateOf(ctx)
	if reads == nil {
		return t.renderContent(ctx, index, state, read)
	}

	frame := reads.enter()
	node, err := t.renderContent(ctx, index, state, read)
	paths := reads.leave(frame)
	if err != nil {
		return node, err
	}
	// The entry also follows what resolving it read, even when a cached
	// visibility check means this render read nothing.
	for _, path := range slices.Backward(t.entries[index].pageStateReads) {
		if !slices.Contains(paths, path) {
			paths = slices.Insert(paths, 0, path)
		}
	}
	if len(paths) == 0 {
		return node, nil
	}

	// A hidden component still follows the state, so it can reappear.
	if node.Key != "" && !t.entries[index].direct && t.readOnlyBranch(index) {
		node.PageState = paths
	} else {
		reads.propagate(paths)
	}

	return node, nil
}

// recordPageState runs read and keeps the page state it read on the entry
// index, such as a visibility or schema callback reading page filters while
// the tree resolves, so the entry claims it when it renders. Visibility reads
// are also kept separately for refreshes of hidden components.
func (t *tree) recordPageState(ctx context.Context, index int, visibility bool, read func() error) error {
	reads := pageStateOf(ctx)
	if reads == nil {
		return read()
	}

	frame := reads.enter()
	err := read()
	for _, path := range reads.leave(frame) {
		if !slices.Contains(t.entries[index].pageStateReads, path) {
			t.entries[index].pageStateReads = append(t.entries[index].pageStateReads, path)
		}
		if visibility && !slices.Contains(t.entries[index].visibilityPageStateReads, path) {
			t.entries[index].visibilityPageStateReads = append(t.entries[index].visibilityPageStateReads, path)
		}
	}

	return err
}
