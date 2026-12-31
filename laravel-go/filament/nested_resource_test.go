package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"strconv"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/queuetest"
	"go.laravel.com/schema"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/webtest"
)

type course struct {
	ID             int64
	Name           string
	Locked         bool
	OrganizationID int64
	Lessons        []lesson      `model:"has_many"`
	Featured       []lesson      `model:"has_many,scope=Featured"`
	Instructors    []instructor  `model:"belongs_to_many"`
	Organization   *organization `model:"belongs_to"`
}

type lesson struct {
	ID             int64
	CourseID       int64
	OrganizationID int64
	Title          string
	Course         *course       `model:"belongs_to"`
	Exercises      []exercise    `model:"has_many"`
	Organization   *organization `model:"belongs_to"`
}

func (*lesson) Featured(query *model.Builder[lesson]) *model.Builder[lesson] {
	return query.Where("title", "!=", "Types")
}

type exercise struct {
	ID       int64
	LessonID int64
	Prompt   string
	Lesson   *lesson `model:"belongs_to"`
}

type instructor struct {
	ID      int64
	Name    string
	Courses []course `model:"belongs_to_many"`
}

var nestedResourceMigration = db.Migration{Name: "2026_12_30_000000_create_nested_resource_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "courses", func(table *schema.Blueprint) {
		table.ID()
		table.String("name").Default("")
		table.Boolean("locked").Default(false)
		table.Integer("organization_id").Default(0)
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "lessons", func(table *schema.Blueprint) {
		table.ID()
		table.Integer("course_id").Default(0)
		table.Integer("organization_id").Default(0)
		table.String("title").Default("")
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "exercises", func(table *schema.Blueprint) {
		table.ID()
		table.Integer("lesson_id").Default(0)
		table.String("prompt").Default("")
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "instructors", func(table *schema.Blueprint) {
		table.ID()
		table.String("name").Default("")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "course_instructor", func(table *schema.Blueprint) {
		table.Integer("course_id")
		table.Integer("instructor_id")
	})
}}

type nestedCases struct {
	Courses, Lessons, Exercises []db.Values
	Visits, Data                []struct {
		Name, Path string
		Status     int
		Lessons    []int64
	}
	Page, ExercisePage, RecordPage struct {
		Path, Title, Heading string
		Breadcrumbs          []map[string]string
	}
	Creates []struct {
		Name, Path, Title, Redirect string
		Course                      *int64
		Attributes                  map[string]any
		Status                      int
	}
	Revoked struct {
		Path, Title, Kept string
		Lock, Status      int
	}
	OpenAPI struct {
		Path       string
		Parameters []string
	}
	Search struct {
		Term  string
		Pages []struct {
			Path    string
			Groups  []string
			Lessons []map[string]string
		}
	}
	RelationPage, NamedPage struct {
		Page, Path string
		Breadcrumb map[string]string
	}
	ManyToMany struct {
		Instructors []struct {
			ID, Course int64
			Name       string
		}
		Member, Other string
		Create        struct {
			Path, Name string
			Courses    []int64
		}
	}
	CustomNames   struct{ Relationship, Inverse, URL, OtherCourse string }
	EmbeddedTable []struct {
		Path    string
		Lessons []string
	}
	RelatedPage struct {
		Exercise                  db.Values
		Path, Denied, OtherCourse string
		Exercises, Breadcrumbs    []string
	}
	SimpleResource struct {
		Path, OtherCourse string
		Lessons           []string
		Breadcrumbs       []map[string]string
		Create            struct {
			Title  string
			Course int64
		}
		Search struct {
			Term string
			URLs []string
		}
	}
	SubNavigation struct {
		Path string
		URLs []string
	}
}

type nestedSearchResponse struct {
	Groups []struct {
		Resource string `json:"resource"`
		Results  []struct {
			Title string `json:"title"`
			URL   string `json:"url"`
		} `json:"results"`
	} `json:"result"`
}

type lessonAttribute string

func (a lessonAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).Rules([]validation.Rule{rule.Required}).Searchable(true)
}

// nestedResources returns the conformance resources: courses that deny a
// locked course, lessons nested under them and exercises nested under lessons.
func nestedResources() (*filament.Resource[course], *filament.Resource[lesson], *filament.Resource[exercise]) {
	courses := filament.NewResource[course]().RecordTitleAttribute("name").
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true)}).GloballySearchable(true).
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		AuthorizeRecordUsing(func(_ context.Context, record *course) error {
			if record.Locked {
				return auth.Deny("This course is locked.")
			}

			return nil
		}).
		Actions(actions.NewEditAction()).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/"), "edit": filament.NewEditRecord("/{record}/edit")})
	lessons := filament.NewResource[lesson]().RecordTitleAttribute("title").ParentResource(courses).
		Table(tables.NewTable().Columns(tables.NewTextColumn("title"))).
		Attributes([]filament.HasAttribute{lessonAttribute("title")}).GloballySearchable(true).
		Form(filament.NewSchema(forms.NewTextInput("title").Required(true))).
		API(filament.NewAPI().Create(true).Update(true).Delete(true)).
		DataSource(true).
		Actions(actions.NewCreateAction(), actions.NewEditAction(), actions.NewDeleteAction()).
		Pages(map[string]*filament.Page{
			"index":   filament.NewListRecords("/"),
			"create":  filament.NewCreateRecord("/create"),
			"view":    filament.NewViewRecord("/{record}"),
			"edit":    filament.NewEditRecord("/{record}/edit"),
			"outline": filament.NewRecordPage("/{record}/outline").Title("Outline"),
		}).
		RecordSubNavigation("view", "edit", "outline")
	exercises := filament.NewResource[exercise]().ParentResource(lessons).
		Table(tables.NewTable().Columns(tables.NewTextColumn("prompt"))).
		Form(filament.NewSchema(forms.NewTextInput("prompt"))).
		Actions(actions.NewEditAction()).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/"), "edit": filament.NewEditRecord("/{record}/edit")})

	return courses, lessons, exercises
}

func nestedResourceCases(t *testing.T) nestedCases {
	t.Helper()
	data, err := os.ReadFile("../../conformance/nested-resources.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases nestedCases
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	return cases
}

func seedNestedResources(t *testing.T, client *laraveltest.Client) nestedCases {
	t.Helper()
	cases := nestedResourceCases(t)
	for table, rows := range map[string][]db.Values{"courses": cases.Courses, "lessons": cases.Lessons, "exercises": cases.Exercises} {
		if err := db.Table(table).Insert(client.Context(), rows...); err != nil {
			t.Fatal(err)
		}
		// PostgreSQL doesn't move a sequence past explicit keys, so the shared cases' next key would be taken.
		if db.From(client.Context()).Dialect() == db.Postgres {
			if _, err := db.Exec(client.Context(), "select setval(pg_get_serial_sequence('"+table+"', 'id'), (select max(id) from "+table+"))"); err != nil {
				t.Fatal(err)
			}
		}
	}
	for _, instructor := range cases.ManyToMany.Instructors {
		if err := db.Table("instructors").Insert(client.Context(), db.Values{"id": instructor.ID, "name": instructor.Name}); err != nil {
			t.Fatal(err)
		}
		if err := db.Table("course_instructor").Insert(client.Context(), db.Values{"course_id": instructor.Course, "instructor_id": instructor.ID}); err != nil {
			t.Fatal(err)
		}
	}

	return cases
}

func lessonCourse(t *testing.T, client *laraveltest.Client, title string) *int64 {
	t.Helper()
	courses, err := db.Table("lessons").WhereEq("title", title).Pluck[int64](client.Context(), "course_id")
	if err != nil {
		t.Fatal(err)
	}
	if len(courses) == 0 {
		return nil
	}

	return &courses[0]
}

func lessonDocument(t *testing.T, data map[string]any) string {
	t.Helper()
	document, err := json.Marshal(map[string]any{"data": data})
	if err != nil {
		t.Fatal(err)
	}

	return string(document)
}

func TestNestedResourcesConformToTheSharedCases(t *testing.T) {
	courses, lessons, exercises := nestedResources()
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(courses, lessons, exercises)).ActingAs(&projectUser{ID: 7})
	cases := seedNestedResources(t, client)

	for _, visit := range cases.Visits {
		response := client.Do(writeRequest("GET", visit.Path, ""))
		if response.Status != visit.Status {
			t.Errorf("%s: got status %d, want %d", visit.Name, response.Status, visit.Status)
		}
		if visit.Lessons == nil {
			continue
		}
		var document struct{ Data json.RawMessage }
		if err := json.Unmarshal([]byte(response.Body), &document); err != nil {
			t.Fatal(err)
		}
		var items []struct{ ID string }
		if err := json.Unmarshal(document.Data, &items); err != nil {
			var item struct{ ID string }
			if err := json.Unmarshal(document.Data, &item); err != nil {
				t.Fatal(err)
			}
			items = append(items, item)
		}
		var keys []int64
		for _, item := range items {
			var key int64
			_, _ = fmt.Sscan(item.ID, &key)
			keys = append(keys, key)
		}
		if diff := gocmp.Diff(visit.Lessons, keys); diff != "" {
			t.Errorf("%s: lessons (-want +got):\n%s", visit.Name, diff)
		}
	}

	for _, request := range cases.Data {
		response := client.PostJSON(request.Path, map[string]any{}).AssertStatus(request.Status)
		if request.Lessons == nil {
			continue
		}
		var keys []int64
		for _, record := range response.JSON[struct {
			Records []struct {
				Key string `json:"key"`
			} `json:"records"`
		}]().Records {
			var key int64
			_, _ = fmt.Sscan(record.Key, &key)
			keys = append(keys, key)
		}
		if diff := gocmp.Diff(request.Lessons, keys); diff != "" {
			t.Errorf("%s: lessons (-want +got):\n%s", request.Name, diff)
		}
	}

	for _, page := range []struct {
		Path, Title, Heading string
		Breadcrumbs          []map[string]string
	}{cases.Page, cases.ExercisePage, cases.RecordPage} {
		response := client.Get(page.Path).AssertOK()
		assertJSONEqual(t, response.Prop[any]("page.breadcrumbs"), page.Breadcrumbs)
		if page.Title != "" {
			response.AssertProp("page.title", page.Title).AssertProp("page.heading", page.Heading)
		}
	}

	var urls []string
	var active []bool
	for _, item := range client.Get(cases.SubNavigation.Path).AssertOK().Prop[[]map[string]any]("page.subNavigation.0.items") {
		urls = append(urls, item["url"].(string))
		active = append(active, item["active"] == true)
	}
	if diff := gocmp.Diff(cases.SubNavigation.URLs, urls); diff != "" {
		t.Errorf("sub-navigation URLs (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff([]bool{false, false, true}, active); diff != "" {
		t.Errorf("sub-navigation active (-want +got):\n%s", diff)
	}

	document := client.Get("/api/admin/openapi.json").AssertOK().JSON[struct {
		Paths map[string]map[string]struct {
			Parameters []struct {
				Name string `json:"name"`
				In   string `json:"in"`
			} `json:"parameters"`
		} `json:"paths"`
	}]()
	var names []string
	for _, parameter := range document.Paths[cases.OpenAPI.Path]["get"].Parameters {
		if parameter.In == "path" {
			names = append(names, parameter.Name)
		}
	}
	if diff := gocmp.Diff(cases.OpenAPI.Parameters, names); diff != "" {
		t.Errorf("OpenAPI path parameters (-want +got):\n%s", diff)
	}

	for _, test := range cases.Creates {
		if !strings.HasPrefix(test.Path, "/api/") {
			page := client.Get(test.Path).AssertOK()
			client.PostJSON(page.Prop[string]("page.methodsUrl"), call("create", "submit", map[string]any{"requestId": test.Name}, map[string]any{"title": test.Title})).
				AssertOK().AssertJSONPath("actionSuccess.redirectUrl", page.Request.Root()+test.Redirect)
		} else {
			attributes := map[string]any{"title": test.Title}
			for name, value := range test.Attributes {
				attributes[name] = value
			}
			client.Do(writeRequest("POST", test.Path, lessonDocument(t, map[string]any{"type": "lessons", "attributes": attributes}))).
				AssertStatus(max(test.Status, 201))
		}
		if diff := gocmp.Diff(test.Course, lessonCourse(t, client, test.Title)); diff != "" {
			t.Errorf("%s: course (-want +got):\n%s", test.Name, diff)
		}
	}

	page := client.Get(cases.Revoked.Path).AssertOK()
	if _, err := db.Table("courses").WhereEq("id", cases.Revoked.Lock).Update(client.Context(), db.Values{"locked": true}); err != nil {
		t.Fatal(err)
	}
	save := call("edit", "submit", nil, map[string]any{"title": cases.Revoked.Title})
	save["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	client.PostJSON(page.Prop[string]("page.methodsUrl"), save).AssertStatus(cases.Revoked.Status)
	if _, err := db.Table("courses").WhereEq("id", cases.Revoked.Lock).Update(client.Context(), db.Values{"locked": false}); err != nil {
		t.Fatal(err)
	}
	if titles, err := db.Table("lessons").WhereEq("id", 12).Pluck[string](client.Context(), "title"); err != nil || len(titles) != 1 || titles[0] != cases.Revoked.Kept {
		t.Errorf("got %v, %v, want %q kept", titles, err, cases.Revoked.Kept)
	}

	for _, test := range cases.Search.Pages {
		var groups []string
		var found []map[string]string
		for _, group := range client.PostJSON(test.Path, searchRequest(cases.Search.Term)).AssertOK().JSON[nestedSearchResponse]().Groups {
			groups = append(groups, group.Resource)
			if group.Resource == "lessons" {
				for _, result := range group.Results {
					found = append(found, map[string]string{"title": result.Title, "url": result.URL})
				}
			}
		}
		if diff := gocmp.Diff(test.Groups, groups); diff != "" {
			t.Errorf("%s: search groups (-want +got):\n%s", test.Path, diff)
		}
		if diff := gocmp.Diff(test.Lessons, found); test.Lessons != nil && diff != "" {
			t.Errorf("%s: lesson results (-want +got):\n%s", test.Path, diff)
		}
	}
}

func TestNestedResourcePagesLinkUnderTheirParentAndStayOutOfNavigation(t *testing.T) {
	courses, lessons, _ := nestedResources()
	// A link check from a page outside the course can't open a lesson, and doesn't refuse the page.
	courses.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/").HeaderActions(actions.NewAction("lesson").URL("/admin/courses/1/lessons/11/edit").
			Visible(func(ctx *filament.Context) (bool, error) {
				record, err := model.Find[lesson](ctx, 11)
				if err != nil {
					return false, err
				}

				return lessons.CanAccessRecordPage(ctx, "edit", &record)
			})),
		"edit": filament.NewEditRecord("/{record}/edit"),
	})
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)

	for _, test := range []struct {
		link *filament.ResourceURL
		want string
	}{
		{lessons.URL().Parent("course", 1), "/admin/courses/1/lessons"},
		{lessons.URL().Page("edit").Parent("course", &course{ID: 1}).Record(&lesson{ID: 12}), "/admin/courses/1/lessons/12/edit"},
	} {
		if got, err := test.link.Absolute(false).Build(client.Context()); err != nil || got != test.want {
			t.Errorf("got %q, %v, want %q", got, err, test.want)
		}
	}
	if _, err := lessons.URL().Page("create").Build(client.Context()); err == nil || !strings.Contains(err.Error(), `supply the "course" parent`) {
		t.Errorf("got %v, want a missing parent error", err)
	}

	navigation, err := json.Marshal(client.Get("/admin/courses").AssertOK().Prop[any]("panel.navigation"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(navigation), "Courses") || strings.Contains(string(navigation), "Lessons") {
		t.Errorf("got navigation %s, want courses without lessons", navigation)
	}

	client.Get("/admin/courses").AssertOK().AssertProp("page.headerActions.0.hidden", true)
}

func TestNestedResourceKeepsWritesInItsParentAndRefusesAMoveFromAHook(t *testing.T) {
	courses, lessons, _ := nestedResources()
	move := false
	lessons.Actions(actions.NewCreateAction(), actions.NewEditAction().MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["course_id"] = 2

		return data, nil
	}).After(func(ctx *filament.Context) error {
		if !move {
			return nil
		}
		record, err := ctx.Subject[lesson]()
		if err != nil {
			return err
		}
		_, err = db.Table("lessons").WhereEq("id", record.ID).Update(ctx, db.Values{"course_id": 2})

		return err
	}), actions.NewDeleteAction())
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)

	client.Do(writeRequest("DELETE", "/api/admin/courses/2/lessons/11", "")).AssertNotFound()
	edit := func(title string) *webtest.Response {
		return client.Do(writeRequest("PATCH", "/api/admin/courses/1/lessons/11", lessonDocument(t, map[string]any{"type": "lessons", "id": "11", "attributes": map[string]any{"title": title}})))
	}
	// The submitted data names course 2, but the lesson stays in course 1.
	edit("Moved").AssertOK()
	if stored, err := model.Find[lesson](client.Context(), 11); err != nil || stored.CourseID != 1 || stored.Title != "Moved" {
		t.Errorf("got %+v, %v, want the lesson renamed in course 1", stored, err)
	}
	move = true
	if response := edit("Hooked"); response.Status < 400 {
		t.Errorf("got status %d, want a refused move", response.Status)
	}
	if stored, err := model.Find[lesson](client.Context(), 11); err != nil || stored.CourseID != 1 || stored.Title != "Moved" {
		t.Errorf("got %+v, %v, want the hook's move rolled back", stored, err)
	}
}

func TestNestedResourceChecksOnlyRelationshipMembershipAfterASave(t *testing.T) {
	courses, lessons, _ := nestedResources()
	// The modifier hides archived lessons from reads, but an edit may still archive one.
	lessons.ModifyQueryUsing(func(_ context.Context, query *model.Builder[lesson]) *model.Builder[lesson] {
		return query.Where("title", "!=", "Archived")
	})
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)

	client.Do(writeRequest("PATCH", "/api/admin/courses/1/lessons/11", lessonDocument(t, map[string]any{"type": "lessons", "id": "11", "attributes": map[string]any{"title": "Archived"}}))).
		AssertOK()
	client.AssertDatabaseHas("lessons", db.Values{"id": 11, "title": "Archived", "course_id": 1})
}

func TestNestedResourceScopesARelationPageOnANestedRecordToThatRecordAndItsParentAndNeverWidensItsAccess(t *testing.T) {
	courses, lessons, exercises := nestedResources()
	test := nestedResourceCases(t).RelatedPage
	// As in Classic, the lesson's exercises page lists the nested exercises instead of their own list page, and links each row to its nested edit page.
	edit, err := actions.Lookup(exercises, "edit")
	if err != nil {
		t.Fatal(err)
	}
	exercises.Pages(map[string]*filament.Page{"edit": filament.NewEditRecord("/{record}/edit")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("prompt")).RecordActions(edit).RecordURL(func(ctx *filament.Context, record filament.Record) (string, error) {
			return exercises.URL().Page("edit").Record(record).Build(ctx)
		})).
		AuthorizeEditUsing(func(_ context.Context, record *exercise) error {
			return auth.Allow(strconv.FormatInt(record.ID, 10) != test.Denied)
		})
	lessons.Pages(map[string]*filament.Page{
		"index":     filament.NewListRecords("/"),
		"exercises": filament.NewManageRelatedRecords("/{record}/exercises").Relationship[lesson, exercise]("exercises").RelatedResource(exercises),
	}).RecordSubNavigation()
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons, exercises)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)
	if err := db.Table("exercises").Insert(client.Context(), test.Exercise); err != nil {
		t.Fatal(err)
	}

	page := client.Get(test.Path).AssertOK()
	records := page.Prop[[]map[string]any]("page.schema.0.props.records")
	var keys, labels []string
	for _, record := range records {
		keys = append(keys, record["key"].(string))
	}
	for _, breadcrumb := range page.Prop[[]map[string]any]("page.breadcrumbs") {
		labels = append(labels, breadcrumb["label"].(string))
	}
	if diff := gocmp.Diff(test.Exercises, keys); diff != "" {
		t.Errorf("exercises (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff(test.Breadcrumbs, labels); diff != "" {
		t.Errorf("breadcrumbs (-want +got):\n%s", diff)
	}
	client.GetJSON(test.OtherCourse).AssertNotFound()
	// Course 3 is locked.
	client.GetJSON("/admin/courses/3/lessons/31/exercises").AssertForbidden()

	// The exercise resource's own edit denial still holds on the lesson's page, and its row links stay under the lesson.
	table := page.Prop[string]("page.schema.0.key")
	for _, record := range records {
		key := record["key"].(string)
		url := "http://example.com" + test.Path + "/" + key + "/edit"
		action := record["recordActions"].([]any)[0].(map[string]any)
		denied := key == test.Denied
		if hidden, _ := action["hidden"].(bool); hidden != denied {
			t.Errorf("exercise %s: got hidden %v, want %v", key, hidden, denied)
		}
		open := call(action["key"].(string), "prepareSurface", map[string]any{"surface": "modal"}, nil)
		open["table"] = map[string]any{"component": table, "key": key}
		if denied {
			client.PostJSON(test.Path, open).AssertNotFound()
			client.GetJSON(url).AssertForbidden()
		} else {
			client.PostJSON(test.Path, open).AssertOK()
			client.Get(url).AssertOK()
		}
		client.PostJSON(test.Path, call(table, "openRecord", map[string]any{"key": key}, nil)).AssertOK().AssertJSONPath("result", url)
	}
	// Lesson 21's exercise isn't one of lesson 11's.
	client.PostJSON(test.Path, call(table, "openRecord", map[string]any{"key": "211"}, nil)).AssertNotFound()
}

func TestNestedResourceRefusesAgentTools(t *testing.T) {
	courses, lessons, _ := nestedResources()
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	ctx := auth.WithUser(client.Context(), &projectUser{ID: 7})
	for _, operation := range []string{"read", "list"} {
		if _, err := agents.NewResourceTools().Resource("lessons", operation).Tools(ctx, "admin"); err == nil || !strings.Contains(err.Error(), `agent tools can't use nested resource "lessons"`) {
			t.Errorf("%s: got %v, want the tool refused", operation, err)
		}
	}
}

func TestNestedResourceManagesASimpleResourceOnOnePageUnderItsParent(t *testing.T) {
	courses, lessons, _ := nestedResources()
	create, err := actions.Lookup(lessons, "create")
	if err != nil {
		t.Fatal(err)
	}
	edit, err := actions.Lookup(lessons, "edit")
	if err != nil {
		t.Fatal(err)
	}
	lessons.Table(tables.NewTable().Columns(tables.NewTextColumn("title")).RecordActions(edit)).
		Pages(map[string]*filament.Page{"index": filament.NewManageRecords("/").HeaderActions(create)}).RecordSubNavigation()
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	test := seedNestedResources(t, client).SimpleResource

	page := client.Get(test.Path).AssertOK()
	var keys []string
	for _, record := range page.Prop[[]map[string]any]("page.schema.0.props.records") {
		keys = append(keys, record["key"].(string))
	}
	if diff := gocmp.Diff(test.Lessons, keys); diff != "" {
		t.Errorf("lessons (-want +got):\n%s", diff)
	}
	assertJSONEqual(t, page.Prop[any]("page.breadcrumbs"), test.Breadcrumbs)

	client.PostJSON(test.Path, call("headerActions.create", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{"title": test.Create.Title})}, nil)).AssertOK()
	if course := lessonCourse(t, client, test.Create.Title); course == nil || *course != test.Create.Course {
		t.Errorf("got course %v, want the new lesson in course %d", course, test.Create.Course)
	}

	// Without a record page, the search result opens the lesson's dialog under its course.
	var urls []string
	for _, group := range client.PostJSON(test.Path, searchRequest(test.Search.Term)).AssertOK().JSON[nestedSearchResponse]().Groups {
		if group.Resource == "lessons" {
			for _, result := range group.Results {
				urls = append(urls, result.URL)
			}
		}
	}
	if diff := gocmp.Diff(test.Search.URLs, urls); diff != "" {
		t.Errorf("search results (-want +got):\n%s", diff)
	}
	client.PostJSON(test.Path, call(page.Prop[string]("page.schema.0.key"), "getRecord", map[string]any{"key": test.OtherCourse, "linked": true}, nil)).
		AssertOK().AssertJSONPath("result.record", nil)
}

type lessonImporter struct{}

func (lessonImporter) Model() lesson { return lesson{} }

func (lessonImporter) Columns() []*imports.ImportColumn {
	return []*imports.ImportColumn{imports.NewImportColumn("title"), imports.NewImportColumn("course_id").Integer(true)}
}

// ResolveRecord updates an existing lesson of the same title, which the nested query finds only in the current course.
func (lessonImporter) ResolveRecord(ctx *filament.Context, query *model.Builder[lesson]) (imports.Resolution[lesson], error) {
	record, err := query.WhereEq("title", ctx.ImportData()["title"]).First(ctx)
	if db.IsNotFound(err) {
		return imports.Create[lesson](), nil
	}

	return imports.Update(record), err
}

func TestNestedResourceImportsNewRowsIntoItsParentAndRefusesAnUpdateThatMovesARow(t *testing.T) {
	courses, lessons, _ := nestedResources()
	lessons.Pages(map[string]*filament.Page{"index": filament.NewResourcePage("/").Content(filament.NewSchema(
		actions.NewImportAction().Importer(lessonImporter{}),
	))}).RecordSubNavigation()
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[projectUser](true).DatabaseNotifications(true).Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)
	if err := db.Table("project_users").Insert(client.Context(), db.Values{"id": 7, "organization_id": 1, "editor": true}); err != nil {
		t.Fatal(err)
	}
	jobs := queuetest.New(client)
	const path = "/admin/courses/1/lessons"
	// Syntax is lesson 11 of course 1. Generics is new, and both rows name course 2.
	request := importRequest(client, path, "import", "Title,Course\nSyntax,2\nGenerics,2\n", map[string]any{"title": "Title", "course_id": "Course"})
	runImport(t, client, jobs, path, request, nil).AssertOK().
		AssertJSONPath("result.data.rows", 1).AssertJSONPath("result.data.failed", 1)
	client.AssertDatabaseHas("lessons", db.Values{"id": 11, "title": "Syntax", "course_id": 1}).
		AssertDatabaseHas("lessons", db.Values{"title": "Generics", "course_id": 1}).
		AssertDatabaseMissing("lessons", db.Values{"course_id": 2, "title": "Generics"})
}

// exerciseNotifications stores a notification reference from the page it's on and resolves each reference it's bound for.
type exerciseNotifications struct {
	filament.ComponentBase[*exerciseNotifications]
}

func (*exerciseNotifications) Node() filament.Node { return filament.Node{Type: "timeline"} }

func (*exerciseNotifications) Methods() map[string]filament.Method {
	return map[string]filament.Method{"notify": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		return true, filament.StoreNotificationReference(ctx, &projectUser{ID: 7}, "exercises", map[string]string{})
	})}
}

func (*exerciseNotifications) ResolveDatabaseNotification(ctx *filament.Context, _, _ string, _ json.RawMessage) (*filament.Notification, error) {
	return filament.NewNotification().Title(ctx.Request().URL.Path), nil
}

func TestNestedResourceVerifiesTheAncestorsOfEachBoundOrigin(t *testing.T) {
	courses, lessons, exercises := nestedResources()
	source := &exerciseNotifications{}
	source.ComponentBase = filament.NewComponentBase(source)
	exercises.Pages(map[string]*filament.Page{"index": filament.NewResourcePage("/").Content([]filament.Component{source.Key("timeline")})})
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[projectUser](true).DatabaseNotifications(true).Resources(courses, lessons, exercises)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)
	if err := db.Table("project_users").Insert(client.Context(), db.Values{"id": 7, "organization_id": 1, "editor": true}); err != nil {
		t.Fatal(err)
	}
	move := func(course int64) {
		t.Helper()
		if _, err := db.Table("lessons").WhereEq("id", 11).Update(client.Context(), db.Values{"course_id": course}); err != nil {
			t.Fatal(err)
		}
	}
	// Store a reference while lesson 11 is in course 2, then another once it's back in course 1.
	move(2)
	client.PostJSON("/admin/courses/2/lessons/11/exercises", call("timeline", "notify", nil, nil)).AssertOK()
	move(1)
	client.PostJSON("/admin/courses/1/lessons/11/exercises", call("timeline", "notify", nil, nil)).AssertOK()
	client.AssertDatabaseCount("filament_notifications", 2)

	// Binding the course 1 origin verifies lesson 11 first, which mustn't vouch for it under course 2.
	client.Get("/admin/courses").AssertOK().AssertProp("panel.databaseNotifications.unreadCount", 1)
}

func TestNestedResourceRejectsAHasOneRelationship(t *testing.T) {
	type syllabus struct {
		ID       int64
		CourseID int64
	}
	type syllabusCourse struct {
		ID       int64
		Syllabus *syllabus `model:"has_one"`
	}
	courses := filament.NewResource[syllabusCourse]().Slug("courses")
	syllabi := filament.NewResource[syllabus]().Slug("syllabi").ParentResource(courses.AsParent().Relationship("Syllabus"))
	if err := startupError(filament.NewPanel("admin").Resources(courses, syllabi)); err == nil || !strings.Contains(err.Error(), "has-many or many-to-many relationship") {
		t.Errorf("got %v, want a has-one relationship refused", err)
	}
}

func TestNestedResourceListCannotShareAPathWithAParentRecordPage(t *testing.T) {
	type task struct {
		ID        int64
		ProjectID int64
	}
	type project struct {
		ID    int64
		Tasks []task `model:"has_many"`
	}
	projects := filament.NewResource[project]().Slug("projects").Pages(map[string]*filament.Page{
		"index":    filament.NewResourcePage("/"),
		"archived": filament.NewRecordPage("/archived/{record}"),
	})
	tasks := filament.NewResource[task]().Slug("tasks").ParentResource(projects).Pages(map[string]*filament.Page{"index": filament.NewResourcePage("/")})
	if err := startupError(filament.NewPanel("admin").Resources(projects, tasks)); err == nil {
		t.Error("got no error, want projects/{project}/tasks and projects/archived/{record} refused")
	}

	projects = filament.NewResource[project]().Slug("projects").Form(filament.NewSchema(forms.NewTextInput("id"))).Pages(map[string]*filament.Page{
		"index":  filament.NewResourcePage("/"),
		"create": filament.NewCreateRecord("/create"),
		"view":   filament.NewRecordPage("/{record}"),
	})
	tasks = filament.NewResource[task]().Slug("tasks").ParentResource(projects).Pages(map[string]*filament.Page{"index": filament.NewResourcePage("/")})
	if err := startupError(filament.NewPanel("admin").Resources(projects, tasks)); err != nil {
		t.Errorf("got %v, want create beside {record} accepted", err)
	}
}

func TestNestedResourceUsesACustomRelationshipAndInverseName(t *testing.T) {
	test := nestedResourceCases(t).CustomNames
	courses, lessons, _ := nestedResources()
	lessons.ParentResource(courses.AsParent().Relationship(test.Relationship).InverseRelationship(test.Inverse))
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)

	if got, err := lessons.URL().Page("edit").Parent(test.Inverse, 1).Record(11).Absolute(false).Build(client.Context()); err != nil || got != test.URL {
		t.Errorf("got %q, %v, want %q", got, err, test.URL)
	}
	client.Get(test.URL).AssertOK()
	client.GetJSON(test.OtherCourse).AssertNotFound()

	// The relationship's own scope leaves out Types.
	courses, lessons, _ = nestedResources()
	lessons.ParentResource(courses.AsParent().Relationship("Featured").InverseRelationship(test.Inverse))
	client = newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).WithContext(db.From(client.Context()).Context).ActingAs(&projectUser{ID: 7})
	client.Get(test.URL).AssertOK()
	client.GetJSON("/admin/courses/1/lessons/12/edit").AssertNotFound()
}

func TestNestedResourceScopesAManyToManyResourceToTheCurrentPivotMembership(t *testing.T) {
	courses, _, _ := nestedResources()
	instructors := filament.NewResource[instructor]().ParentResource(courses.AsParent().InverseRelationship("Courses")).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewCreateAction(), actions.NewEditAction()).
		Pages(map[string]*filament.Page{
			"index":  filament.NewListRecords("/"),
			"create": filament.NewCreateRecord("/create"),
			"edit":   filament.NewEditRecord("/{record}/edit"),
		})
	client := newClient(t, filament.NewPanel("admin").Resources(courses, instructors)).ActingAs(&projectUser{ID: 7})
	test := seedNestedResources(t, client).ManyToMany

	client.Get(test.Member).AssertOK()
	client.GetJSON(test.Other).AssertNotFound()

	page := client.Get(test.Create.Path).AssertOK()
	client.PostJSON(page.Prop[string]("page.methodsUrl"), call("create", "submit", map[string]any{"requestId": "create"}, map[string]any{"name": test.Create.Name})).
		AssertOK().AssertJSONPath("notifications.0.title", "Created")
	linked, err := db.Table("course_instructor").Join("instructors", "instructors.id", "=", "course_instructor.instructor_id").
		WhereEq("instructors.name", test.Create.Name).Pluck[int64](client.Context(), "course_instructor.course_id")
	if err != nil {
		t.Fatal(err)
	}
	if diff := gocmp.Diff(test.Create.Courses, linked); diff != "" {
		t.Errorf("courses of %s (-want +got):\n%s", test.Create.Name, diff)
	}

	// Removing the link takes the instructor out of the course.
	if _, err := db.Table("course_instructor").WhereEq("instructor_id", test.Instructors[0].ID).Delete(client.Context()); err != nil {
		t.Fatal(err)
	}
	client.GetJSON(test.Member).AssertNotFound()
}

func TestNestedResourceRejectsAnInvalidRelationshipOrAParentMissingFromThePanel(t *testing.T) {
	courses, lessons, _ := nestedResources()
	lessons.ParentResource(courses.AsParent().Relationship("Instructors"))
	if err := startupError(filament.NewPanel("admin").Resources(courses, lessons)); err == nil || !strings.Contains(err.Error(), "has-many or many-to-many relationship") {
		t.Errorf("got %v, want an invalid relationship error", err)
	}

	_, orphan, _ := nestedResources()
	if err := startupError(filament.NewPanel("studio").Resources(orphan)); err == nil || !strings.Contains(err.Error(), "register the parent") {
		t.Errorf("got %v, want a missing parent error", err)
	}

	courses, lessons, _ = nestedResources()
	lessons.ParentResource(courses.AsParent().InverseRelationship("Record"))
	if err := startupError(filament.NewPanel("admin").Resources(courses, lessons)); err == nil || !strings.Contains(err.Error(), "distinct parent route parameter") {
		t.Errorf("got %v, want a reserved parameter error", err)
	}
}

func TestNestedResourceListsTheRecordsOfTheParentRecordPageThatEmbedsItsTable(t *testing.T) {
	courses, lessons, _ := nestedResources()
	courses.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"),
		"edit":  filament.NewEditRecord("/{record}/edit").Content([]filament.Component{lessons.GetTable()}),
	})
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})

	for _, test := range seedNestedResources(t, client).EmbeddedTable {
		var keys []string
		for _, record := range client.Get(test.Path).AssertOK().Prop[[]map[string]any]("page.schema.0.props.records") {
			keys = append(keys, record["key"].(string))
		}
		if diff := gocmp.Diff(test.Lessons, keys); diff != "" {
			t.Errorf("%s: lessons (-want +got):\n%s", test.Path, diff)
		}
	}
}

func TestNestedResourceRefusesAParentOfAnotherTenantAlongsideTenantScope(t *testing.T) {
	courses, lessons, _ := nestedResources()
	client := newClient(t, filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		OpenAPI(true).Resources(courses, lessons)).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	seedNestedResources(t, client)
	// Course 1 and its lessons belong to North, course 2 to South. Lesson 12 was moved to South without its course.
	for _, update := range []struct {
		table string
		ids   []int64
		owner int64
	}{{"courses", []int64{1, 3}, 1}, {"courses", []int64{2}, 2}, {"lessons", []int64{11, 31}, 1}, {"lessons", []int64{12, 21}, 2}} {
		if _, err := db.Table(update.table).WhereIn("id", update.ids).Update(client.Context(), db.Values{"organization_id": update.owner}); err != nil {
			t.Fatal(err)
		}
	}

	// The other tenant can't hold this course, so its switcher link opens the course list.
	client.Get("/app/north/courses/1/lessons/11/edit").AssertOK().AssertProp("panel.tenantMenu.tenants.0.url", "/app/south/courses")
	client.GetJSON("/app/south/courses/1/lessons/11/edit").AssertNotFound()
	client.GetJSON("/app/south/courses/1/lessons").AssertNotFound()
	client.Do(writeRequest("GET", "/api/app/south/courses/1/lessons", "")).AssertNotFound()
	// The parent's scope and the lesson's own tenant both apply.
	client.GetJSON("/app/north/courses/1/lessons/12/edit").AssertNotFound()
	client.GetJSON("/app/south/courses/1/lessons/12/edit").AssertNotFound()
	response := client.Do(writeRequest("GET", "/api/app/north/courses/1/lessons", "")).AssertOK()
	var document struct{ Data []struct{ ID string } }
	if err := json.Unmarshal([]byte(response.Body), &document); err != nil {
		t.Fatal(err)
	}
	var parents []string
	for _, item := range document.Data {
		parents = append(parents, item.ID)
	}
	if diff := gocmp.Diff([]string{"11"}, parents); diff != "" {
		t.Errorf("north lessons (-want +got):\n%s", diff)
	}

	client.Do(writeRequest("POST", "/api/app/north/courses/1/lessons", lessonDocument(t, map[string]any{"type": "lessons", "attributes": map[string]any{"title": "Closures"}}))).AssertStatus(201)
	created, err := model.Query[lesson]().WhereEq("title", "Closures").First(client.Context())
	if err != nil || created.CourseID != 1 || created.OrganizationID != 1 {
		t.Errorf("got %+v, %v, want a North lesson in course 1", created, err)
	}
}

func TestNestedResourceParentRecordReturnsTheVerifiedParent(t *testing.T) {
	courses, lessons, _ := nestedResources()
	lessons.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/").Content([]filament.Component{schemas.NewText(func(ctx *filament.Context) (string, error) {
			parent, err := filament.ParentRecord[course](ctx)
			if err != nil || parent == nil {
				return "", err
			}

			return parent.Name, nil
		})}),
	}).RecordSubNavigation()
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)

	client.Get("/admin/courses/2/lessons").AssertOK().AssertProp("page.schema.0.props.content", "Rust")
	client.GetJSON("/admin/courses/3/lessons").AssertForbidden()
	if parent, err := filament.ParentRecord[course](client.Context()); err == nil || parent != nil {
		t.Errorf("got %v, %v, want an error outside a nested resource", parent, err)
	}
	if parent, err := filament.ParentRecord[instructor](client.Context()); err == nil || parent != nil {
		t.Errorf("got %v, %v, want an error for a model that isn't a parent", parent, err)
	}
}

type courseNote struct {
	course int64
	body   string
}

func TestNestedResourcePassesTheVerifiedParentToItsDataSource(t *testing.T) {
	notes := map[string]courseNote{"n1": {1, "Bring a laptop"}, "n2": {2, "Read chapter 1"}}
	source := filament.NewDataSource().Name("notes").
		Records(func(ctx *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			parent, err := filament.ParentRecord[course](ctx)
			if err != nil {
				return nil, err
			}
			var records []filament.Record
			for _, key := range []string{"n1", "n2", "n3"} {
				if note, ok := notes[key]; ok && note.course == parent.ID {
					records = append(records, filament.Record{Key: key, Attributes: map[string]any{"body": note.body}})
				}
			}

			return records, nil
		}).
		CreateUsing(func(ctx *filament.Context, data map[string]any) (filament.Record, error) {
			parent, err := filament.ParentRecord[course](ctx)
			if err != nil {
				return filament.Record{}, err
			}
			notes["n3"] = courseNote{parent.ID, data["body"].(string)}

			return filament.Record{Key: "n3", Attributes: data}, nil
		})
	courses, _, _ := nestedResources()
	resource := filament.NewResourceFromSource(source).
		ParentResource(courses).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("body")}).
		Actions(actions.NewCreateAction()).
		API(filament.NewAPI().Create(true))
	client := newClient(t, filament.NewPanel("admin").Resources(courses, resource)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)

	response := client.Do(writeRequest("GET", "/api/admin/courses/2/notes", "")).AssertOK()
	if !strings.Contains(response.Body, `"n2"`) || strings.Contains(response.Body, `"n1"`) {
		t.Errorf("got %s, want only course 2's note", response.Body)
	}
	client.Do(writeRequest("GET", "/api/admin/courses/2/notes/n1", "")).AssertNotFound()
	client.Do(writeRequest("GET", "/api/admin/courses/3/notes", "")).AssertForbidden()
	client.Do(writeRequest("GET", "/api/admin/courses/9/notes", "")).AssertNotFound()
	client.Do(writeRequest("POST", "/api/admin/courses/1/notes", `{"data":{"type":"notes","attributes":{"body":"Install Go"}}}`)).AssertStatus(201)
	if notes["n3"].course != 1 {
		t.Errorf("got %+v, want the note in course 1", notes["n3"])
	}

	catalog := filament.NewResourceFromSource(filament.NewDataSource().Name("catalog").
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) { return nil, nil }))
	if err := startupError(filament.NewPanel("studio").Resources(catalog, filament.NewResource[lesson]().ParentResource(catalog))); err == nil || !strings.Contains(err.Error(), "backed by a model") {
		t.Errorf("got %v, want a source-backed parent refused", err)
	}
}

func TestNestedResourceBreadcrumbLinksToTheParentPageInsteadOfAMissingList(t *testing.T) {
	cases := nestedResourceCases(t)
	// Without a lesson list, the breadcrumb links to the course's lessons page. A page named by Page() comes before the list.
	for _, test := range []struct {
		page, path string
		named      bool
		breadcrumb map[string]string
	}{
		{"lessons", cases.RelationPage.Path, false, cases.RelationPage.Breadcrumb},
		{cases.NamedPage.Page, cases.NamedPage.Path, true, cases.NamedPage.Breadcrumb},
	} {
		t.Run(test.page, func(t *testing.T) {
			courses, lessons, _ := nestedResources()
			courses.Pages(map[string]*filament.Page{
				"index":   filament.NewListRecords("/"),
				"edit":    filament.NewEditRecord("/{record}/edit"),
				test.page: filament.NewViewRecord("/{record}/" + test.page),
			})
			if test.named {
				lessons.ParentResource(courses.AsParent().Page(test.page))
			} else {
				lessons.Pages(map[string]*filament.Page{"edit": filament.NewEditRecord("/{record}/edit")}).RecordSubNavigation()
			}
			client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
			seedNestedResources(t, client)

			assertJSONEqual(t, client.Get(test.path).AssertOK().Prop[any]("page.breadcrumbs.2"), test.breadcrumb)
		})
	}
}

func TestNestedResourceServesItsEmbeddedTableUnderTheParentAndLinksRowsThere(t *testing.T) {
	courses, lessons, _ := nestedResources()
	client := newClient(t, filament.NewPanel("admin").Resources(courses, lessons)).ActingAs(&projectUser{ID: 7})
	seedNestedResources(t, client)

	response := client.GetJSON("/admin/_schemas/resources/courses/1/lessons").AssertOK()
	var keys []any
	for _, record := range response.JSON[struct {
		Schema []struct {
			Props struct {
				Records []map[string]any `json:"records"`
			} `json:"props"`
		} `json:"schema"`
	}]().Schema[0].Props.Records {
		keys = append(keys, record["key"])
	}
	if diff := gocmp.Diff([]any{"11", "12"}, keys); diff != "" {
		t.Errorf("lessons (-want +got):\n%s", diff)
	}
	client.PostJSON("/admin/_schemas/resources/courses/1/lessons", call("lessons", "openRecord", map[string]any{"key": "11"}, nil)).
		AssertOK().AssertJSONPath("result", response.Request.Root()+"/admin/courses/1/lessons/11")
	client.GetJSON("/admin/_schemas/resources/courses/3/lessons").AssertForbidden()
}
