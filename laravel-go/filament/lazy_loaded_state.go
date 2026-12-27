package filament

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

const maxLoadedStates = 500

// LazyLoadedStateGroup loads the lazy-loaded state of several entries in one
// request. Attach it to each entry with [EntryBase.LazyLoadedStateGroup].
type LazyLoadedStateGroup struct {
	name  Prop[string]
	state func(ctx *Context, records map[string]*Context) (map[string]any, error)
}

// NewLazyLoadedStateGroup returns a group with a name, or a callback that
// works it out from each entry's ctx. Entries load together when their group
// names match.
func NewLazyLoadedStateGroup[V string | func(ctx *Context) (string, error)](name V) *LazyLoadedStateGroup {
	return &LazyLoadedStateGroup{name: NewProp[string](name)}
}

// State sets the callback that returns the raw state of every entry in a
// group request, keyed by their lazy-loaded state keys. records holds each
// entry's ctx by the same keys, and ctx is the first entry's. It must be
// read-only and return every key; nil, zero and false are values.
func (g *LazyLoadedStateGroup) State(callback func(ctx *Context, records map[string]*Context) (map[string]any, error)) *LazyLoadedStateGroup {
	if callback == nil {
		panic("filament: State takes a callback, not nil")
	}
	g.state = callback

	return g
}

type lazyLoadedState struct {
	condition *Prop[bool]
	group     *LazyLoadedStateGroup
	key       *Prop[string]
}

// A group enables lazy loading unless a condition decides it.
func (s lazyLoadedState) configured() bool { return s.condition != nil || s.group != nil }

func (s lazyLoadedState) deferred(ctx *Context) (bool, error) {
	if s.condition != nil {
		return s.condition.Resolve(ctx)
	}

	return s.group != nil, nil
}

// LazyLoadedState loads the entry's state after the page renders, once the
// entry enters the viewport: true, or a callback that decides from ctx. False
// loads it with the page and also removes its group and key. Other server
// callbacks see a nil state.
func (e *EntryBase[Self]) LazyLoadedState[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	setting := NewProp[bool](condition)
	if !setting.dynamic() && !setting.value {
		e.lazyState = lazyLoadedState{}
	} else {
		e.lazyState.condition = &setting
	}

	return e.self
}

// LazyLoadedStateGroup loads the entry's state with the other entries of
// group in one request, and enables [EntryBase.LazyLoadedState] unless a
// callback decides it.
func (e *EntryBase[Self]) LazyLoadedStateGroup(group *LazyLoadedStateGroup) Self {
	if group == nil {
		panic("filament: LazyLoadedStateGroup takes a group, not nil; use WithoutLazyLoadedStateGroup")
	}
	e.lazyState.group = group

	return e.self
}

// WithoutLazyLoadedStateGroup removes the group and keeps any condition set
// with [EntryBase.LazyLoadedState]. Without a condition, the entry loads eagerly.
func (e *EntryBase[Self]) WithoutLazyLoadedStateGroup() Self {
	e.lazyState.group = nil

	return e.self
}

// LazyLoadedStateKey sets the key of the entry's value in its group's result,
// which defaults to the entry's name: text, or a callback that works it out
// from ctx, such as a record's ID for entries of several records.
func (e *EntryBase[Self]) LazyLoadedStateKey[V string | func(ctx *Context) (string, error)](key V) Self {
	e.lazyState.key = new(NewProp[string](key))

	return e.self
}

// WithoutLazyLoadedStateKey keys the entry's value by its name again.
func (e *EntryBase[Self]) WithoutLazyLoadedStateKey() Self {
	e.lazyState.key = nil

	return e.self
}

type lazyLoadedEntry struct {
	Label       string `json:"label"`
	HiddenLabel bool   `json:"hiddenLabel"`
	InlineLabel bool   `json:"inlineLabel"`
}

// Every entry built on EntryBase supports lazy-loaded state.
var _ lazyStateEntry = (*EntryBase[any])(nil)

type lazyStateEntry interface {
	EntryName() string
	lazyLoadedEntry(ctx *Context) (*lazyLoadedEntry, error)
	lazyLabelDynamic() bool
	requiredAttributes(ctx *Context) ([]string, error)
}

func (e *EntryLabelBase[Self]) lazyLabelDynamic() bool {
	return e.label.dynamic() || e.hiddenLabel.dynamic() || e.inlineLabel != nil && e.inlineLabel.dynamic()
}

func lazyMetadataDynamic(member lazyStateEntry, settings *componentSettings) bool {
	state := settings.lazyState

	return member.lazyLabelDynamic() || state.condition != nil && state.condition.dynamic() ||
		state.group != nil && state.group.name.dynamic() || state.key != nil && state.key.dynamic()
}

// planLazyMetadata requests the attributes an entry's dynamic lazy-loading
// callbacks require, once, so they share one read with their siblings.
// Without Requires, the callbacks read no attributes.
func planLazyMetadata(here *Context, entry *entry, member lazyStateEntry, source *displaySubject) ([]string, error) {
	if paths, planned := source.metadata[entry]; planned || !lazyMetadataDynamic(member, settingsOf(entry.component)) {
		return paths, nil
	}
	required, err := member.requiredAttributes(here)

	return planMetadata(source, entry, required), err
}

func planMetadata(source *displaySubject, entry *entry, required []string) []string {
	if paths, planned := source.metadata[entry]; planned {
		return paths
	}
	paths := required
	if paths == nil {
		paths = []string{}
	}
	source.metadata[entry] = paths
	source.request(paths)

	return paths
}

// lazyStateContext gives an entry's label, condition, group name and result
// key callbacks the resource attributes it requires, never the record
// itself or the deferred value. Fixed settings read nothing.
func lazyStateContext(here *Context, entry *entry) (*Context, error) {
	member, lazy := entry.component.(lazyStateEntry)
	settings := settingsOf(entry.component)
	source, bound := here.subjectInstance().(*displaySubject)
	if !lazy || !bound || !settings.lazyState.configured() || !lazyMetadataDynamic(member, settings) {
		return here, nil
	}
	paths, err := planLazyMetadata(here, entry, member, source)
	if err != nil {
		return nil, err
	}
	values, err := source.scoped(here, paths)
	if err != nil {
		return nil, err
	}
	scoped := *here
	scoped.subject = &subjectScope{subjectType: reflect.TypeFor[map[string]any](), instance: &values, parent: here.subject.parent}

	return &scoped, nil
}

// The label stays while the state loads, so its callbacks see a nil state.
func (e *EntryLabelBase[Self]) lazyLoadedEntry(ctx *Context) (*lazyLoadedEntry, error) {
	label, err := e.label.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	hidden, err := e.hiddenLabel.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	inline, err := e.inlineLabelSetting(ctx).Resolve(ctx)

	return &lazyLoadedEntry{Label: label, HiddenLabel: hidden, InlineLabel: inline}, err
}

// A group supplies the state, so a member reads only the attributes it requires.
func (e *EntryBase[Self]) requiredAttributes(ctx *Context) ([]string, error) {
	return e.requires.Resolve(ctx)
}

func (t *tree) stateDeferred(ctx *Context, index int) (bool, error) {
	settings := settingsOf(t.entries[index].component)
	if _, ok := t.entries[index].component.(lazyStateEntry); !ok || settings == nil {
		return false, nil
	}

	return settings.lazyState.deferred(ctx)
}

func lazyStateGroupDigest(ctx *Context, group *LazyLoadedStateGroup) (string, error) {
	name, err := group.name.Resolve(ctx)
	sum := sha256.Sum256([]byte(name))

	return hex.EncodeToString(sum[:]), err
}

type loadTarget struct {
	tree  *tree
	index int
	ctx   context.Context
	state *FormState
	// result is the digest of the result key a grouped row's key carries.
	result string
}

const resultKeyPrefix = ".result-"

// A grouped entry in a display row carries its result key, so a load can't
// read another record's value after the rows change on the server.
func resultKeySuffix(resultKey string) string {
	sum := sha256.Sum256([]byte(resultKey))

	return resultKeyPrefix + hex.EncodeToString(sum[:])
}

func splitResultKey(key string) (component, result string, ok bool) {
	separator := strings.LastIndex(key, resultKeyPrefix)
	if separator < 0 || len(key)-separator-len(resultKeyPrefix) != sha256.Size*2 {
		return key, "", false
	}
	if _, err := hex.DecodeString(key[separator+len(resultKeyPrefix):]); err != nil {
		return key, "", false
	}

	return key[:separator], key[separator:], true
}

func lazyStateResultKey(ctx *Context, member lazyStateEntry, settings *componentSettings) (string, error) {
	if setting := settings.lazyState.key; setting != nil {
		return setting.Resolve(ctx)
	}

	return member.EntryName(), nil
}

// loadTargets finds each key in the tree or in the rows of its display
// items, rebuilding only the rows a key names. A row whose item changed
// identity has a different key, so its targets go missing.
func (t *tree) loadTargets(ctx context.Context, keys []string, state *FormState, targets map[string]loadTarget) error {
	for _, key := range keys {
		if index := t.indexOf(key); index >= 0 {
			targets[key] = loadTarget{tree: t, index: index, ctx: ctx, state: state}
		} else if component, result, ok := splitResultKey(key); ok && t.indexOf(component) >= 0 {
			targets[key] = loadTarget{tree: t, index: t.indexOf(component), ctx: ctx, state: state, result: result}
		}
	}
	for index := range t.entries {
		display, ok := t.entries[index].component.(DisplayItemComponent)
		if !ok {
			continue
		}
		parentKeys, segment := t.displayPrefix(index, display)
		prefix := strings.Join(with(parentKeys, segment), ".")
		rows := map[string][]string{}
		for _, key := range keys {
			if _, found := targets[key]; !found && strings.HasPrefix(key, prefix) {
				row, _, _ := strings.Cut(key[len(prefix):], ".")
				rows[row] = append(rows[row], key)
			}
		}
		if len(rows) == 0 {
			continue
		}
		// A hidden or denied owner leaves its targets missing.
		if usable, _, err := t.usable(ctx, index, state, false); err != nil {
			return err
		} else if !usable {
			continue
		}
		here, err := t.contextAround(ctx, index, state)
		if err != nil {
			return err
		}
		if err := readDisplay(here, &t.entries[index], display); err != nil {
			return err
		}
		items, err := displayItemsAt(here, display)
		if err != nil {
			return err
		}
		resolved, err := t.displayRows(here, index, display, items, rows)
		if err != nil {
			return err
		}
		for _, row := range resolved {
			if err := row.tree.loadTargets(row.ctx, rows[row.id], row.ctx.State, targets); err != nil {
				return err
			}
		}
	}

	return nil
}

func lazyStateRequest(ctx context.Context, key string, arguments map[string]any) (keys []string, group string, grouped bool, err error) {
	rawComponents, hasComponents := arguments["components"]
	rawGroup, hasGroup := arguments["group"]
	if !hasComponents && !hasGroup {
		return []string{key}, "", false, nil
	}
	group, valid := rawGroup.(string)
	if !valid || strings.TrimSpace(group) == "" {
		return nil, "", true, wire.InvalidArguments("arguments.group", localization.Get(ctx, "filament-schemas::validation.group"))
	}
	invalid := wire.InvalidArguments("arguments.components", localization.Get(ctx, "filament-schemas::validation.lazy_components"))
	components, valid := rawComponents.([]any)
	if !valid || len(components) < 1 || len(components) > maxLoadedStates {
		return nil, "", true, invalid
	}
	keys = make([]string, len(components))
	seen := make(map[string]bool, len(components))
	for index, component := range components {
		member, valid := component.(string)
		if !valid || strings.TrimSpace(member) == "" || len(member) > maxNameBytes || seen[member] || index == 0 && member != key {
			return nil, "", true, invalid
		}
		keys[index], seen[member] = member, true
	}

	return keys, group, true, nil
}

// Only the entry it was loaded for reads the value, not another entry whose
// ResolveState a callback calls with the same ctx.
type loadedEntryState struct {
	component Component
	value     any
	subject   *subjectScope
}

type lazyStateMember struct {
	key       string
	target    loadTarget
	entry     *entry
	here      *Context
	resultKey string
}

// loadGroup checks every member's access and plans every attribute its
// callbacks and loader require before any read, so they share one read.
// It then calls the first member's loader once. A refresh passes its
// real-time subscription through to the rendered members.
func loadGroup(keys []string, digest string, targets map[string]loadTarget, updates *realtimeSubscription) (nodes []wireNode, ok bool, err error) {
	members := make([]lazyStateMember, 0, len(keys))
	for _, key := range keys {
		target, found := targets[key]
		if !found {
			return nil, false, nil
		}
		tree, index := target.tree, target.index
		if usable, _, err := tree.usable(target.ctx, index, target.state, false); !usable {
			return nil, err != nil, err
		}
		entry := &tree.entries[index]
		member, lazy := entry.component.(lazyStateEntry)
		if !lazy || settingsOf(entry.component).lazyState.group == nil {
			return nil, false, nil
		}
		here, err := tree.contextAround(target.ctx, index, target.state)
		if err != nil {
			return nil, true, err
		}
		if source, ok := here.subjectInstance().(*displaySubject); ok {
			required, err := member.requiredAttributes(here)
			if err != nil {
				return nil, true, err
			}
			if lazyMetadataDynamic(member, settingsOf(entry.component)) {
				planMetadata(source, entry, required)
			}
			source.requested[entry] = required
			source.request(required)
		}
		members = append(members, lazyStateMember{key: key, target: target, entry: entry, here: here})
	}

	seen := make(map[string]bool, len(members))
	var group *LazyLoadedStateGroup
	for position := range members {
		member := &members[position]
		settings := settingsOf(member.entry.component)
		meta, err := lazyStateContext(member.here, member.entry)
		if err != nil {
			return nil, true, err
		}
		deferred, err := member.target.tree.stateDeferred(meta, member.target.index)
		if err != nil || !deferred {
			return nil, err != nil, err
		}
		if memberDigest, err := lazyStateGroupDigest(meta, settings.lazyState.group); err != nil || memberDigest != digest {
			return nil, err != nil, err
		}
		if group == nil {
			group = settings.lazyState.group
		}
		if member.resultKey, err = lazyStateResultKey(meta, member.entry.component.(lazyStateEntry), settings); err != nil {
			return nil, true, err
		}
		if member.entry.entryScope.displayItem && member.target.result != resultKeySuffix(member.resultKey) || !member.entry.entryScope.displayItem && member.target.result != "" {
			return nil, false, nil
		}
		if seen[member.resultKey] {
			return nil, true, fmt.Errorf("filament: more than one lazy-loaded entry has the state key %q", member.resultKey)
		}
		seen[member.resultKey] = true
	}
	if group.state == nil {
		return nil, true, errors.New("filament: a lazy-loaded state group needs a State callback")
	}

	records := make(map[string]*Context, len(members))
	for _, member := range members {
		if err := readDisplay(member.here, member.entry, member.entry.component); err != nil {
			return nil, true, err
		}
		records[member.resultKey] = member.here
	}
	values, err := group.state(members[0].here.Clone(), records)
	if err != nil {
		return nil, true, err
	}

	nodes = make([]wireNode, 0, len(members))
	for _, member := range members {
		value, found := values[member.resultKey]
		if !found {
			return nil, true, fmt.Errorf("filament: the lazy-loaded state group did not return the key %q", member.resultKey)
		}
		loaded := &loadedEntryState{component: member.entry.component, value: value, subject: member.here.subject}
		node, err := member.target.tree.render(member.target.ctx, member.target.index, member.target.state, &targetRead{updates: updates, loaded: loaded})
		if err != nil {
			return nil, true, err
		}
		node.Key = member.key
		nodes = append(nodes, node)
	}

	return nodes, true, nil
}

// refreshGroupedState renders a polled or real-time grouped entry with its
// group's value for it alone, so a refresh never reads its own state.
func (t *tree) refreshGroupedState(ctx context.Context, here *Context, index int, state *FormState, updates *realtimeSubscription) (node wireNode, grouped bool, err error) {
	group := settingsOf(t.entries[index].component).lazyState.group
	if group == nil {
		return node, false, nil
	}
	meta, err := lazyStateContext(here, &t.entries[index])
	if err != nil {
		return node, true, err
	}
	deferred, err := t.stateDeferred(meta, index)
	if err != nil || !deferred {
		return node, false, err
	}
	digest, err := lazyStateGroupDigest(meta, group)
	if err != nil {
		return node, true, err
	}
	key := t.entries[index].key
	nodes, ok, err := loadGroup([]string{key}, digest, map[string]loadTarget{key: {tree: t, index: index, ctx: ctx, state: state}}, updates)
	if err == nil && !ok {
		err = fmt.Errorf("filament: the lazy-loaded entry %q is no longer available", key)
	}
	if err != nil {
		return node, true, err
	}

	return nodes[0], true, nil
}
