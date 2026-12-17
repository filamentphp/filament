package filament

import (
	"context"
	"errors"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
)

type cappedProject struct {
	ID     int64
	Name   string
	Status string
}

type stageFilter struct{}

func (stageFilter) Name() string { return "stage" }

func (stageFilter) Column() string { return "status" }

func (stageFilter) Clone() ListFilter { return stageFilter{} }

func (stageFilter) ResolveValue(context.Context, any) (any, error) {
	return nil, errors.New("excluded filter was evaluated")
}

func TestResourceAPICapOnlyReplacesAnOtherwiseValidDefaultOrder(t *testing.T) {
	connection, err := db.Open(db.Config{URL: "sqlite::memory:"}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = connection.Close() })
	ctx := connection.Context(t.Context())
	if _, err := db.Exec(ctx, `create table capped_projects (id integer primary key, name text, status text)`); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Exec(ctx, `insert into capped_projects values (1,'Oak','closed'), (2,'Ash','open')`); err != nil {
		t.Fatal(err)
	}
	list := NewRecordList().DefaultSort("status").DefaultSortDirection(db.Desc).Filters([]ListFilter{stageFilter{}})
	projects := NewResource[cappedProject]().List(list).Attributes([]ResourceAttribute{NewAttribute("name").Sortable(true), NewAttribute("status").Sortable(true)})
	page, err := projects.paginateForAPI(ctx, []string{"name"}, ListOptions{})
	if err != nil || page.Total() != 2 || page.Items()[0].Key != int64(1) || len(page.Items()[0].Attributes) != 1 {
		t.Fatalf("got %+v, %v, want ascending keys and only name", page, err)
	}
	page, err = projects.Paginate(ctx)
	if err != nil || page.Items()[0].Key != int64(2) || len(page.Items()[0].Attributes) != 2 {
		t.Fatalf("got %+v, %v, want the original order and projection", page, err)
	}
	if _, err := projects.paginateForAPI(ctx, []string{"name"}, ListOptions{Sort: "status"}); !errors.Is(err, InvalidSelection("sort")) {
		t.Fatalf("got %v, want a rejected sort", err)
	}
	if _, err := projects.paginateForAPI(ctx, []string{"name"}, ListOptions{Filters: map[string]any{"stage": "open"}}); !errors.Is(err, InvalidSelection("filters.stage")) {
		t.Fatalf("got %v, want a rejected filter", err)
	}
	list.Only("name")
	for _, options := range []ListOptions{{}, {Sort: "name"}} {
		_, err := projects.paginateForAPI(ctx, []string{"name"}, options)
		if _, invalid := errors.AsType[InvalidSelection](err); err == nil || invalid {
			t.Fatalf("got %v, want a configuration error", err)
		}
	}
}
