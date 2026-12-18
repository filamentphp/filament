// Command tenantquery checks where Filament starts queries outside its tenant-aware builders.
package main

import (
	"go/ast"
	"go/types"
	"strings"

	"golang.org/x/tools/go/analysis"
	"golang.org/x/tools/go/analysis/singlechecker"
)

const (
	filament = "github.com/filamentphp/filament-laravel-go"
	allow    = "// tenantquery:allow "
)

var analyzer = &analysis.Analyzer{
	Name: "tenantquery",
	Doc:  "Use tenant-aware queries in Filament.\n\nFor an intentional entry point, explain why on the line immediately above it: // tenantquery:allow model.Query: reason",
	Run:  run,
}

func main() { singlechecker.Main(analyzer) }

func run(pass *analysis.Pass) (any, error) {
	if path := pass.Pkg.Path(); path != filament && !strings.HasPrefix(path, filament+"/") {
		return nil, nil
	}
	for _, file := range pass.Files {
		source := pass.Fset.File(file.Pos())
		if strings.HasSuffix(source.Name(), "_test.go") {
			continue
		}
		exceptions := map[int]*ast.Comment{}
		for _, group := range file.Comments {
			for _, comment := range group.List {
				if strings.HasPrefix(comment.Text, allow) {
					exceptions[source.PositionFor(comment.Pos(), false).Line+1] = comment
				}
			}
		}

		// Inspect uses, not calls: assigning model.Query[T] to a variable
		// or passing it as a callback is itself a query entry point.
		for node := range ast.Preorder(file) {
			identifier, ok := node.(*ast.Ident)
			if !ok {
				continue
			}
			function, ok := pass.TypesInfo.Uses[identifier].(*types.Func)
			if !ok || !startsQuery(function) {
				continue
			}
			name := function.Pkg().Name() + "." + function.Name()
			line := source.PositionFor(identifier.Pos(), false).Line
			if comment := exceptions[line]; comment != nil {
				if reason, matches := strings.CutPrefix(comment.Text, allow+name+":"); matches && strings.TrimSpace(reason) != "" {
					delete(exceptions, line)

					continue
				}
			}
			pass.Reportf(identifier.Pos(), "%s starts a query outside Filament's tenant scope; use a scoped query or explain why with %s%s: reason on the preceding line", name, allow, name)
		}
		for _, comment := range exceptions {
			pass.Reportf(comment.Pos(), "unused tenantquery exception: name one query on the next line and give a reason")
		}
	}

	return nil, nil
}

func startsQuery(function *types.Func) bool {
	if function.Pkg() == nil {
		return false
	}
	var receiver string
	if parameter := function.Signature().Recv(); parameter != nil {
		target := parameter.Type()
		if pointer, ok := target.(*types.Pointer); ok {
			target = pointer.Elem()
		}
		named, ok := target.(*types.Named)
		if !ok {
			return false
		}
		receiver = named.Obj().Name()
	}
	switch function.Pkg().Path() {
	case "go.laravel.com/model":
		if receiver != "" {
			// Eager loading and relationship predicates query other models independently.
			if receiver != "Builder" {
				return false
			}
			name := strings.TrimPrefix(function.Name(), "Or")
			switch name {
			case "Has", "HasCount", "DoesntHave", "HasWhere", "HasCountWhere", "DoesntHaveWhere",
				"WhereRelation", "WhereRelationEq", "WhereDoesntHaveRelation", "WhereDoesntHaveRelationEq":
				return true
			}

			return strings.HasPrefix(function.Name(), "With") || strings.HasPrefix(function.Name(), "OrderByCount")
		}
		switch function.Name() {
		case "Query", "Related", "Find", "FindAll", "FindMany", "FindMorph", "FromRoute", "FromRouteBy",
			"Fresh", "Refresh", "Unique", "Exists", "FirstOrCreate", "UpdateOrCreate",
			"Create", "CreateMany", "CreateRelated", "CreateManyRelated", "InsertMany", "Upsert", "Save",
			"Update", "Increment", "Decrement", "Delete", "Destroy", "Attach", "AttachTo", "AttachWith",
			"AttachMissing", "AttachMissingTo", "AttachMissingWith", "Detach", "DetachFrom",
			"Sync", "SyncWith", "Toggle", "UpdateJoinRow":
			return true
		}

		return strings.HasPrefix(function.Name(), "Load")
	case "go.laravel.com/validation/rule":
		return receiver == "" && (function.Name() == "Exists" || function.Name() == "Unique")
	case "go.laravel.com/db":
		// DB.Select runs raw SQL, whereas Query.Select only projects columns.
		if receiver != "" && receiver != "DB" {
			return false
		}
		switch function.Name() {
		case "Table", "TableSub", "Select", "SelectInto", "SelectOne", "SelectOneInto", "SelectSets", "Cursor",
			"Exec", "ExecContext", "Unprepared", "QueryContext", "QueryRowContext", "PrepareContext":
			return true
		}
	}

	return false
}
