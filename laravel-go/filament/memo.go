package filament

import (
	"context"
	"reflect"

	"go.laravel.com/web"
)

// memo is what one request worked out about its forms, which it reuses
// rather than run their callbacks again, as they may query the database:
// each form's filled values, its components resolved for its latest values,
// and the options each select validated its chosen values with, which its
// submitted values come from. A submit that succeeded forgets it, since the
// handler may change what the callbacks find.
type memo struct {
	fills         map[string]*FormState
	trees         map[string]*tree
	subjects      map[string]resolvedSubject
	selectOptions map[selectLookup][]SelectOption
	request       *web.Request
}

// selectLookup is a select at a state path, and the values chosen in it,
// joined with NUL.
type selectLookup struct {
	field  *Select
	path   string
	values string
}

type memoKey struct{}

func withMemo(ctx context.Context) context.Context {
	request, _ := ctx.(*web.Request)
	return context.WithValue(ctx, memoKey{}, &memo{fills: map[string]*FormState{}, trees: map[string]*tree{}, subjects: map[string]resolvedSubject{}, selectOptions: map[selectLookup][]SelectOption{}, request: request})
}

// memoOf returns the memo of the request ctx is for, or nil outside one,
// which remembers nothing.
func memoOf(ctx context.Context) *memo {
	found, _ := ctx.Value(memoKey{}).(*memo)

	return found
}

// tree returns the components of the form whose absolute key is form, when
// they were last resolved for state, or nil.
func (m *memo) tree(form string, state *FormState) *tree {
	if m == nil {
		return nil
	}

	if kept := m.trees[form]; kept != nil && reflect.DeepEqual(state, kept.values) {
		return kept
	}

	return nil
}

func (m *memo) keepTree(form string, resolved *tree) {
	if m != nil {
		m.trees[form] = resolved
	}
}

// fill returns the filled values of the form whose absolute key is form,
// once loaded.
func (m *memo) fill(form string) (*FormState, bool) {
	if m == nil {
		return nil, false
	}

	values, ok := m.fills[form]

	return values, ok
}

func (m *memo) keepFill(form string, values *FormState) {
	if m != nil {
		m.fills[form] = values
	}
}

func (m *memo) forget() {
	if m != nil {
		m.fills = map[string]*FormState{}
		m.trees = map[string]*tree{}
		m.selectOptions = map[selectLookup][]SelectOption{}
	}
}

// keptSelectOptions returns the options a select validated the chosen
// values in lookup with.
func (m *memo) keptSelectOptions(lookup selectLookup) ([]SelectOption, bool) {
	if m == nil {
		return nil, false
	}

	options, ok := m.selectOptions[lookup]

	return options, ok
}

func (m *memo) keepSelectOptions(lookup selectLookup, options []SelectOption) {
	if m != nil {
		m.selectOptions[lookup] = options
	}
}
