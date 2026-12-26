package filament

import (
	"context"
	"maps"
)

type listOverride func(context.Context, *RecordList) (*RecordList, error)

// readNarrowing holds the settings [API] and [DataSource] share to narrow a
// resource's reads. Each type keeps its own fluent setters.
type readNarrowing struct {
	enabled         bool
	record          bool
	recordOnly      []string
	defaultList     bool
	defaultOverride listOverride
	// defaultFixed is whether defaultOverride returns a fixed list rather than run a callback.
	defaultFixed  bool
	listModifiers map[string]listOverride
	lists         []string
	only          []string
}

func newReadNarrowing() readNarrowing {
	return readNarrowing{enabled: true, record: true, defaultList: true}
}

func (n *readNarrowing) setDefaultList(list any) {
	switch value := list.(type) {
	case bool:
		n.defaultList, n.defaultOverride, n.defaultFixed = value, nil, false
	case *RecordList:
		if value == nil {
			panic("filament: use DefaultList(true) to reset the default list")
		}
		snapshot := *value
		if value.filters != nil {
			filters, err := cloneListFilters(value.filters)
			if err != nil {
				panic(err)
			}
			snapshot.filters = filters
		}
		n.defaultList, n.defaultFixed = true, true
		n.defaultOverride = func(context.Context, *RecordList) (*RecordList, error) { return &snapshot, nil }
	case func(context.Context, *RecordList) (*RecordList, error):
		if value == nil {
			panic("filament: use DefaultList(true) to reset the default list")
		}
		n.defaultList, n.defaultOverride, n.defaultFixed = true, value, false
	}
}

func (n *readNarrowing) setListModifier(name string, modify any) {
	n.listModifiers = maps.Clone(n.listModifiers)
	if n.listModifiers == nil {
		n.listModifiers = map[string]listOverride{}
	}
	switch configure := modify.(type) {
	case func(context.Context, *RecordList) (*RecordList, error):
		n.listModifiers[name] = configure
	case func(*RecordList) *RecordList:
		n.listModifiers[name] = func(_ context.Context, list *RecordList) (*RecordList, error) {
			return configure(list), nil
		}
	case func(*RecordList):
		n.listModifiers[name] = func(_ context.Context, list *RecordList) (*RecordList, error) {
			configure(list)

			return list, nil
		}
	}
}

func (n *readNarrowing) removeListModifier(name string) {
	n.listModifiers = maps.Clone(n.listModifiers)
	delete(n.listModifiers, name)
}

func (n readNarrowing) listRead(name string) listRead {
	override := n.defaultOverride
	if name != "" {
		override = n.listModifiers[name]
	}

	return listRead{only: n.only, override: override}
}

// checkLists reports named lists that are invalid, repeated or unregistered.
func (n readNarrowing) checkLists(at location, hasList func(string) bool, problem string) []error {
	var problems []error
	seen := map[string]bool{}
	for _, name := range n.lists {
		if !apiSegment.MatchString(name) || seen[name] || !hasList(name) {
			problems = append(problems, at.and("list", name).problem(problem))
		}
		seen[name] = true
	}

	return problems
}
