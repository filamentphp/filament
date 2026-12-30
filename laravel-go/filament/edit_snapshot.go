package filament

import (
	"cmp"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// ErrEditConflict tells a protected form that SubmitUsing's conditional write
// was rejected because the subject changed. Return it only when nothing was
// saved. Filament compares the draft again without repeating the submission.
var ErrEditConflict = errors.New("filament: the subject changed before the edit was saved")

type editConflict struct {
	Fields []map[string]any `json:"fields"`
	Reason string           `json:"reason,omitempty"`
}

func editFailure(reason string) *editConflict {
	return &editConflict{Fields: []map[string]any{}, Reason: reason}
}

// Only fingerprints cross requests. A fill callback may map distinct stored
// values to the same browser value, so keep both sides of that conversion.
type editProof struct {
	Actor         string
	Scope         string
	Identities    map[string]string
	Records       map[string]string
	Parents       map[string]string
	Fields        map[string]editValue
	Relationships map[string][]string
	ManualLists   map[string]manualListProof `json:"lists,omitempty"`
}

type manualListProof struct {
	Visible string
	Rows    map[string]bool
}

type editValue struct {
	Filled     string `json:"f"`
	Stored     string `json:"s,omitempty"`
	Definition string `json:"d"`
	Multiple   bool   `json:"m,omitempty"`
}

type editSnapshot struct {
	editProof
	state      *FormState
	tree       *tree
	indexes    map[string]int
	items      map[string]map[string]Item
	revealed   *editSnapshot
	unverified []string
}

type (
	editProofKey struct{}
	editLockKey  struct{}
)

type editTransaction struct {
	afterSave       func(*Context) error
	original        editProof
	scope           *submissionScope
	related         map[relatedKey]any
	preserved       map[string]bool
	adopted         map[string]bool
	changedChildren map[string]string // Relationship binding to submitted state path.
	blockedLists    map[string]bool
}

func editing(ctx context.Context) *editTransaction {
	edit, _ := ctx.Value(editLockKey{}).(*editTransaction)

	return edit
}

var errEditStructure = errors.New("filament: the edited relationships have changed")

func previouslyOwned(ctx *Context, selector any) bool {
	original, _ := ctx.Value(editProofKey{}).(*editProof)
	if original == nil {
		return false
	}
	// The same selector may occur under a different relationship or parent.
	var path, prefix string
	for _, segment := range ctx.where.container {
		prefix = join(prefix, segment)
		if _, collection := original.Relationships[path]; collection {
			path = editItem(path, ctx.State.Get(join(prefix, "_record")))
		} else {
			path = join(path, segment)
		}
	}

	return slices.Contains(original.Relationships[path], editItem(path, selector))
}

type relatedKey struct {
	parent         reflect.Type
	id, name, path string
}

func relationshipKey[T any](record *T, name, path string) relatedKey {
	return relatedKey{reflect.TypeFor[T](), persistenceKey(record), name, path}
}

type editRows[T any] struct {
	members  []T
	children []T
	filtered bool
}

func fingerprint(value any) string {
	encoded, err := json.Marshal(value)
	if err != nil {
		// Never silently collapse two values into an empty fingerprint.
		panic(fmt.Errorf("filament: cannot fingerprint the edit value: %w", err))
	}
	hash := sha256.Sum256(encoded)

	return base64.RawURLEncoding.EncodeToString(hash[:16])
}

// A refill can assign new browser keys to the same rows. Only Items lose
// their keys: nested objects still identify their fields by name.
func manualEditValue(value any) any {
	switch value := value.(type) {
	case Items:
		rows := make([]any, len(value))
		for index, item := range value {
			rows[index] = manualEditValue(item.Values)
		}

		return rows
	case map[string]any:
		if value == nil {
			return nil
		}
		fields := make(map[string]any, len(value))
		for name, field := range value {
			fields[name] = manualEditValue(field)
		}

		return fields
	}

	return value
}

func manualListFingerprint(path string, state map[string]any) string {
	values := map[string]any{}
	for name, value := range state {
		if name == path || strings.HasPrefix(name, path+".") {
			values[name] = value
		}
	}

	return fingerprint(values)
}

func (p *editProof) rememberManualList(path string, resolved *tree, visible map[string]any) {
	if p.ManualLists == nil {
		p.ManualLists = map[string]manualListProof{}
	}
	rows := map[string]bool{}
	for _, child := range resolved.entries {
		if child.item != "" && strings.HasPrefix(child.path, path+".") {
			rows[fingerprint(child.path)] = true
		}
	}
	p.ManualLists[path] = manualListProof{Visible: manualListFingerprint(path, visible), Rows: rows}
}

// A newly visible child can receive a default absent from the browser's
// draft. A manual list has no record identities: refill it as a whole only
// if the original visible values, order and keys are still intact.
func (p manualListProof) missingChild(path string, resolved *tree, visible, submitted map[string]any) bool {
	if _, sent := submitted[path]; !sent {
		return false
	}
	for name := range visible {
		if _, supplied := submitted[name]; supplied || !strings.HasPrefix(name, path+".") {
			continue
		}
		// Intentionally added rows still receive their defaults.
		for _, index := range resolved.fieldsAt(name) {
			row := resolved.parentRepeater(index)
			if p.Rows[fingerprint(join(row.path, row.itemKey))] {
				return true
			}
		}
	}

	return false
}

func (p *ModelPersistence[T]) editIdentity(ctx *Context, record *T) (string, error) {
	var generation any
	if p.generation != nil {
		var err error
		generation, err = p.generation(ctx, record)
		if err != nil {
			return "", err
		}
	}
	kind := reflect.TypeFor[T]()

	return fingerprint([]any{kind.PkgPath(), kind.Name(), persistenceKey(record), generation}), nil
}

func recordFingerprint(record any) string {
	// Deleting an owned record also deletes its unmapped attributes.
	attributes := map[string]any{}
	for _, field := range db.Fields(reflect.TypeOf(record).Elem()) {
		value := field.Value(reflect.ValueOf(record).Elem())
		if _, encrypted := value.Interface().(interface{ UsesPreviousKey() bool }); encrypted && (value.Kind() != reflect.Pointer || !value.IsNil()) {
			value = reflect.Indirect(value).FieldByName("Value")
		}
		attributes[field.Column] = value.Interface()
	}

	return fingerprint(attributes)
}

func (p *ModelPersistence[T]) captureRelated(ctx *Context, snapshot *editSnapshot, path string, records []T, many bool) error {
	keys := make([]string, len(records))
	for index := range records {
		record := &records[index]
		here := recordContext(ctx, record)
		if err := p.authorizeRecord(here, PersistenceOperationRead); err != nil {
			return err
		}
		key := path
		if many {
			key = editItem(path, persistenceKey(record))
			snapshot.Parents[key] = path
		}
		keys[index] = key
		identity, err := p.editIdentity(here, record)
		if err != nil {
			return err
		}
		snapshot.Identities[key] = identity
		snapshot.Records[key] = recordFingerprint(record)
	}
	snapshot.Relationships[path] = keys

	return nil
}

func editItem(path string, selector any) string {
	return path + ".@" + fingerprint(selectorKey(selector))
}

func editActor(ctx *Context) string {
	memo := memoOf(ctx)
	for memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	// Laravel exposes the ID as text. A protected panel also binds the user type in PanelLogin[U].
	return fingerprint([]string{fmt.Sprintf("%T", memo.panel.auth), auth.ID(ctx.Request()), tenantSignature(ctx)})
}

// A mutation must retain the rows reconciled with a concurrent edit.
func (e *editTransaction) checkMutation(base string, original *FormState, mutated map[string]any) error {
	for _, path := range e.changedChildren {
		if base != "" && !strings.HasPrefix(path, base+".") {
			continue
		}
		relative := strings.TrimPrefix(path, base+".")
		before, existed := getPath(original, relative)
		after, present := getPath(mutated, relative)
		if existed != present || !sameEditSelectors(before, after, "_record") || !sameEditSelectors(after, before, "_record") {
			return errEditStructure
		}
	}

	return nil
}

// An outer transform can replace an inner list after that list's own
// transforms ran. Check selectors throughout the submitted subtree.
func sameEditSelectors(before, after any, identity string) bool {
	switch value := before.(type) {
	case []any:
		items, ok := after.([]any)
		if !ok || len(items) != len(value) {
			return false
		}
		for index, item := range value {
			if !sameEditSelectors(item, items[index], identity) {
				return false
			}
		}
	case map[string]any:
		item, ok := after.(map[string]any)
		if !ok || !sameSelector(item[identity], value[identity]) {
			return false
		}
		for key, child := range value {
			if !sameEditSelectors(child, item[key], identity) {
				return false
			}
		}
	}

	return true
}

// Compare by persisted identity at every depth, not by browser keys or
// positions. The original path still addresses the draft and its choices.
func (t *tree) editPath(index int, state *FormState) string {
	path := t.entries[index].path
	for parent := t.stateParent(index); parent >= 0; parent = t.stateParent(parent) {
		item := t.entries[parent]
		if item.item == "" {
			continue
		}
		collection := t.entries[item.parent]
		if collection.field.relationship != nil {
			if selector := state.Get(join(item.path, collection.field.ItemIdentity())); selector != nil {
				path = editItem(collection.path, selector) + path[len(item.path):]
			}
		}
	}

	return path
}

// A live schema can reveal another relationship at an already certified
// browser path. Keep its proof separate from the original owner's proof.
func (t *tree) editSingularPath(index int, state *FormState, name string) string {
	return t.editPath(index, state) + ".#" + fingerprint([]string{t.editOwner(index, state), name})
}

// A relationship supplies the rows at a shared path, but a plain repeater
// can independently write those rows to an attribute on the parent.
func (t *tree) editListAttribute(index int, state *FormState) string {
	field := t.entries[index].field
	column := cmp.Or(field.attribute, field.name)

	return t.editPath(index, state) + ".$" + fingerprint([]string{t.editOwner(index, state), column})
}

func (e *entry) storedAttribute() string {
	if e.owner == nil || e.owner.instance == nil {
		return ""
	}
	column := cmp.Or(e.field.attribute, e.field.name)
	for _, attribute := range db.Fields(e.owner.subjectType) {
		if attribute.Column == column {
			return fingerprint(attribute.Value(reflect.ValueOf(e.owner.instance).Elem()).Interface())
		}
	}

	return ""
}

func (t *tree) editOwner(index int, state *FormState) string {
	for parent := t.stateParent(index); parent >= 0; parent = t.stateParent(parent) {
		ancestor := t.entries[parent]
		if ancestor.item != "" {
			collection := t.entries[ancestor.parent]
			if collection.field.relationship != nil {
				selector := state.Get(join(ancestor.path, collection.field.ItemIdentity()))

				return editItem(t.editPath(ancestor.parent, state), selector)
			}
		}
		if settings := settingsOf(ancestor.component); settings != nil && settings.relationship != nil {
			return t.editSingularPath(parent, state, settings.relationship.name)
		}
	}

	return ""
}

func (t *tree) editRelativePath(index int) string {
	path := t.entries[index].path
	for parent := t.stateParent(index); parent >= 0; parent = t.stateParent(parent) {
		ancestor := t.entries[parent]
		if settings := settingsOf(ancestor.component); ancestor.item != "" || settings != nil && settings.relationship != nil {
			return strings.TrimPrefix(path, ancestor.path+".")
		}
	}

	return path
}

func (f *formSettings) captureEdit(ctx *Context, key string, state *FormState, resolved *tree, draft bool) (*editSnapshot, error) {
	snapshot := &editSnapshot{
		editProof: editProof{Fields: map[string]editValue{}, Relationships: map[string][]string{}, Identities: map[string]string{}, Records: map[string]string{}, Parents: map[string]string{}},
		state:     state, tree: resolved, indexes: map[string]int{}, items: map[string]map[string]Item{},
	}
	if !draft {
		request := ctx.Request()
		location := with(memoOf(ctx).surfacePath, key)
		snapshot.Actor = editActor(ctx)
		snapshot.Scope = fingerprint([]any{request.URL.Path, request.URL.Query(), location, snapshot.Actor})
		if f.persistence != nil {
			identity, err := f.persistence.identity(ctx)
			if err != nil {
				return nil, err
			}
			snapshot.Identities[""] = identity
			snapshot.Records[""] = recordFingerprint(ctx.subjectInstance())
		} else {
			identity, err := f.subjectKey.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			if strings.TrimSpace(identity) == "" {
				return nil, errors.New("filament: SubjectKey must not be blank")
			}
			kind := ctx.SubjectType()
			snapshot.Identities[""] = fingerprint([]string{"manual", kind.PkgPath(), kind.String(), identity})
		}
	}
entries:
	for index := range resolved.entries {
		entry := &resolved.entries[index]
		var relationship *relationshipSetting
		if f.persistence == nil {
			// A manual collection is one filled value. Its browser keys cannot
			// identify stored rows, even when a relationship supplies context.
			for parent := resolved.stateParent(index); parent >= 0; parent = resolved.stateParent(parent) {
				if resolved.entries[parent].item != "" {
					continue entries
				}
			}
		} else if entry.field != nil {
			relationship = entry.field.relationship
		} else if settings := settingsOf(entry.component); settings != nil {
			relationship = settings.relationship
		}
		if entry.field == nil && relationship == nil {
			continue
		}
		path := resolved.editPath(index, state)
		if entry.field == nil {
			path = resolved.editSingularPath(index, state, relationship.name)
		} else if entry.field.ItemSchema() != nil && resolved.collectionSource(index) != index {
			if stored := entry.storedAttribute(); stored != "" {
				binding := resolved.editListAttribute(index, state)
				snapshot.indexes[binding] = index
				if !draft {
					snapshot.Fields[binding] = editValue{Stored: stored}
				}
			}

			continue
		}
		snapshot.indexes[path] = index
		if relationship != nil && !draft {
			snapshot.Parents[path] = resolved.editOwner(index, state)
			here := resolved.contextFor(ctx, index, state)
			here.subject = entry.owner
			if err := relationship.capture(here, snapshot, path, resolved.editRelativePath(index)); err != nil {
				return nil, err
			}
		}
		if entry.field == nil {
			continue
		}
		column := cmp.Or(entry.field.attribute, entry.field.name)
		value, _ := getPath(state, entry.path)
		field := editValue{}
		if relationship != nil {
			column = relationship.name
			rows, _ := value.(Items)
			keys := make([]string, len(rows))
			snapshot.items[path] = map[string]Item{}
			for position, item := range rows {
				id := "new:" + item.Key
				if selector := item.Values[entry.field.ItemIdentity()]; selector != nil {
					id = editItem(path, selector)
				}
				keys[position] = id
				snapshot.items[path][id] = item
			}
			value = keys
			if draft {
				snapshot.Relationships[path] = keys
			}
		} else if association := associationOf(entry.field.Field); association != nil {
			column = "association:" + association.Name
			if !draft && f.persistence != nil && entry.owner != nil && entry.owner.instance != nil {
				key, err := association.editKey(entry.owner, resolved.editRelativePath(index))
				if err != nil {
					return nil, err
				}
				field.Stored, _ = state.loaded[key].(string)
			}
		} else if f.persistence == nil && entry.itemSchema() != nil {
			value = manualEditValue(value)
		} else if !draft {
			field.Stored = entry.storedAttribute()
		}
		definition := []string{fmt.Sprintf("%T", entry.component), column}
		if entry.owner != nil {
			kind := entry.owner.subjectType
			definition = append(definition, kind.PkgPath(), kind.Name())
			for parent := resolved.stateParent(index); parent >= 0; parent = resolved.stateParent(parent) {
				ancestor := resolved.entries[parent]
				if ancestor.field != nil && ancestor.field.relationship != nil {
					definition = append(definition, ancestor.field.relationship.name, resolved.editPath(parent, state))
				} else if settings := settingsOf(ancestor.component); settings != nil && settings.relationship != nil {
					definition = append(definition, settings.relationship.name, resolved.editPath(parent, state))
				}
			}
		}
		field.Definition = fingerprint(definition)
		field.Filled = fingerprint(value)
		if previous, shared := snapshot.Fields[path]; shared && previous.Definition != field.Definition {
			// Even a non-submitted field can supply the shared browser value.
			// One choice cannot resolve changes to independent bindings.
			field.Multiple = true
			field.Definition = fingerprint([]string{previous.Definition, field.Definition})
			field.Stored = fingerprint([]string{previous.Stored, field.Stored})
		}
		snapshot.Fields[path] = field
	}

	return snapshot, nil
}

func (f *formSettings) editBaseline(ctx *Context, key string, state *FormState, resolved *tree, visible map[string]any, original *editProof, savedPaths []string) (string, *realtimeSubscription, error) {
	if !f.protectAgainstConflicts || ctx.subjectInstance() == nil {
		return "", nil, nil
	}
	snapshot, err := f.captureEdit(ctx, key, state, resolved, false)
	if err != nil {
		return "", nil, err
	}
	if original != nil && (f.persistence == nil || savedPaths != nil) && snapshot.Identities[""] != original.Identities[""] {
		return "", nil, errors.New("filament: the reloaded subject does not match the saved subject")
	}
	if f.persistence == nil {
		for path, index := range snapshot.indexes {
			if resolved.entries[index].itemSchema() != nil {
				snapshot.rememberManualList(path, resolved, visible)
			}
		}
	}
	if savedPaths != nil {
		saved := map[string]bool{}
		for _, path := range savedPaths {
			saved[path] = true
			// Creating or deleting a has-one changes its membership proof,
			// which lives beside its fields rather than under any of them.
			if index, known := snapshot.indexes[path]; known && f.persistence != nil {
				for owner := resolved.editOwner(index, state); owner != ""; owner = snapshot.Parents[owner] {
					if !slices.Equal(original.Relationships[owner], snapshot.Relationships[owner]) {
						saved[owner] = true
					}
				}
			}
		}
		original.replace(&snapshot.editProof, saved)

		baseline, err := crypt.Encrypt(ctx, *original)

		return baseline, nil, err
	}
	updates, err := subscription(ctx, key, "form", f.realtime, f.subjectKey, nil)
	if err != nil {
		return "", nil, err
	}
	baseline, err := crypt.Encrypt(ctx, snapshot.editProof)

	return baseline, updates, err
}

func extendProof[T any](original, revealed map[string]T) {
	for path, value := range revealed {
		if _, known := original[path]; !known {
			original[path] = value
		}
	}
}

func (p *editProof) extend(extra *editSnapshot) {
	extendProof(p.Fields, extra.Fields)
	extendProof(p.Identities, extra.Identities)
	extendProof(p.Records, extra.Records)
	extendProof(p.Parents, extra.Parents)
	extendProof(p.Relationships, extra.Relationships)
}

// Known drivers select the candidate schema. Only the server can supply
// newly revealed attributes, relationship membership and generation values.
func (f *formSettings) revealedEdit(ctx *Context, key string, local *editSnapshot, known editProof) (*editSnapshot, error) {
	for path, index := range local.indexes {
		entry := &local.tree.entries[index]
		if entry.owner == nil || entry.owner.instance == nil {
			continue
		}
		if entry.field == nil || entry.field.relationship != nil {
			if _, exists := known.Relationships[path]; exists {
				continue
			}
		} else if _, exists := known.Fields[path]; exists {
			continue
		}
		here := *ctx
		state := NewFormState(nil)
		state.loaded, _ = ctx.Value(editFillKey{}).(map[relatedKey]any)
		if state.loaded == nil {
			state.loaded = map[relatedKey]any{}
			here.Context = context.WithValue(ctx.Context, editFillKey{}, state.loaded)
		}
		tree, err := f.fillMissing(&here, key, state, false, nil, func(field *formField, path string) (any, bool, error) {
			if field.ItemSchema() != nil {
				return nil, false, nil
			}
			// A server fill uses positional keys; the draft may have reordered
			// the rows or replaced those keys between live requests.
			var canonical, prefix string
			for segment := range strings.SplitSeq(path, ".") {
				prefix = join(prefix, segment)
				if local.items[canonical] != nil {
					canonical = editItem(canonical, state.Get(join(prefix, "_record")))
				} else {
					canonical = join(canonical, segment)
				}
			}
			position, found := local.indexes[canonical]
			if !found {
				return nil, false, nil
			}
			if _, driver := known.Fields[canonical]; !driver {
				if submitted, fixed := field.submitted.Value(); !fixed || submitted {
					return nil, false, nil
				}
			}
			value, present := getPath(local.state, local.tree.entries[position].path)

			return value, present, nil
		}, nil)
		if err != nil {
			return nil, err
		}

		return f.captureEdit(&here, key, state, tree, false)
	}

	return nil, nil
}

func (f *formSettings) extendEdit(ctx *Context, key string, state *FormState, original editProof) (string, error) {
	resolved, err := f.tree(ctx, key, state)
	if err != nil {
		return "", err
	}
	local, err := f.captureEdit(ctx, key, state, resolved, true)
	if err != nil {
		return "", err
	}
	extra, err := f.revealedEdit(ctx, key, local, original)
	if err != nil || extra == nil || original.Scope != extra.Scope || original.Identities[""] != extra.Identities[""] {
		return "", err
	}
	// A removed parent hides the entire relationship, even its unfiltered deletion set.
	for path, value := range extra.Records {
		if _, known := original.Records[path]; known {
			continue
		}
		if index, shown := local.indexes[path]; shown && local.tree.entries[index].field == nil {
			continue
		}
		parent := extra.Parents[path]
		items := local.items[parent]
		// Keep verified empty sets so a later insert still changes the subtree.
		if path == parent+".*" && (items != nil || value == fingerprint(map[string]string{})) {
			continue
		}
		if _, shown := items[path]; !shown {
			return "", nil
		}
	}
	original.extend(extra)

	return crypt.Encrypt(ctx, original)
}

func (s *editSnapshot) source(path string) *editSnapshot {
	if _, present := s.indexes[path]; !present && s.revealed != nil {
		return s.revealed
	}

	return s
}

type editRefusal struct{ error }

func (e editRefusal) Unwrap() error { return e.error }

func (e editRefusal) Header() http.Header {
	header := http.Header{}
	if source, ok := errors.AsType[interface {
		error
		Header() http.Header
	}](e.error); ok && source.Header() != nil {
		header = source.Header().Clone()
	}
	header.Set("X-Filament-Edit-Refusal", "operation")

	return header
}

func openEdit(ctx *Context, baseline string, submitting bool) (*editProof, *editConflict) {
	original, err := crypt.Decrypt[editProof](ctx, baseline)
	if err != nil || original.Parents == nil {
		if submitting {
			return nil, editFailure("reload")
		}

		return nil, nil
	}
	// Never run draft hooks for a different user or tenant, even on a shared record.
	if original.Actor != editActor(ctx) {
		return nil, editFailure("unavailable")
	}

	return &original, nil
}

func (f *formSettings) refreshEditSubject(ctx *Context, key string) error {
	memo := memoOf(ctx)
	memo.forget()
	delete(memo.subjects, key)
	bound, err := f.bound(ctx, key)
	if err != nil {
		return err
	}
	ctx.subject = bound.subject

	return nil
}

func (f *formSettings) save(ctx *Context, key string, draft *FormState, original *editProof, request *methodRequest, surface *surfaceCall, response *methodResponse, only *submissionScope) error {
	values := NewFormState(nil)
	if original == nil {
		if f.protectAgainstConflicts && ctx.subjectInstance() != nil {
			response.Conflict = editFailure("reload")

			return nil
		}
		var err error
		response.submissionErrors, err = f.handleSubmit(ctx, key, draft, values, request, surface, response, only)

		return err
	}

	comparison := func(session context.Context) *Context {
		here := *ctx
		edit := &editTransaction{
			original:        *original,
			scope:           only,
			related:         map[relatedKey]any{},
			preserved:       map[string]bool{},
			adopted:         map[string]bool{},
			changedChildren: map[string]string{},
			blockedLists:    map[string]bool{},
		}
		here.Context = context.WithValue(session, editLockKey{}, edit)

		return &here
	}
	if f.persistence == nil {
		candidate, err := f.reconcileEdit(comparison(ctx.Context), key, draft, request, response)
		if err != nil || response.Conflict != nil {
			return err
		}
		response.submissionErrors, err = f.handleSubmit(ctx, key, candidate, values, request, surface, response, only)
		if err != nil || response.Conflict == nil {
			return err
		}

		// A rejected conditional write invalidates the entire comparison,
		// including any remote changes adopted into the first candidate.
		if err := f.refreshEditSubject(ctx, key); err != nil {
			return err
		}
		_, err = f.reconcileEdit(comparison(ctx.Context), key, draft, request, response)
		if response.Conflict == nil {
			response.Conflict = editFailure("")
		}

		return err
	}

	// The locked comparison must not reuse earlier rows.
	loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any)
	clear(loaded)
	var afterSave func(*Context) error
	err := db.Transaction(ctx, func(transaction context.Context) error {
		here := comparison(transaction)
		if err := f.persistence.lock(here); err != nil {
			return err
		}
		candidate, err := f.reconcileEdit(here, key, draft, request, response)
		if err != nil || response.Conflict != nil {
			return err
		}
		response.submissionErrors, err = f.handleSubmit(here, key, candidate, values, request, nil, response, only)
		afterSave = editing(here).afterSave

		return err
	})
	if err != nil || response.Conflict != nil || response.submissionErrors != nil || response.Outcome != "" {
		return err
	}
	request.saved = true
	if afterSave != nil {
		request.applied = surface != nil && surface.applying
		return afterSave(ctx)
	}
	if surface != nil && surface.applying {
		result, err := surface.modal.apply(surface.owner, values, nil)
		if err != nil {
			return err
		}
		if _, interrupted := result.(actionOutcome); interrupted {
			return errors.New("filament: handoff interrupted after saving")
		}
		request.applied = true
		response.setResult(result, request.Method)
	}

	return nil
}

func (f *formSettings) freshEdit(ctx *Context, key string) (*editSnapshot, error) {
	current, err := f.filled(ctx, key)
	if err != nil {
		return nil, err
	}
	resolved, err := f.tree(ctx, key, current)
	if err != nil {
		return nil, err
	}

	return f.captureEdit(ctx, key, current, resolved, false)
}

func editSource(merged *FormState) fieldSource {
	return func(field *formField, path string) (any, bool, error) {
		value, found := getPath(merged, path)
		if found && field.ItemSchema() != nil {
			value = field.itemSkeleton(value)
		}

		return value, found, nil
	}
}

// A projected state can drop a supplied field until its driver is restored.
// Rebuild from the original input, replacing only whole adopted paths.
func (f *formSettings) restoreManualInput(ctx *Context, key string, request *methodRequest, fresh *FormState, restored map[string]bool) (*FormState, error) {
	input, fill := f.submittedSource(ctx, request.State, true), editSource(fresh)

	return f.restoreState(ctx, key, true, func(field *formField, path string) (any, bool, error) {
		if insidePaths(path, restored) {
			return fill(field, path)
		}

		return input(field, path)
	})
}

// A write can send a delta before a refresh, or instead of a successful
// submission. Restore omitted values before and after handlers so a
// projected default never becomes an explicit browser edit.
func (f *formSettings) restoreManualDraft(ctx *Context, key string, state *FormState, resolved *tree, original *editProof, request *methodRequest, afterWrite bool) (*FormState, *tree, error) {
	var fresh *editSnapshot
	restored := map[string]bool{}
	// Each restored driver can reveal more fields. Fill once and only ever
	// restore each original path once, even if the schema changes again.
	for {
		visible, err := flat(ctx, resolved, state)
		if err != nil {
			return nil, nil, err
		}
		missing := map[string]bool{}
		for path := range original.Fields {
			if _, shown := visible[path]; !shown || restored[path] {
				continue
			}
			if _, sent := request.State[path]; !sent {
				missing[path] = true

				continue
			}
			list, collection := original.ManualLists[path]
			if !collection || !list.missingChild(path, resolved, visible, request.State) {
				continue
			}
			projected := map[string]any{}
			for name, value := range visible {
				if _, supplied := request.State[name]; supplied && (name == path || strings.HasPrefix(name, path+".")) {
					projected[name] = value
				}
			}
			if manualListFingerprint(path, request.State) != list.Visible || fingerprint(projected) != list.Visible {
				return nil, nil, errEditStructure
			}
			missing[path] = true
		}
		if len(missing) == 0 {
			return state, resolved, nil
		}
		if slices.ContainsFunc(request.Updated, func(path string) bool { return insidePaths(path, missing) }) {
			return nil, nil, errEditStructure
		}
		if fresh == nil {
			if afterWrite && ctx.subject.revision == 0 {
				if err := f.refreshEditSubject(ctx, key); err != nil {
					return nil, nil, err
				}
				if ctx.subjectInstance() == nil {
					return nil, nil, errEditStructure
				}
			}
			fresh, err = f.freshEdit(ctx, key)
			if err != nil {
				return nil, nil, err
			}
			if original.Scope != fresh.Scope || original.Identities[""] != fresh.Identities[""] {
				return nil, nil, errEditStructure
			}
		}
		local, err := f.captureEdit(ctx, key, state, resolved, true)
		if err != nil {
			return nil, nil, err
		}
		for path := range missing {
			before, now := original.Fields[path], fresh.Fields[path]
			_, collection := original.ManualLists[path]
			if before.Multiple || before.Definition != now.Definition || before.Definition != local.Fields[path].Definition ||
				len(resolved.fieldsAt(path)) != 1 || len(fresh.tree.fieldsAt(path)) != 1 || collection && before != now {
				return nil, nil, errEditStructure
			}
			restored[path] = true
		}
		state, err = f.restoreManualInput(ctx, key, request, fresh.state, restored)
		if err != nil {
			return nil, nil, err
		}
		resolved, err = f.browserTree(ctx, key, state, request.State)
		if err != nil {
			return nil, nil, err
		}
	}
}

func (f *formSettings) refreshEdit(ctx *Context, key string, draft *FormState, resolved *tree, original *editProof, request *methodRequest) (response methodResponse, ok bool, err error) {
	var only map[string]bool
	if paths := request.Arguments["only"]; paths != nil {
		list, valid := paths.([]any)
		if !valid {
			return response, true, wire.InvalidArguments("only", localization.Get(ctx, "filament-forms::validation.form.state_paths"))
		}
		only = make(map[string]bool, len(list))
		for _, value := range list {
			path, valid := value.(string)
			if !valid || strings.TrimSpace(path) == "" {
				return response, true, wire.InvalidArguments("only", localization.Get(ctx, "filament-forms::validation.form.state_paths"))
			}
			only[path] = true
		}
	}
	fresh, err := f.freshEdit(ctx, key)
	if err != nil {
		return response, true, err
	}
	if original.Scope != fresh.Scope || original.Identities[""] != fresh.Identities[""] {
		return response, false, nil
	}
	local, err := f.captureEdit(ctx, key, draft, resolved, true)
	if err != nil {
		return response, true, err
	}
	// A lossy fill can hide a storage change. Even when adopting a whole
	// relationship, keep that change detectable by the next save.
	for path, now := range fresh.Fields {
		if before, known := original.Fields[path]; known && before.Definition == now.Definition && before.Filled == now.Filled {
			now.Stored = before.Stored
			fresh.Fields[path] = now
		}
	}
	var projected map[string]any
	if len(original.ManualLists) > 0 {
		projected, err = flat(ctx, resolved, draft)
		if err != nil {
			return response, true, err
		}
	}
	merged, adopted, replaced := fresh.refresh(original, local, only, request, projected)
	var state *FormState
	// An omitted manual value may have been hidden on the last render. Its
	// projected default isn't a draft. An explicit null is still an edit.
	if f.persistence == nil {
		extendProof(adopted, replaced)
		for path := range fresh.Fields {
			if _, sent := request.State[path]; !sent && !slices.Contains(request.Updated, path) {
				adopted[path] = true
			}
		}
		state, err = f.restoreManualInput(ctx, key, request, fresh.state, adopted)
	} else {
		state, err = f.restoreState(ctx, key, false, editSource(merged))
	}
	if err != nil {
		return response, true, err
	}
	current, err := f.browserTree(ctx, key, state, request.State)
	if err != nil {
		return response, true, err
	}
	if response.State, err = flat(ctx, current, state); err != nil {
		return response, true, err
	}
	for path, proof := range original.ManualLists {
		if !replaced[path] && proof.missingChild(path, current, response.State, request.State) {
			return response, true, errEditStructure
		}
	}
	// A refreshed driver may reveal a field. Certify only its actual fill,
	// never another row, an unseen relationship or a browser-supplied value.
	shown, err := f.captureEdit(ctx, key, state, current, true)
	if err != nil {
		return response, true, err
	}
	displayed := map[string]bool{}
	for path, field := range shown.Fields {
		index := shown.indexes[path]
		entry := &current.entries[index]
		if _, visible := response.State[entry.path]; !visible {
			continue
		}
		for parent, found := path, true; found; parent, _, found = strings.CutLast(parent, ".") {
			if replaced[parent] {
				displayed[parent] = true

				break
			}
		}
		_, sent := request.State[entry.path]
		if !adopted[path] && !replaced[path] && (sent || slices.Contains(request.Updated, entry.path)) {
			continue
		}
		now := fresh.Fields[path]
		if shown.items[path] == nil && !field.Multiple && field.Definition == now.Definition && field.Filled == now.Filled && fresh.sameOwners(original, current.editOwner(index, state)) {
			original.Fields[path] = now
			if f.persistence == nil && entry.itemSchema() != nil {
				original.rememberManualList(path, current, response.State)
			}
		}
	}
	if len(displayed) > 0 {
		original.replace(&fresh.editProof, displayed)
	}
	if response.Schema, err = f.renderSchema(ctx, current, state, &response); err != nil {
		return response, true, err
	}
	if response.Surfaces, err = f.surfaces.render(at(ctx, where{tree: current}, state)); err != nil {
		return response, true, err
	}
	response.EditBaseline, err = crypt.Encrypt(ctx, *original)

	return response, true, err
}

// Only advance comparisons for values the editor adopts. Pending hooks still
// own their inputs, even when those values match the previous fill again.
func (s *editSnapshot) refresh(original *editProof, local *editSnapshot, only map[string]bool, request *methodRequest, projected map[string]any) (*FormState, map[string]bool, map[string]bool) {
	dirty := map[string]bool{}
	for _, path := range request.Updated {
		dirty[path] = true
	}
	// Laravel's ConvertEmptyStrings middleware turns an untouched blank
	// input into null. Clearing a previously nonempty value is still an edit.
	empty, null := fingerprint(""), fingerprint(nil)
	for path, mine := range local.Fields {
		before := original.Fields[path]
		unchanged := mine.Filled == before.Filled || before.Filled == empty && mine.Filled == null
		if proof, manual := original.ManualLists[path]; manual {
			// An earlier action can reveal more of the same saved list. Don't
			// rely on its full hash if projection discarded any submitted edits.
			submitted := manualListFingerprint(path, request.State)
			unchanged = submitted == proof.Visible || mine.Filled == before.Filled && submitted == manualListFingerprint(path, projected)
		}
		if mine.Multiple || s.Fields[path].Multiple || !unchanged || mine.Definition != before.Definition {
			dirty[local.tree.entries[local.indexes[path]].path] = true
		}
	}
	dirtyParents := map[string]bool{}
	for path := range dirty {
		for strings.Contains(path, ".") {
			path = path[:strings.LastIndexByte(path, '.')]
			dirtyParents[path] = true
		}
	}

	// Two independent singular relationships can share a browser path. In
	// that case only individual fields with unchanged owners can be adopted.
	bindings := map[string]string{}
	for _, proof := range []*editProof{original, &s.editProof} {
		for binding := range proof.Relationships {
			path, _, _ := strings.Cut(binding, ".#")
			if previous, known := bindings[path]; known && previous != binding {
				bindings[path] = ""
			} else {
				bindings[path] = binding
			}
		}
	}

	adopted, replaced := map[string]bool{}, map[string]bool{}
	merged := copyState(local.state)
fields:
	for index := range local.tree.entries {
		entry := &local.tree.entries[index]
		if entry.path == "" || dirty[entry.path] || only != nil && !insidePaths(entry.path, only) {
			continue
		}
		// A list without record identities is a single value. A mapped row
		// can move without losing its own comparison or adopting other rows.
		for parent := local.tree.stateParent(index); parent >= 0; parent = local.tree.stateParent(parent) {
			ancestor := &local.tree.entries[parent]
			if ancestor.itemSchema() != nil && ancestor.field.relationship == nil {
				continue fields
			}
		}
		if entry.item != "" {
			collection := local.tree.editPath(entry.parent, local.state)
			selector := local.state.Get(join(entry.path, local.tree.entries[entry.parent].field.ItemIdentity()))
			path := editItem(collection, selector)
			item, found := s.items[collection][path]
			if !found || selector == nil || dirtyParents[entry.path] || insidePaths(path, replaced) || !s.sameOwners(original, path) {
				continue
			}
			values := item.Clone(entry.item).Values
			s.refreshKeys(original, local, path, values)
			merged.Set(entry.path, values)
			replaced[path] = true

			continue
		}
		settings := settingsOf(entry.component)
		if entry.field == nil && (settings == nil || settings.relationship == nil) {
			continue
		}
		path := local.tree.editPath(index, local.state)
		if insidePaths(path, replaced) {
			continue
		}
		binding := path
		if entry.field == nil {
			binding = local.tree.editSingularPath(index, local.state, settings.relationship.name)
			if _, known := original.Relationships[binding]; !known || bindings[path] != binding {
				continue
			}
		} else if now := s.Fields[path]; now.Definition == "" || local.Fields[path].Definition != now.Definition {
			continue
		}
		current, present := s.indexes[binding]
		if !present || local.indexes[binding] != index || !s.sameOwners(original, s.tree.editOwner(current, s.state)) {
			continue
		}
		value := s.state.Get(s.tree.entries[current].path)
		if entry.field == nil || entry.itemSchema() != nil {
			if dirtyParents[entry.path] {
				continue
			}
			// Even an unchanged list of keys can contain newer records. A later
			// deletion must compare against the whole subtree just adopted.
			s.refreshKeys(original, local, path, value)
			replaced[path] = true
		} else {
			adopted[path] = true
		}
		merged.Set(entry.path, value)
	}

	return merged, adopted, replaced
}

func (s *editSnapshot) sameOwners(original *editProof, owner string) bool {
	for ; owner != ""; owner = s.Parents[owner] {
		if original.Identities[owner] != s.Identities[owner] || original.Parents[owner] != s.Parents[owner] {
			return false
		}
	}

	return true
}

// A fresh fill numbers rows by position. Preserve the browser's keys instead,
// including in nested collections, so a move never transfers UI state.
func (s *editSnapshot) refreshKeys(original *editProof, local *editSnapshot, path string, value any) {
	switch value := value.(type) {
	case map[string]any:
		for name, child := range value {
			s.refreshKeys(original, local, join(path, name), child)
		}
	case Items:
		if s.items[path] == nil {
			return
		}
		identity := s.tree.entries[s.indexes[path]].field.ItemIdentity()
		taken := map[string]bool{}
		for _, item := range local.items[path] {
			taken[item.Key] = true
		}
		for index := range value {
			item := &value[index]
			row := editItem(path, item.Values[identity])
			if previous, exists := local.items[path][row]; exists && s.sameOwners(original, row) {
				item.Key = previous.Key
			} else {
				item.Key = newItemKey(func(key string) bool { return taken[key] })
				taken[item.Key] = true
			}
			s.refreshKeys(original, local, row, item.Values)
		}
	}
}

func (p *editProof) replace(fresh *editProof, replaced map[string]bool) {
	replaceProof(p.Fields, fresh.Fields, replaced)
	replaceProof(p.Identities, fresh.Identities, replaced)
	replaceProof(p.Records, fresh.Records, replaced)
	replaceProof(p.Parents, fresh.Parents, replaced)
	replaceProof(p.Relationships, fresh.Relationships, replaced)
	if fresh.ManualLists != nil {
		if p.ManualLists == nil {
			p.ManualLists = map[string]manualListProof{}
		}
		replaceProof(p.ManualLists, fresh.ManualLists, replaced)
	}
}

func replaceProof[T any](original, fresh map[string]T, replaced map[string]bool) {
	for path := range original {
		if insidePaths(path, replaced) {
			delete(original, path)
		}
	}
	for path, value := range fresh {
		if insidePaths(path, replaced) {
			original[path] = value
		}
	}
}

func (f *formSettings) reconcileEdit(ctx *Context, key string, draft *FormState, request *methodRequest, response *methodResponse) (*FormState, error) {
	original := editing(ctx).original
	fresh, err := f.freshEdit(ctx, key)
	if err != nil {
		return nil, err
	}
	if original.Scope != fresh.Scope || original.Identities[""] != fresh.Identities[""] {
		response.Conflict = editFailure("reload")

		return nil, nil
	}
	merged := copyState(draft)
	localTree, err := f.tree(ctx, key, merged)
	if err != nil {
		return nil, err
	}
	if scope := editing(ctx).scope; scope != nil {
		if err := localTree.checkScope(ctx, localTree.indexOf(scope.component), true); err != nil {
			return nil, err
		}
	}
	local, err := f.captureEdit(ctx, key, merged, localTree, true)
	if err != nil {
		return nil, err
	}
	if f.persistence == nil {
		for path := range local.Fields {
			if !editing(ctx).includes(localTree, localTree.entries[local.indexes[path]].path) {
				continue
			}
			if original.Fields[path].Definition == "" || fresh.Fields[path].Definition == "" {
				return nil, errEditStructure
			}
		}
	} else {
		fresh.revealed, err = f.revealedEdit(ctx, key, local, fresh.editProof)
		if err != nil {
			return nil, err
		}
		if fresh.revealed != nil {
			fresh.extend(fresh.revealed)
			extendProof(fresh.items, fresh.revealed.items)
			fresh.unverified = append(fresh.unverified, fresh.revealed.unverified...)
		}
	}
	response.Conflict, err = fresh.reconcile(ctx, original, local, request)
	if err != nil || response.Conflict != nil {
		return nil, err
	}
	candidate := merged
	if !merged.sameValues(draft) {
		candidate, err = f.restoreState(ctx, key, false, editSource(merged))
		if err != nil {
			return nil, err
		}
		// Accepting a saved driver may change the mapping. Compare the actual
		// candidate, including every descendant of a remotely added item.
		resolved, err := f.tree(ctx, key, candidate)
		if err != nil {
			return nil, err
		}
		final, err := f.captureEdit(ctx, key, candidate, resolved, true)
		if err != nil {
			return nil, err
		}
		for path, index := range final.indexes {
			entry := final.tree.entries[index]
			if _, seen := local.indexes[path]; !seen && entry.field == nil {
				// A remotely adopted driver can reveal a singular relationship.
				// Its condition must not delete an unseen child.
				editing(ctx).changedChildren[path] = entry.path
			}
		}
		for path, field := range final.Fields {
			if !editing(ctx).includes(final.tree, final.tree.entries[final.indexes[path]].path) {
				continue
			}
			if previous, known := local.Fields[path]; known {
				if previous.Definition != field.Definition {
					return nil, errEditStructure
				}

				continue
			}
			entry := final.tree.entries[final.indexes[path]]
			if f.persistence != nil && (entry.owner == nil || entry.owner.instance == nil) {
				continue
			}
			if current := fresh.Fields[path]; field.Definition != current.Definition || field.Filled != current.Filled {
				return nil, errEditStructure
			}
			if final.items[path] == nil {
				editing(ctx).preserved[entry.path] = true
			}
		}
		local = final
	}
	response.Conflict, err = fresh.compare(ctx, original, local, request, false)

	return candidate, err
}

// A path may be shared by components in different branches. Compare it if
// any of those fields belongs to the component being saved.
func (e *editTransaction) includes(resolved *tree, path string) bool {
	if e.scope == nil {
		return true
	}
	owner := resolved.indexOf(e.scope.component)

	return slices.ContainsFunc(resolved.fieldsAt(path), func(index int) bool {
		return resolved.inComponent(index, owner)
	})
}

func (s *editSnapshot) reconcile(ctx *Context, original editProof, local *editSnapshot, request *methodRequest) (*editConflict, error) {
	edit := editing(ctx)
	// A rule may read unrelated draft rows. Only merge relationships owned
	// by the selected component, and verify the owners of its fields.
	var relationships map[string]bool
	if edit.scope != nil {
		relationships = map[string]bool{}
		owner := local.tree.indexOf(edit.scope.component)
		for _, index := range local.tree.fields() {
			if !local.tree.inComponent(index, owner) {
				continue
			}
			if local.tree.entries[index].field.relationship != nil {
				relationships[local.tree.editPath(index, local.state)] = true
			}
			for binding := local.tree.editOwner(index, local.state); binding != ""; binding = s.Parents[binding] {
				relationships[binding] = true
			}
		}
	}
	for path, identity := range s.Identities {
		if relationships != nil && path != "" && !relationships[path] && (s.items[s.Parents[path]] == nil || !relationships[s.Parents[path]]) {
			continue
		}
		if before, exists := original.Identities[path]; exists && before != identity {
			return editFailure("structure"), nil
		}
	}
	if !s.mergeRelationships(original, local, request, edit, relationships) {
		return editFailure("structure"), nil
	}
	// A later field may decide whether an earlier field participates. Adopt
	// every remote-only change before evaluating any submission condition.
	for path, mine := range local.Fields {
		before, existed := original.Fields[path]
		now, present := s.Fields[path]
		if local.items[path] != nil || !edit.includes(local.tree, local.tree.entries[local.indexes[path]].path) {
			continue
		}
		if (mine.Multiple || before.Multiple || now.Multiple) && (before != now || existed && mine.Definition != before.Definition) {
			return editFailure("structure"), nil
		}
		if !existed || !present {
			entry := local.tree.entries[local.indexes[path]]
			if entry.owner == nil || entry.owner.instance == nil {
				continue
			}
			owner := local.tree.editOwner(local.indexes[path], local.state)
			if original.Records[owner] != s.Records[owner] {
				if mine.Filled != now.Filled {
					return editFailure("structure"), nil
				}
				edit.preserved[entry.path] = true
			}

			continue
		}
		if before == now || mine.Definition != before.Definition || now.Definition != before.Definition {
			continue
		}
		target := local.tree.entries[local.indexes[path]].path
		if keepSavedField(before.Filled, mine.Filled, now.Filled, request.Resolutions[target] != nil) {
			edit.preserved[target] = true
			source := s.source(path)
			local.state.Set(target, source.state.Get(source.tree.entries[source.indexes[path]].path))
		}
	}
	local.tree.forget()

	return s.compare(ctx, original, local, request, true)
}

// When the saved value changed, an unchanged or converging draft needs no choice.
func keepSavedField[T comparable](original, draft, saved T, hasResolution bool) bool {
	return !hasResolution && draft == original || draft == saved
}

// Verify saved choices first: a driver later in the schema can make an
// earlier divergence newly relevant, or change the candidate field itself.
func (s *editSnapshot) compare(ctx *Context, original editProof, local *editSnapshot, request *methodRequest, applyingSaved bool) (*editConflict, error) {
	edit := editing(ctx)
	conflict := editFailure("")
	for _, index := range local.tree.fields() {
		entry := &local.tree.entries[index]
		path := local.tree.editPath(index, local.state)
		before, existed := original.Fields[path]
		if !existed || local.items[path] != nil || local.indexes[path] != index || edit.preserved[entry.path] || !edit.includes(local.tree, entry.path) {
			continue
		}
		mine := local.Fields[path]
		now, present := s.Fields[path]
		resolution, _ := request.Resolutions[entry.path].(map[string]any)
		if applyingSaved && resolution["choice"] != "saved" {
			continue
		}
		if !present || resolution == nil && before == now && mine.Definition == before.Definition {
			continue
		}
		if !applyingSaved {
			var submitted bool
			for _, sibling := range local.tree.fieldsAt(entry.path) {
				if edit.scope != nil && !local.tree.inComponent(sibling, local.tree.indexOf(edit.scope.component)) {
					continue
				}
				// As in handleSubmit, a field cannot opt back into an excluded subtree.
				for _, position := range slices.Backward(append([]int{sibling}, local.tree.ancestors(sibling)...)) {
					field := local.tree.entries[position].field
					if field == nil {
						continue
					}
					here := local.tree.contextFor(ctx, position, local.state)
					var err error
					submitted, err = field.submitted.resolve(here, local.state)
					if err != nil {
						return nil, err
					}
					if !submitted {
						break
					}
				}

				if submitted {
					break
				}
			}
			if !submitted {
				continue
			}
		}
		if mine.Definition != before.Definition || now.Definition != before.Definition {
			return editFailure("structure"), nil
		}
		source := s.source(path)
		current := source.tree.entries[source.indexes[path]]
		value := source.state.Get(current.path)
		if mine.Filled == now.Filled {
			edit.preserved[entry.path] = true
			local.state.Set(entry.path, value)

			continue
		}
		if entry.itemSchema() != nil {
			return editFailure("structure"), nil
		}
		show := true
		for _, side := range []*editSnapshot{local, source} {
			for _, position := range side.tree.fieldsAt(side.tree.entries[side.indexes[path]].path) {
				hidden, disabled, _, err := side.tree.hiddenDisabled(ctx, position, side.state)
				if err != nil {
					return nil, err
				}
				if hidden || disabled {
					return editFailure("structure"), nil
				}
				field, ok := side.tree.entries[position].component.(interface{ ShowsConflictValues(*Context) (bool, error) })
				if !ok {
					show = false

					continue
				}
				visible, err := field.ShowsConflictValues(side.tree.contextFor(ctx, position, side.state))
				if err != nil {
					return nil, err
				}
				show = show && visible
			}
		}
		encrypter, err := crypt.From(ctx)
		if err != nil {
			return nil, err
		}
		mac := hmac.New(sha256.New, encrypter.Keys()[0])
		mac.Write([]byte(fingerprint([]any{original.Scope, original.Identities[""], path, before, mine.Filled, now, show})))
		token := base64.RawURLEncoding.EncodeToString(mac.Sum(nil))
		if resolution["token"] == token {
			if applyingSaved {
				edit.preserved[entry.path] = true
				local.state.Set(entry.path, value)

				continue
			}
			if resolution["choice"] == "draft" {
				continue
			}
		}
		if applyingSaved {
			continue
		}
		comparison := map[string]any{"path": entry.path, "token": token}
		if show {
			comparison["draft"], comparison["saved"] = local.state.Get(entry.path), value
		}
		conflict.Fields = append(conflict.Fields, comparison)
	}
	if len(conflict.Fields) > 0 {
		return conflict, nil
	}

	return nil, nil
}

func (s *editSnapshot) mergeRelationships(original editProof, local *editSnapshot, request *methodRequest, edit *editTransaction, relationships map[string]bool) bool {
	for path, now := range s.Relationships {
		if relationships != nil && !relationships[path] {
			continue
		}
		before, existed := original.Relationships[path]
		mine, collection := local.Relationships[path]
		if !collection {
			// A removed row hides its nested lists. Its own removal checks the
			// entire subtree, even when those lists would not be submitted.
			if s.items[path] != nil {
				continue
			}
			if existed && !slices.Equal(before, now) {
				return false
			}
			if index, present := local.indexes[path]; present && s.Records[path] != "" && s.subtreeChanged(path, original) {
				edit.changedChildren[path] = local.tree.entries[index].path
			}

			continue
		}
		target := local.tree.entries[local.indexes[path]].path
		if !slices.Equal(before, now) || s.subtreeChanged(path, original) {
			edit.changedChildren[path] = target
		}
		if _, sent := request.State[target]; !sent {
			continue
		}
		// A merged driver or saved choice can still change whether this list
		// participates. Reject destructive edits only on the final submission.
		if !existed && len(now) > 0 && !slices.Equal(mine, now) {
			edit.blockedLists[path] = true

			continue
		}
		for _, removed := range before {
			if _, retained := local.items[path][removed]; !retained && s.Records[removed] != "" && s.subtreeChanged(removed, original) {
				edit.blockedLists[path] = true

				break
			}
		}
		if slices.Equal(before, now) || slices.Equal(mine, now) {
			continue
		}
		if !slices.Equal(mine, before) {
			edit.blockedLists[path] = true

			continue
		}
		for _, removed := range before {
			if _, retained := s.items[path][removed]; !retained && local.changedBelow(removed, original) {
				return false
			}
		}
		rows := make(Items, 0, len(now))
		keys, _ := local.state.Get(target).(Items)
		// An inner list may already have merged a remote addition.
		for _, item := range keys {
			id := editItem(path, item.Values[local.tree.entries[local.indexes[path]].field.ItemIdentity()])
			local.items[path][id] = item
		}
		for _, id := range now {
			item, retained := local.items[path][id]
			if !retained {
				added, exists := s.items[path][id]
				if !exists {
					return false
				}
				item = added.Clone(keys.NewKey())
				edit.adopted[editItem(target, item.Values["_record"])] = true
				keys = append(keys, item)
			}
			rows = append(rows, item)
		}
		local.state.Set(target, rows)
	}

	return true
}

func (s *editSnapshot) changedBelow(path string, original editProof) bool {
	for key, field := range s.Fields {
		if strings.HasPrefix(key, path+".") && original.Fields[key].Filled != field.Filled {
			return true
		}
	}

	return false
}

// A shared browser prefix does not imply ownership. Follow the actual
// relationship chain, including descendants no longer in the fresh tree.
func (p *editProof) owns(path, key string) bool {
	for ; key != ""; key = p.Parents[key] {
		if key == path {
			return true
		}
	}

	return false
}

func (s *editSnapshot) subtreeChanged(path string, original editProof) bool {
	for _, unverified := range s.unverified {
		if s.owns(path, unverified) {
			return true
		}
	}
	for _, proof := range []*editProof{&s.editProof, &original} {
		for key := range proof.Records {
			if original.Records[key] != s.Records[key] && proof.owns(path, key) {
				return true
			}
		}
	}

	return false
}
