package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
)

// conformanceMember has many roles through links that record their source.
type conformanceMember struct {
	ID         int64
	Name       string
	Department *string
	Roles      []conformanceRole `model:"belongs_to_many,table=conformance_member_role,parent_column=member_id,related_column=role_id"`
}

type conformanceRole struct {
	ID              int64
	Name            string
	Description     *string
	Department      string
	Allowed, Active bool
}

var memberRolesMigration = db.Migration{Name: "2026_12_31_000001_create_conformance_member_roles", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "conformance_members", func(table *schema.Blueprint) {
		table.ID()
		table.String("name").Nullable()
		table.String("department").Nullable()
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "conformance_roles", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.String("description").Nullable()
		table.String("department")
		table.Boolean("allowed")
		table.Boolean("active")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "conformance_member_role", func(table *schema.Blueprint) {
		table.Integer("member_id")
		table.Integer("role_id")
		table.String("source").Nullable()
		table.Primary("member_id", "role_id")
	})
}}

// conformanceMemberRoles returns the member-roles page, which
// seedMemberRoles seeds for the checkbox-list/relationship-* cases.
func conformanceMemberRoles() *filament.Page {
	department := func() filament.Component {
		return forms.NewSelect("department").Options([][2]string{{"support", "Support"}, {"sales", "Sales"}}).Live(true)
	}
	roles := func() filament.Component {
		return forms.NewCheckboxList("roles").
			Relationship[conformanceMember, conformanceRole]("Roles", "name").
			RelationshipModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[conformanceRole]) *model.Builder[conformanceRole] {
				query = query.WhereEq("active", true)
				if department := ctx.String("department"); department != "" {
					query = query.WhereEq("department", department)
				}

				return query.OrderBy("id")
			}).
			AuthorizeOptionUsing(func(_ *filament.Context, role *conformanceRole) error { return auth.Allow(role.Allowed) }).
			GetOptionDescriptionFromRecordUsing(func(_ *filament.Context, role *conformanceRole) (string, error) {
				if role.Description == nil {
					return "", nil
				}

				return *role.Description, nil
			}).
			PivotData(db.Values{"source": "form"})
	}
	links := func() filament.Component {
		return schemas.NewText("").Key("links").Content(func(ctx *filament.Context) (string, error) {
			rows, err := db.Table("conformance_member_role").OrderBy("member_id").OrderBy("role_id").Get[struct {
				MemberID, RoleID int64
				Source           string
			}](ctx)
			if err != nil || len(rows) == 0 {
				return "No links", err
			}
			members, err := model.Query[conformanceMember]().OrderBy("id").Get(ctx)
			if err != nil {
				return "", err
			}
			// Rolled-back inserts can leave gaps, so the fixture displays members in creation order.
			memberKeys := make(map[int64]int, len(members))
			for index, member := range members {
				memberKeys[member.ID] = index + 1
			}
			listed := make([]string, len(rows))
			for index, row := range rows {
				listed[index] = fmt.Sprintf("%d/%d: %s", memberKeys[row.MemberID], row.RoleID, row.Source)
			}

			return strings.Join(listed, ", "), nil
		})
	}
	persistence := func() *filament.ModelPersistence[conformanceMember] {
		return filament.NewModelPersistence[conformanceMember]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
	}
	first := filament.NewSubject[conformanceMember]().ResolveUsing(func(ctx *filament.Context) (*conformanceMember, error) {
		member, err := model.Query[conformanceMember]().WhereEq("id", 1).Sole(ctx)

		return &member, err
	})

	return filament.NewPage("member-roles").Content([]filament.Component{
		forms.NewForm("create").Subject(filament.NewSubject[conformanceMember]()).Persistence(persistence()).
			Schema([]filament.Component{forms.NewTextInput("name"), department(), roles(), links()}),
		forms.NewForm("edit").Subject(first).Persistence(persistence()).
			Schema([]filament.Component{forms.NewTextInput("name"), department(), roles(), links()}),
		recordingConformanceFormWithFill("preview", map[string]any{"department": "support"}, department(), roles()).Subject(first),
	})
}

// seedMemberRoles seeds roles 1 to 5 of relationship-checkbox-list.json in
// support, 98 authorized active roles in sales, and member 1 in support with
// the support roles 1, 4 and 5.
func seedMemberRoles(ctx context.Context) error {
	data, err := os.ReadFile("../../conformance/relationship-checkbox-list.json")
	if err != nil {
		return err
	}
	var fixture struct{ Roles []db.Values }
	if err := json.Unmarshal(data, &fixture); err != nil {
		return err
	}
	roles := fixture.Roles
	for _, role := range roles {
		role["id"], role["department"] = int64(role["id"].(float64)), "support"
	}
	for id := 6; id <= 103; id++ {
		roles = append(roles, db.Values{"id": id, "name": fmt.Sprintf("Role %d", id), "description": nil, "department": "sales", "allowed": true, "active": true})
	}
	if err := db.Table("conformance_roles").Insert(ctx, roles...); err != nil {
		return err
	}
	if err := db.Table("conformance_members").Insert(ctx, db.Values{"id": 1, "name": "Original", "department": "support"}); err != nil {
		return err
	}
	// PostgreSQL doesn't advance a sequence after an explicit key, so the next member needs key 2.
	if db.From(ctx).Dialect() == db.Postgres {
		if _, err := db.Exec(ctx, "select setval(pg_get_serial_sequence('conformance_members', 'id'), 1)"); err != nil {
			return err
		}
	}
	links := make([]db.Values, 0, 3)
	for _, role := range []int{1, 4, 5} {
		links = append(links, db.Values{"member_id": 1, "role_id": role, "source": "import"})
	}

	return db.Table("conformance_member_role").Insert(ctx, links...)
}

// conformanceMemberRoleFilters returns the member-role-filters page, which
// filters members by their allowed active support roles.
func conformanceMemberRoleFilters() *filament.Page {
	return filament.NewPage("member-role-filters").Content([]filament.Component{
		tables.NewTable().Query[conformanceMember](model.Query[conformanceMember]()).Key("members").
			Columns(tables.NewTextColumn("name")).
			Filters([]filament.ListFilter{filters.NewSelectFilter("roles").
				Relationship[conformanceMember, conformanceRole]("Roles", "name").
				RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[conformanceRole], _ *string) *model.Builder[conformanceRole] {
					return query.WhereEq("active", true).WhereEq("department", "support").OrderBy("id")
				}).
				AuthorizeOptionUsing(func(_ *filament.Context, role *conformanceRole) error { return auth.Allow(role.Allowed) }).
				EmptyRelationshipOption(true).
				Multiple(true).
				Searchable(true).
				Preload(true).
				OptionsLimit(2).
				Native(false)}),
	})
}

// seedMemberRoleFilters seeds member 2, Second, linked to role 2, and
// member 3, Third, without roles.
func seedMemberRoleFilters(ctx context.Context) error {
	if err := db.Table("conformance_members").Insert(ctx,
		db.Values{"id": 2, "name": "Second", "department": "support"},
		db.Values{"id": 3, "name": "Third", "department": "support"},
	); err != nil {
		return err
	}

	return db.Table("conformance_member_role").Insert(ctx, db.Values{"member_id": 2, "role_id": 2, "source": "import"})
}
