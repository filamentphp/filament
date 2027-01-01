package filament

import (
	"context"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/web"
)

// memo is what one request worked out about its forms, which it reuses
// rather than run their callbacks again, as they may query the database:
// each form's filled values, and its components resolved for its latest
// values. A submit that succeeded forgets it, since the handler may change
// what the callbacks find.
type memo struct {
	owner                *Context
	surfacePath          []string
	dynamicSurfaceSchema bool
	formTargets          *tree
	fills                map[string]*FormState
	// filling loads each form's filled values, which uploads trust.
	filling map[string]func() (*FormState, error)
	trees   map[string]*tree
	// collections holds the fields with items of each form by state path.
	collections map[string]map[string]Field
	subjects    map[string]resolvedSubject
	request     *web.Request
	method      *methodRequest
	panel       *Panel
	page        *Page
	// remembered holds what fields.Remember loaded, with the form values it
	// loaded them for.
	remembered map[any]rememberedValue
	// rowLink is the link a table row that lists each link separately identified.
	rowLink *rowLink
	// route is the request whose route names a nested resource's parent
	// records, and routePage its page. Memos created inside the request,
	// such as for a transaction, keep them along with the verified parents.
	route     *web.Request
	routePage *Page
	parents   map[parentLookup]any
	// pageState is shared by every memo of the request.
	pageState *pageState
}

type memoKey struct{}

func (p *Panel) withMemo(request *web.Request, page *Page) context.Context {
	ctx := withMemo(request)
	memo := memoOf(ctx)
	memo.panel, memo.page = p, page
	if page != nil {
		memo.routePage = page
	}

	return ctx
}

func withMemo(ctx context.Context) context.Context {
	request, _ := ctx.(*web.Request)
	created := &memo{
		fills: map[string]*FormState{}, filling: map[string]func() (*FormState, error){}, trees: map[string]*tree{}, collections: map[string]map[string]Field{}, subjects: map[string]resolvedSubject{},
		remembered: map[any]rememberedValue{},
		request:    request,
		route:      request,
		parents:    map[parentLookup]any{},
		pageState:  &pageState{},
	}
	if outer := memoOf(ctx); outer != nil {
		created.parents = outer.parents
		if outer.pageState != nil {
			created.pageState = outer.pageState
		}
		if request == nil {
			created.route, created.routePage = outer.route, outer.routePage
		}
	}

	return context.WithValue(ctx, memoKey{}, created)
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

	if kept := m.trees[form]; kept != nil && state.sameValues(kept.values) {
		return kept
	}

	return nil
}

func (m *memo) keepTree(form string, resolved *tree) {
	if m != nil {
		m.trees[form] = resolved
	}
}

// collectionsOf returns the fields with items of the form whose absolute key
// is form, by state path, which resolving the form's components fills in.
func (m *memo) collectionsOf(form string) map[string]Field {
	if m == nil {
		return map[string]Field{}
	}
	if m.collections[form] == nil {
		m.collections[form] = map[string]Field{}
	}

	return m.collections[form]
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

func (m *memo) filler(form string) func() (*FormState, error) {
	if m == nil {
		return nil
	}

	return m.filling[form]
}

func (m *memo) recall(key any) (any, bool) {
	if m == nil {
		return nil, false
	}
	kept, ok := m.remembered[key]

	return kept.value, ok
}

func (m *memo) forget() {
	if m != nil {
		m.fills = map[string]*FormState{}
		m.trees = map[string]*tree{}
		m.remembered = map[any]rememberedValue{}
	}
}

type rememberedValue struct {
	values *FormState
	value  any
}

func init() {
	fields.Remember = func(ctx context.Context, key any, load func() (any, error)) (any, error) {
		memo := memoOf(ctx)
		here, inForm := ctx.(*Context)
		if memo == nil || !inForm {
			return load()
		}

		if kept, ok := memo.remembered[key]; ok && here.State.sameValues(kept.values) {
			return kept.value, nil
		}

		value, err := load()
		if err == nil {
			memo.remembered[key] = rememberedValue{values: copyState(here.State), value: value}
		}

		return value, err
	}
	fields.RecallInRequest = func(ctx context.Context, key any) (any, bool) {
		return memoOf(ctx).recall(requestMemoKey{key})
	}
	fields.RememberInRequest = func(ctx context.Context, key any, load func() (any, error)) (any, error) {
		memo := memoOf(ctx)
		if memo == nil {
			return load()
		}
		key = requestMemoKey{key}
		if kept, ok := memo.remembered[key]; ok {
			return kept.value, nil
		}

		value, err := load()
		if err == nil {
			memo.remembered[key] = rememberedValue{value: value}
		}

		return value, err
	}
}

// requestMemoKey keeps what fields.RememberInRequest loads apart from what
// fields.Remember loads for the same key.
type requestMemoKey struct{ key any }
