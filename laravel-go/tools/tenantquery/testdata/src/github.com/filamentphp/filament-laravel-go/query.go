package filament

import (
	"go.laravel.com/db"
	orm "go.laravel.com/model"
	"go.laravel.com/validation/rule"
)

func queries(builder *orm.Builder[int], connection *db.DB, table *db.Query) {
	_ = orm.Query[int]().Find(1)                // want "model.Query starts"
	_ = (orm.Query[int])                        // want "model.Query starts"
	_ = orm.Find[int](1)                        // want "model.Find starts"
	_ = orm.Related[int, int]                   // want "model.Related starts"
	orm.Related[int](new(int), "items").Find(1) // want "model.Related starts"
	orm.FromRouteBy[int]()                      // want "model.FromRouteBy starts"
	orm.FirstOrCreate[int]()                    // want "model.FirstOrCreate starts"
	orm.LoadManyMissing([]int{})                // want "model.LoadManyMissing starts"
	builder.With("posts")                       // want "model.With starts"
	_ = builder.WithQuery[int]                  // want "model.WithQuery starts"
	builder.Has("posts")                        // want "model.Has starts"
	builder.OrWhereRelationEq("posts", "id", 1) // want "model.OrWhereRelationEq starts"
	builder.OrderByCount("posts")               // want "model.OrderByCount starts"
	orm.Create(new(int))                        // want "model.Create starts"
	orm.Update(new(int))                        // want "model.Update starts"
	_ = orm.Delete[int]                         // want "model.Delete starts"
	orm.Unique[int]()                           // want "model.Unique starts"
	orm.Exists[int]()                           // want "model.Exists starts"
	rule.Unique("items", "name")                // want "rule.Unique starts"
	_ = db.Table                                // want "db.Table starts"
	db.TableSub(table, "items")                 // want "db.TableSub starts"
	db.Select[int]("SELECT 1")                  // want "db.Select starts"
	connection.Select[int]("SELECT 1")          // want "db.Select starts"

	builder.Find(1)
	builder.Exists()
	builder.Delete()
	table.Select("id")
	db.TableName("Item")
	orm.Keys([]int{})
	model := struct{ Query func() }{}
	model.Query()
}

func exceptions() {
	// tenantquery:allow model.Find: Resolve a tenant before checking membership.
	_ = orm.Find[int]
	_ = orm.Find[int] // want "model.Find starts"
	// tenantquery:allow model.Query: Only the first reference is intentional.
	_, _ = orm.Query[int], orm.Query[int] // want "model.Query starts"
	/* want "unused tenantquery" */ // tenantquery:allow model.Query:
	_ = orm.Query[int]              // want "model.Query starts"
	/* want "unused tenantquery" */ // tenantquery:allow model.Find: This names the wrong function.
	_ = orm.Query[int]              // want "model.Query starts"
}
