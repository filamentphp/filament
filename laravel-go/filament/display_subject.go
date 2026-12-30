package filament

import (
	"context"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

type displaySubject struct {
	modelType    reflect.Type
	load         func(*Context, []string) (map[string]any, error)
	relationship func(*Context, string) (*viewRelationship, error)
	rows         map[string]*subjectScope
	// record finds the record for attribute checks. It never reaches the browser.
	record    func(*Context) (any, error)
	requested map[*entry][]string
	// metadata holds the attributes each lazy-loaded entry's callbacks read.
	metadata    map[*entry][]string
	pending     []string
	values      map[string]any
	seen        map[string]bool
	complete    bool
	relatedOnly bool
}

func newDisplaySubject() *displaySubject {
	return &displaySubject{requested: map[*entry][]string{}, metadata: map[*entry][]string{}, pending: []string{}, values: map[string]any{}, seen: map[string]bool{}}
}

// View callbacks keep their native record, but entries still read only the
// resource projection.
func (s *subjectScope) display() *displaySubject {
	if s == nil {
		return nil
	}
	if s.view != nil {
		return s.view
	}
	display, _ := s.instance.(*displaySubject)

	return display
}

// GetRecordSubject shares one authorized lookup between the rendered entries.
// Pass a model key or a func(*Context) (any, error) that resolves it.
func (r *Resource[T]) GetRecordSubject(key any) *Subject {
	slug := r.slug

	return NewSubject[displaySubject]().ResolveUsing(func(source *Context) (*displaySubject, error) {
		var record *T
		var resource *Resource[T]
		find := func(ctx *Context) (*T, error) {
			if record != nil {
				return record, nil
			}
			var err error
			resource, err = registeredResource[T](ctx, slug)
			if err != nil {
				return nil, err
			}
			id := key
			if resolve, ok := key.(func(*Context) (any, error)); ok {
				id, err = resolve(source.Clone())
				if err != nil {
					return nil, err
				}
			}
			record, err = resource.findViewableRecord(ctx, id)
			if err != nil {
				return nil, err
			}
			if record == nil {
				return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
			}

			return record, nil
		}
		subject := newDisplaySubject()
		subject.modelType = reflect.TypeFor[T]()
		subject.record = func(ctx *Context) (any, error) {
			found, err := find(ctx)
			if err != nil {
				return nil, err
			}

			return found, nil
		}
		subject.load = func(ctx *Context, paths []string) (map[string]any, error) {
			if _, err := find(ctx); err != nil {
				return nil, err
			}
			attributes, err := resource.readableAttributes(ctx, paths)
			if err != nil {
				return nil, err
			}

			return resource.displayValues(ctx, record, attributes)
		}

		return subject, nil
	})
}

func (r *Resource[T]) displayValues(ctx *Context, record *T, attributes []*Attribute) (map[string]any, error) {
	return r.recordsForActions().displayValues(ctx, record, attributes)
}

func (r *modelRecords[T]) displayValues(ctx *Context, record *T, attributes []*Attribute) (map[string]any, error) {
	fields, err := r.host.modelFields(ctx, attributes)
	if err != nil {
		return nil, err
	}
	result, err := projectModel(ctx, *record, r.key, fields)
	if err != nil {
		return nil, err
	}

	return result.Attributes, loadRelated(ctx, []T{*record}, []Record{result}, fields)
}

type displayReader interface {
	displayAttributes(*Context) ([]string, error)
}

// Batch entries through ordinary layouts. A lazy target plans its own
// inputs after the placeholder check, never those of a deferred child.
func (t *tree) requestDisplayAttributes(ctx context.Context, indexes []int, state *FormState) error {
	for _, index := range indexes {
		entry := &t.entries[index]
		source := entry.subject.display()
		if source == nil || settingsOf(entry.component).hasLazyLoadingConfiguration() {
			continue
		}
		if _, planned := source.requested[entry]; planned {
			continue
		}
		reader, reads := entry.component.(displayReader)
		if !reads && (entry.lazySchema != nil || len(entry.children) == 0) {
			continue
		}
		here, err := t.contextAround(ctx, index, state)
		if err != nil {
			return err
		}
		flags, err := t.own(ctx, index, state)
		if err != nil {
			return err
		}
		if here.where.rendersHidden || flags.hidden && flags.hiddenWhen == nil {
			continue
		}
		if !reads {
			if err := t.requestDisplayAttributes(ctx, entry.children, state); err != nil {
				return err
			}

			continue
		}
		// Lazy-loading callbacks share the batch, but the value waits for its load.
		if member, lazy := entry.component.(lazyStateEntry); lazy && settingsOf(entry.component).lazyState.configured() {
			if _, err := planLazyMetadata(here, entry, member, source); err != nil {
				return err
			}

			continue
		}
		paths, err := reader.displayAttributes(here)
		if err != nil {
			return err
		}
		source.requested[entry] = paths
		source.request(paths)
	}

	return nil
}

func (s *displaySubject) request(paths []string) {
	if s.complete || s.pending == nil {
		return
	}
	if paths == nil && !s.relatedOnly {
		s.pending = nil

		return
	}
	for _, path := range paths {
		if s.relatedOnly && !strings.Contains(path, ".") {
			continue
		}
		if !s.seen[path] {
			s.seen[path] = true
			s.pending = append(s.pending, path)
		}
	}
}

func (s *displaySubject) read(ctx *Context, entry *entry, reader displayReader) (map[string]any, error) {
	paths, planned := s.requested[entry]
	if !planned {
		var err error
		paths, err = reader.displayAttributes(ctx)
		if err != nil {
			return nil, err
		}
		s.request(paths)
	}
	delete(s.requested, entry)

	return s.scoped(ctx, paths)
}

// scoped returns the values at paths, loading every pending path first.
func (s *displaySubject) scoped(ctx *Context, paths []string) (map[string]any, error) {
	if s.pending == nil || len(s.pending) > 0 {
		values, err := s.load(ctx, s.pending)
		if err != nil {
			return nil, err
		}
		maps.Copy(s.values, values)
		s.complete = s.pending == nil
		s.pending = []string{}
	}
	values := NewFormState(nil)
	if paths == nil {
		paths = slices.Collect(maps.Keys(s.values))
	}
	for _, path := range paths {
		if value, ok := s.values[path]; ok {
			values.Set(path, value)
		}
	}

	return values.All(), nil
}
