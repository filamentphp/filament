package filament_test

import (
	"context"
	"encoding/csv"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"github.com/xuri/excelize/v2"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/queuetest"
	"go.laravel.com/schema"
)

type exportOrder struct {
	ID                    int64
	Number, Status, Notes string
	Items                 []exportItem `model:"has_many,foreign_key=order_id"`
}

type exportItem struct{ ID, OrderID int64 }

var exportMigration = db.Migration{Name: "2026_12_28_000001_create_export_test_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "export_orders", func(table *schema.Blueprint) {
		table.ID()
		table.String("number")
		table.String("status")
		table.String("notes")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "export_items", func(table *schema.Blueprint) { table.ID(); table.BigInteger("order_id") })
}}

type exportAttribute string

func (a exportAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	switch a {
	case "id":
		return attribute.Readable(false).AuthorizeView(func(*filament.Context) error {
			return errors.New("checked view access for an unreadable attribute")
		})
	case "status":
		return attribute.Label("Order status").Options([]forms.SelectOption{forms.NewSelectOption("sent", "Shipped"), forms.NewSelectOption("draft", "Draft")})
	case "notes":
		return attribute.AuthorizeView(func(ctx *filament.Context) error {
			record, err := ctx.Subject[exportOrder]()
			if err != nil {
				return err
			}

			return auth.Allow(record == nil || record.ID != 1)
		})
	default:
		return attribute.AuthorizeView(func(*filament.Context) error { return auth.Allow(false) })
	}
}

type orderExporter struct{}

func (orderExporter) Columns() []*exports.ExportColumn {
	return []*exports.ExportColumn{
		exports.NewExportColumn("number").FormatStateUsing(func(_ *filament.Context, state any) (string, error) { return strings.ToLower(state.(string)), nil }),
		exports.NewExportColumnFromAttribute(exportAttribute("status")),
		exports.NewExportColumnFromAttribute(exportAttribute("notes")).FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
			if state == "hidden" || state == "denied" {
				return nil, errors.New("formatted a denied value")
			}

			return state, nil
		}),
		exports.NewExportColumn("items_count").Counts("items"),
		exports.NewExportColumn("reference").State(func(ctx *filament.Context) (any, error) {
			record, err := ctx.Subject[exportOrder]()
			if err != nil {
				return nil, err
			}

			return fmt.Sprintf("#%d", record.ID), nil
		}),
		exports.NewExportColumn("id").EnabledByDefault(false),
		exports.NewExportColumnFromAttribute(exportAttribute("secret")).Label(func(*filament.Context) (string, error) { return "", errors.New("labelled a denied column") }),
	}
}

type exportFixture struct {
	Orders                []exportOrder
	Table, State          map[string]any
	CSV, MachineCSV, XLSX [][]string
	NotesOnly             [][]string
	client                *laraveltest.Client
	jobs                  *queuetest.Fake
}

func newExportFixture(t *testing.T, action *actions.Action) *exportFixture {
	t.Helper()
	return newOrderExportFixture(t, exportOrders(), action.Exporter(orderExporter{}))
}

func exportOrders() *filament.Resource[exportOrder] {
	return filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(
		tables.NewTextColumn("number").Sortable(true).Searchable(true),
		tables.NewTextColumn("status").SearchableIsIndividual(true).SearchableIsGlobal(false),
	).
		Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options([]forms.SelectOption{forms.NewSelectOption("sent", "Shipped"), forms.NewSelectOption("draft", "Draft")})}).
		DeselectAllRecordsWhenFiltered(false).Paginated(1))
}

func newOrderExportFixture(t *testing.T, orders *filament.Resource[exportOrder], action *actions.Action) *exportFixture {
	t.Helper()
	orders.Slug("orders").Relationships(filament.NewRelationship[exportItem]("items")).
		ReadIdentifierUsing(func(_ context.Context, record *exportOrder) (string, error) { return record.Number, nil }).
		AuthorizeRecordUsing(func(_ context.Context, record *exportOrder) error { return auth.Allow(record.ID != 3) }).
		Actions(action.ChunkSize(1), actions.NewExportBulkAction().Exporter(orderExporter{}))
	export, err := actions.Lookup(orders, "export")
	if err != nil {
		t.Fatal(err)
	}
	selected, err := actions.Lookup(orders, "exportSelected")
	if err != nil {
		t.Fatal(err)
	}
	page := filament.NewPage("edit").Content(filament.NewSchema(orders.GetTable().ToolbarActions(export, selected)))

	return seedExportFixture(t, filament.NewPanel("admin").Resources(orders).Pages(page))
}

func seedExportFixture(t *testing.T, panel *filament.Panel) *exportFixture {
	t.Helper()
	raw, err := os.ReadFile("../../conformance/exports.json")
	if err != nil {
		t.Fatal(err)
	}
	fixture := &exportFixture{}
	if err := json.Unmarshal(raw, fixture); err != nil {
		t.Fatal(err)
	}
	panel.CanAccessPanel[projectUser](func(user *projectUser) bool { return user.Editor }).DatabaseNotifications(true)
	client := newClient(t, panel)
	fixture.client = client.ActingAs(&projectUser{ID: 7, Editor: true})
	fixture.jobs = queuetest.New(client)
	ctx := client.Context()
	if err := db.Table("project_users").Insert(ctx, db.Values{"id": 7, "editor": true}); err != nil {
		t.Fatal(err)
	}
	for _, order := range fixture.Orders {
		if err := model.Create(ctx, &order); err != nil {
			t.Fatal(err)
		}
	}
	for index, id := range []int64{4, 4, 3} {
		if err := model.Create(ctx, &exportItem{ID: int64(index + 1), OrderID: id}); err != nil {
			t.Fatal(err)
		}
	}

	return fixture
}

func (f *exportFixture) request(name string) map[string]any {
	if f.Table != nil {
		name = f.Table["component"].(string) + ".toolbarActions." + name
	}
	request := call(name, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, f.State)}, nil)
	if f.Table != nil {
		request["table"] = f.Table
	}

	return request
}

func (f *exportFixture) start(t *testing.T, name string) map[string]any {
	t.Helper()
	request := f.request(name)
	response := f.client.PostJSON(editPage, request).AssertOK().AssertJSONPath("result.outcome", "accepted")
	result := response.JSON[map[string]any]()["result"].(map[string]any)
	f.client.AssertDatabaseCount("filament_notifications", 0)

	return call(request["component"].(string), "actionResult", map[string]any{"requestId": result["requestId"]}, nil)
}

func (f *exportFixture) process(t *testing.T) {
	t.Helper()
	jobs := f.jobs.Pushed[interface{ Handle(context.Context) error }]()
	if len(jobs) != 1 {
		t.Fatalf("got %d jobs, want 1", len(jobs))
	}
	if err := jobs[0].Job.Handle(auth.WithUser(f.client.Context(), &projectUser{ID: 99})); err != nil {
		t.Fatal(err)
	}
}

func (f *exportFixture) downloadLink(t *testing.T, path string) string {
	t.Helper()
	f.client.AssertDatabaseCount("filament_notifications", 1)
	page := f.client.Get(path).AssertOK()
	scope := page.Prop[string]("panel.databaseNotifications.scope")
	var link string
	f.client.PostJSON(page.Prop[string]("page.methodsUrl"), call("filament:databaseNotifications", "getNotifications", map[string]any{"scope": scope, "page": 1}, nil)).AssertOK().
		AssertJSONPath("result.items.0.content.title", "Export completed").AssertJSONPathWhere("result.items.0.content.body.html", func(body string) bool {
		_, rest, ok := strings.Cut(body, `href="`)
		link, _, _ = strings.Cut(rest, `"`)

		return ok && link != ""
	})
	if link == "" {
		t.Fatal("missing export download link")
	}

	return link
}

func (f *exportFixture) download(t *testing.T, format string) string {
	t.Helper()
	link := f.downloadLink(t, editPage)
	f.client.ActingAs(&projectUser{ID: 8, Editor: true}).Get(link).AssertNotFound()

	return f.client.Get(link).AssertOK().AssertDownload("export-orders." + format).Body
}

func TestExportActionScopesPageReceiptsAndDownloadsToTheOriginalMountAndRequester(t *testing.T) {
	allowed := true
	export := actions.NewExportAction().Model[exportOrder]().Exporter(exportColumns{exports.NewExportColumn("id")}).ColumnMapping(false).
		AuthorizeUsing(func(*filament.Context) error { return auth.Allow(allowed) })
	fixture := seedExportFixture(t, filament.NewPanel("admin").Pages(
		filament.NewPage("edit").Content(filament.NewSchema(export, actions.NewActionGroup("more").Actions([]filament.Component{export}))),
		filament.NewPage("other").Content(filament.NewSchema(export)),
	))
	fixture.Table, fixture.State = nil, map[string]any{"format": "csv"}
	client := fixture.client
	result := fixture.start(t, "export")
	client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.outcome", "accepted")
	client.PostJSON("/admin/other", result).AssertNotFound()
	client.PostJSON(editPage+"?region=south", result).AssertNotFound()
	result["component"] = "more.export"
	client.PostJSON(editPage, result).AssertNotFound()
	result["component"] = "export"
	fixture.process(t)
	client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.data.rows", 4)
	link := fixture.downloadLink(t, editPage)
	other := client.ActingAs(&projectUser{ID: 8, Editor: true})
	other.PostJSON(editPage, result).AssertNotFound()
	other.Get(link).AssertNotFound()
	client.Get(link).AssertOK().AssertDownload("export-orders.csv")
	allowed = false
	client.Get(link).AssertNotFound()
	allowed = true
	export.Model[exportItem]()
	client.PostJSON(editPage, result).AssertNotFound()
	client.Get(link).AssertNotFound()
}

func TestProcessFileRejectsAChangedStandaloneModelOrAuthorization(t *testing.T) {
	for _, change := range []string{"model", "authorization"} {
		t.Run(change, func(t *testing.T) {
			allowed := true
			export := actions.NewExportAction().Model[exportOrder]().Exporter(exportColumns{exports.NewExportColumn("id")}).ColumnMapping(false).
				AuthorizeUsing(func(*filament.Context) error { return auth.Allow(allowed) })
			fixture := seedExportFixture(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(export))))
			fixture.Table, fixture.State = nil, map[string]any{"format": "csv"}
			fixture.start(t, "export")
			if change == "model" {
				export.Model[exportItem]()
			} else {
				allowed = false
			}
			fixture.process(t)
			fixture.client.AssertDatabaseHas("filament_action_receipts", db.Values{"outcome": "failure"}).AssertDatabaseCount("filament_notifications", 0)
			assertUploadFiles(t, fixture.client, "local")
		})
	}
}

func TestExportBulkActionUsesTheFilteredQueryTableWithoutAResource(t *testing.T) {
	columns := exportColumns{exports.NewExportColumn("number"), exports.NewExportColumn("items_count").Counts("items")}
	table := tables.NewTable().Key("orders").Query[exportOrder](model.Query[exportOrder]().WhereGt("id", 1)).
		Relationships(filament.NewRelationship[exportItem]("items")).Columns(tables.NewTextColumn("status").Searchable(true)).
		ToolbarActions(actions.NewExportAction().Exporter(columns), actions.NewExportBulkAction().Exporter(columns).ColumnMapping(false))
	fixture := seedExportFixture(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(table))))
	client := fixture.client
	request := fixture.request("export")
	delete(request, "table")
	client.PostJSON(editPage, request).AssertNotFound()
	fixture.jobs.AssertNothingPushed()
	selection := client.PostJSON(editPage, call("orders", "getRecords", map[string]any{"search": "sent", "selectAll": true}, nil)).
		AssertOK().AssertJSONPath("result.recordSelection.count", 2).JSON[selectionResponse]().Result.RecordSelection
	selection = client.PostJSON(editPage, call("orders", "getRecords", map[string]any{"search": "sent", "selection": selection.Token, "deselect": []string{"3"}}, nil)).
		AssertOK().JSON[selectionResponse]().Result.RecordSelection
	fixture.Table = map[string]any{"component": "orders", "selection": selection.Token, "search": "sent"}
	fixture.State = map[string]any{"format": "csv"}
	result := fixture.start(t, "exportSelected")
	if err := model.Create(client.Context(), &exportOrder{ID: 5, Number: "New", Status: "sent"}); err != nil {
		t.Fatal(err)
	}
	fixture.process(t)
	client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.data.rows", 1)
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, [][]string{{"Number", "Items count"}, {"A-01", "2"}})
}

func TestExportActionInheritsTheResourceTableWithoutActionRegistration(t *testing.T) {
	allowed := true
	orders := filament.NewResource[exportOrder]().Slug("orders").
		AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) }).
		AuthorizeRecordUsing(func(_ context.Context, order *exportOrder) error { return auth.Allow(order.ID != 3) }).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("number"), filament.NewAttribute("status"), filament.NewAttribute("notes").Readable(false)}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("number"), tables.NewTextColumn("status").Searchable(true)))
	export := actions.NewExportAction().Exporter(exportColumns{exports.NewExportColumn("number"), exports.NewExportColumn("notes")}).ColumnMapping(false)
	page := filament.NewPage("edit").Content(filament.NewSchema(orders.GetTable().ToolbarActions(export)))
	fixture := seedExportFixture(t, filament.NewPanel("admin").Resources(orders).Pages(page))
	fixture.Table = map[string]any{"component": "orders", "search": "sent"}
	fixture.State = map[string]any{"format": "csv"}
	fixture.start(t, "export")
	fixture.process(t)
	link := fixture.downloadLink(t, editPage)
	body := fixture.client.Get(link).AssertOK().Body
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(body, "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, [][]string{{"Number"}, {"B-03"}, {"A-01"}})
	allowed = false
	fixture.client.Get(link).AssertNotFound()
}

func TestExportActionKeepsModalDefaultsUnlessOverridden(t *testing.T) {
	for _, test := range []struct {
		name    string
		action  *actions.Action
		trigger string
		submit  string
	}{
		{"default", actions.NewExportAction(), "gray", "primary"},
		{"custom color", actions.NewExportAction().Color(filament.ColorSuccess), "success", ""},
		{"dynamic color", actions.NewExportAction().Color(func(*filament.Context) (filament.Color, error) { return filament.ColorGray, nil }), "gray", ""},
		{"custom label", actions.NewExportAction().Modal(func(modal *filament.Modal) { modal.SubmitActionLabel("Send") }), "gray", "primary"},
		{"custom submit", actions.NewExportAction().Modal(func(modal *filament.Modal) {
			modal.SubmitAction(func(action *actions.Action) *actions.Action { return action.Color(filament.ColorSuccess) })
		}), "gray", "success"},
	} {
		t.Run(test.name, func(t *testing.T) {
			fixture := newExportFixture(t, test.action)
			fixture.client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.schema.0.props.color", test.trigger).
				AssertProp("page.schema.0.schema.1.schema.0.surfaces.modal.props.width", "md")
			prepare := call("orders.toolbarActions.export", "prepareSurface", map[string]any{"surface": "modal"}, nil)
			prepare["table"] = fixture.Table
			response := fixture.client.PostJSON(editPage, prepare).AssertOK().AssertJSONPath("result.schema.1.schema.0.key", "footer.submit")
			if test.submit == "" {
				response.AssertJSONMissingPath("result.schema.1.schema.0.props.color")
			} else {
				response.AssertJSONPath("result.schema.1.schema.0.props.color", test.submit)
			}
		})
	}
}

func TestExportActionLocalizesTheFormAndCompletionForTheRequester(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction().Modal(func(modal *filament.Modal) {
		modal.SubmitActionLabel("Send orders")
	}))
	english := fixture.client
	fixture.client = english.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	const toolbar = "page.schema.0.schema.1.schema."
	fixture.client.Get(editPage).AssertOK().
		AssertProp(toolbar+"0.props.label", "تصدير").
		AssertProp(toolbar+"0.surfaces.modal.props.submitActionLabel", "Send orders").
		AssertProp(toolbar+"1.props.label", "تصدير المحدد").
		AssertProp(toolbar+"1.surfaces.modal.props.submitActionLabel", "تصدير")
	english.Get(editPage).AssertOK().AssertProp(toolbar+"0.props.label", "Export")
	prepare := call("orders.toolbarActions.export", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	prepare["table"] = fixture.Table
	fixture.client.PostJSON(editPage, prepare).AssertOK().AssertSee("الصيغة").AssertSee("الأعمدة").
		AssertSee("تحديد الكل").AssertSee("إلغاء تحديد الكل").AssertSee("تضمين Order status").AssertSee("عنوان عمود Order status")
	fixture.State["format"] = "invalid"
	fixture.client.PostJSON(editPage, fixture.request("export")).AssertOK().AssertJSONPath("result.errors.format", "اختر صيغة متاحة.")
	fixture.State["format"] = "csv"
	fixture.start(t, "export")
	fixture.process(t)
	scope := english.Get(editPage).AssertOK().Prop[string]("panel.databaseNotifications.scope")
	notificationCall(english, editPage, scope, "getNotifications", "").AssertOK().
		AssertJSONPath("result.items.0.content.title", "اكتمل التصدير").
		AssertJSONPathWhere("result.items.0.content.body.html", func(body string) bool {
			return strings.Contains(body, "عدد الصفوف المصدّرة: 2.") && strings.Contains(body, ">تنزيل</a>")
		})
}

func TestExportActionUsesTheSharedFilteredTableAndSpreadsheetCases(t *testing.T) {
	for _, format := range []string{"csv", "xlsx"} {
		t.Run(format, func(t *testing.T) {
			fixture := newExportFixture(t, actions.NewExportAction().MaxRows(3))
			client := fixture.client
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.schema.1.props.bulk", true)
			prepare := call("orders.toolbarActions.export", "prepareSurface", map[string]any{"surface": "modal"}, nil)
			prepare["table"] = fixture.Table
			client.PostJSON(editPage, prepare).AssertOK().AssertSee("Order status").AssertDontSee("secret")
			fixture.State["format"] = format
			result := fixture.start(t, "export")
			fixture.process(t)
			client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.outcome", "success").AssertJSONPath("result.data.rows", 2)
			body := fixture.download(t, format)
			if format == "csv" {
				rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(body, "\ufeff"))).ReadAll()
				if err != nil {
					t.Fatal(err)
				}
				assertJSONEqual(t, rows, fixture.CSV)

				return
			}
			book, err := excelize.OpenReader(strings.NewReader(body))
			if err != nil {
				t.Fatal(err)
			}
			t.Cleanup(func() {
				if err := book.Close(); err != nil {
					t.Error(err)
				}
			})
			rows, err := book.GetRows("Sheet1")
			if err != nil {
				t.Fatal(err)
			}
			assertJSONEqual(t, rows, fixture.XLSX)
			for _, cell := range []string{"C1", "C2", "D2"} {
				if kind, err := book.GetCellType("Sheet1", cell); err != nil || kind != excelize.CellTypeInlineString {
					t.Fatalf("cell %s: got %v, %v, want inline text", cell, kind, err)
				}
			}
		})
	}
}

func TestExportActionPreservesATrailingEmptySpreadsheetRow(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction())
	for _, key := range []string{"number", "status", "items_count", "reference"} {
		fixture.State["columnMap."+key+".isEnabled"] = false
	}
	fixture.State["format"] = "xlsx"
	fixture.start(t, "export")
	fixture.process(t)
	book, err := excelize.OpenReader(strings.NewReader(fixture.download(t, "xlsx")))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := book.Close(); err != nil {
			t.Error(err)
		}
	})
	for index, row := range fixture.NotesOnly {
		cell := fmt.Sprintf("A%d", index+1)
		if kind, err := book.GetCellType("Sheet1", cell); err != nil || kind != excelize.CellTypeInlineString {
			t.Fatalf("cell %s: got %v, %v, want inline text", cell, kind, err)
		}
		if value, err := book.GetCellValue("Sheet1", cell); err != nil || value != row[0] {
			t.Fatalf("cell %s: got %q, %v, want %q", cell, value, err, row[0])
		}
	}
}

type exportColumns []*exports.ExportColumn

func (c exportColumns) Columns() []*exports.ExportColumn { return c }

func TestExportActionOnlyDisablesCSVProtectionForOptedOutDataCells(t *testing.T) {
	columns := exportColumns{
		exports.NewExportColumn("id"),
		exports.NewExportColumn("reference").State("+44 1234").PreventFormulaInjection(false),
		exports.NewExportColumn("number").Prefix("@").PreventFormulaInjection(false).PreventFormulaInjection(true),
		exports.NewExportColumn("notes").State("@support").PreventFormulaInjection(func(ctx *filament.Context) (bool, error) {
			record, err := ctx.Subject[exportOrder]()
			if err != nil {
				return false, err
			}

			return record.ID == 1, nil
		}),
	}
	fixture := newOrderExportFixture(t, exportOrders(), actions.NewExportAction().Exporter(columns))
	fixture.State["columnMap.reference.label"] = "=Reference"
	fixture.start(t, "export")
	fixture.process(t)
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, fixture.MachineCSV)
}

type scopedExporter[Context, Model any] struct{ exportColumns }

func (*scopedExporter[Context, Model]) ModifyQuery(_ Context, query *model.Builder[Model]) *model.Builder[Model] {
	return query.WhereEq("id", 2)
}

type invalidFormatsExporter struct{ orderExporter }

func (invalidFormatsExporter) Formats() []string { return []string{"csv"} }

func TestExportActionRejectsIncompatibleExporterHooksAtRegistration(t *testing.T) {
	for _, test := range []struct {
		name     string
		exporter exports.Exporter
		hook     string
	}{
		{"wrong model", &scopedExporter[*filament.Context, exportItem]{}, "ModifyQuery"},
		{"wrong context", &scopedExporter[context.Context, exportOrder]{}, "ModifyQuery"},
		{"pointer receiver on value", scopedExporter[*filament.Context, exportOrder]{}, "ModifyQuery"},
		{"wrong return type", invalidFormatsExporter{}, "Formats"},
	} {
		t.Run(test.name, func(t *testing.T) {
			action := actions.NewExportAction().Exporter(test.exporter)
			defer func() {
				if recovered := recover(); !strings.Contains(fmt.Sprint(recovered), test.hook) {
					t.Fatalf("got %v, want a registration error naming %s", recovered, test.hook)
				}
			}()
			filament.NewResource[exportOrder]().Actions(action)
		})
	}
}

func TestExportActionUsesTheExportersQueryForTheResourceModel(t *testing.T) {
	exporter := &scopedExporter[*filament.Context, exportOrder]{exportColumns{exports.NewExportColumn("number")}}
	orders := filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(tables.NewTextColumn("number")))
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(exporter).ColumnMapping(false).MaxRows(1))
	fixture.assertExport(t, [][]string{{"Number"}, {"C-02"}})
}

func TestExportActionReportsAnEmptySelectionOnTheColumnMap(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction())
	for path := range fixture.State {
		if strings.HasSuffix(path, ".isEnabled") {
			fixture.State[path] = false
		}
	}
	fixture.client.PostJSON(editPage, fixture.request("export")).AssertOK().
		AssertJSONPath("result.errors.columnMap", "Select at least one column.").AssertJSONMissingPath("result.errors.format")
	fixture.jobs.AssertNothingPushed()
}

func TestExportActionReportsMissingColumnsOnFormatWithoutThePicker(t *testing.T) {
	orders := filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(tables.NewTextColumn("number")))
	columns := exportColumns{exports.NewExportColumn("status")}
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false).EnableVisibleTableColumnsByDefault(true))
	fixture.Table = map[string]any{"component": "orders"}
	fixture.State = map[string]any{"format": "csv"}
	fixture.client.PostJSON(editPage, fixture.request("export")).AssertOK().
		AssertJSONPath("result.errors.format", "Select at least one column.")
	fixture.jobs.AssertNothingPushed()
}

func TestExportActionReappliesRelatedSearchAndExportsListsAndConditionalAggregates(t *testing.T) {
	second := func(_ *filament.Context, query *model.Builder[exportItem]) *model.Builder[exportItem] {
		return query.WhereEq("id", 2)
	}
	orders := filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(
		tables.NewTextColumn("items.id").Searchable(true),
		tables.NewTextColumn("matching").CountsWhere("items", second).Sortable(true),
	))
	columns := exportColumns{
		exports.NewExportColumn("items.id").Label("Items"),
		exports.NewExportColumn("matching").CountsWhere("items", second),
		exports.NewExportColumn("found").ExistsWhere("items", second),
		exports.NewExportColumn("total").SumWhere("items", "id", second),
		exports.NewExportColumn("mean").AvgWhere("items", "id", second),
		exports.NewExportColumn("low").MinWhere("items", "id", second),
		exports.NewExportColumn("high").MaxWhere("items", "id", second),
	}
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false))
	fixture.Table = map[string]any{"component": "orders", "search": "1", "sort": "matching", "direction": "desc"}
	fixture.State = map[string]any{"format": "csv"}
	fixture.start(t, "export")
	fixture.process(t)
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, [][]string{{"Items", "Matching", "Found", "Total", "Mean", "Low", "High"}, {"1, 2", "1", "1", "2", "2", "2", "2"}})
}

func TestExportActionWritesFalseAsZeroExceptInJSONLists(t *testing.T) {
	flags := []any{true, false, nil}
	columns := exportColumns{
		exports.NewExportColumn("found").Exists("items"),
		exports.NewExportColumn("prefixed").State(false).Prefix("is:"),
		exports.NewExportColumn("suffixed").State(false).Suffix("/1"),
		exports.NewExportColumn("limited").State(false).Limit(5).Words(1),
		exports.NewExportColumn("formatted").FormatStateUsing(func(*filament.Context, any) (bool, error) { return false, nil }).State("draft"),
		exports.NewExportColumn("list").State(flags),
		exports.NewExportColumn("json").State(flags).ListAsJSON(true),
	}
	orders := filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(tables.NewTextColumn("number")))
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false))
	fixture.assertExport(t, [][]string{
		{"Found", "Prefixed", "Suffixed", "Limited", "Formatted", "List", "Json"},
		{"0", "is:0", "0/1", "0", "0", "1, 0, ", "[true,false,null]"},
		{"0", "is:0", "0/1", "0", "0", "1, 0, ", "[true,false,null]"},
		{"1", "is:0", "0/1", "0", "0", "1, 0, ", "[true,false,null]"},
	})
}

func TestExportActionRequiresAnExplicitAggregateInsteadOfReadingTheStoredColumn(t *testing.T) {
	for _, test := range []struct {
		name   string
		column *exports.ExportColumn
		want   [][]string
	}{
		{"stored", exports.NewExportColumn("notes"), [][]string{{"Status"}, {"sent"}, {"draft"}, {"sent"}}},
		{"aggregate", exports.NewExportColumn("notes").Counts("items"), [][]string{{"Notes", "Status"}, {"0", "sent"}, {"0", "draft"}, {"2", "sent"}}},
		{"restricted source", exports.NewExportColumn("notes").Sum("items", "id"), [][]string{{"Status"}, {"sent"}, {"draft"}, {"sent"}}},
		{"undeclared source", exports.NewExportColumn("notes").Sum("items", "order_id"), [][]string{{"Notes", "Status"}, {"", "sent"}, {"", "draft"}, {"8", "sent"}}},
	} {
		t.Run(test.name, func(t *testing.T) {
			orders := filament.NewResource[exportOrder]().
				Attributes([]filament.ResourceAttribute{filament.NewAttribute("notes"), filament.NewAttribute("status"), filament.NewAttribute("items.id").Readable(false)}).
				Table(tables.NewTable().Columns(tables.NewTextColumn("notes").Counts("items"), tables.NewTextColumn("status")))
			columns := exportColumns{test.column, exports.NewExportColumn("status")}
			fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false))
			fixture.assertExport(t, test.want)
		})
	}
}

func TestExportActionChecksTheExplicitAttributeBeforeColumnCallbacks(t *testing.T) {
	orders := filament.NewResource[exportOrder]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("id"), filament.NewAttribute("status")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("status")))
	columns := exportColumns{
		exports.NewExportColumnFromAttribute(exportAttribute("id")).Label(func(*filament.Context) (string, error) {
			return "", errors.New("labelled an unreadable column")
		}),
		exports.NewExportColumn("status"),
	}
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false))
	fixture.assertExport(t, [][]string{{"Status"}, {"sent"}, {"draft"}, {"sent"}})
}

func TestExportActionOnlyUsesAnExplicitColumnAttributeCase(t *testing.T) {
	for _, test := range []struct {
		name   string
		column *exports.ExportColumn
		want   [][]string
	}{
		{"named column", exports.NewExportColumn("number"), [][]string{{"Number", "Status"}, {"B-03", "sent"}, {"C-02", "draft"}, {"A-01", "sent"}}},
		{"denied case", exports.NewExportColumnFromAttribute(exportAttribute("number")), [][]string{{"Status"}, {"sent"}, {"draft"}, {"sent"}}},
		{"named column with a row denial", exports.NewExportColumn("notes"), [][]string{{"Notes", "Status"}, {"hidden", "sent"}, {"draft", "draft"}, {"'=1+1", "sent"}}},
		{"case with a row denial", exports.NewExportColumnFromAttribute(exportAttribute("notes")), [][]string{{"Notes", "Status"}, {"", "sent"}, {"draft", "draft"}, {"'=1+1", "sent"}}},
	} {
		t.Run(test.name, func(t *testing.T) {
			orders := filament.NewResource[exportOrder]().
				Attributes([]filament.HasAttribute{exportAttribute("number"), exportAttribute("notes"), exportAttribute("status")}).
				Table(tables.NewTable().Columns(tables.NewTextColumn("status")))
			columns := exportColumns{test.column, exports.NewExportColumn("status")}
			fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false))
			fixture.assertExport(t, test.want)
		})
	}
}

func TestExportActionRespectsResourceAndGroupReadabilityAndListProjectionsForNamedColumns(t *testing.T) {
	orders := filament.NewResource[exportOrder]().
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("number").Readable(false),
			filament.NewAttributeGroup("private").Readable(false).Attributes(filament.NewAttribute("notes")),
			filament.NewAttribute("id"), filament.NewAttribute("status"),
		}).
		List(filament.NewRecordList().Only("number", "notes", "status")).
		Table(tables.NewTable().Columns(tables.NewTextColumn("status")))
	columns := exportColumns{exports.NewExportColumn("number"), exports.NewExportColumn("notes"), exports.NewExportColumn("id"), exports.NewExportColumn("status")}
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false))
	fixture.assertExport(t, [][]string{{"Status"}, {"sent"}, {"draft"}, {"sent"}})
}

func TestExportActionUsesRenderedTableColumnsForVisibleDefaults(t *testing.T) {
	for _, test := range []struct {
		name        string
		visibleOnly bool
		want        [][]string
	}{
		{"all available", false, [][]string{{"Number", "Status"}, {"B-03", "sent"}, {"C-02", "draft"}, {"A-01", "sent"}}},
		{"visible only", true, [][]string{{"Status"}, {"sent"}, {"draft"}, {"sent"}}},
	} {
		t.Run(test.name, func(t *testing.T) {
			orders := filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(
				tables.NewTextColumnFromAttribute(exportAttribute("number")), tables.NewTextColumn("status").State("Computed"),
			))
			columns := exportColumns{exports.NewExportColumn("number"), exports.NewExportColumn("status")}
			fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false).EnableVisibleTableColumnsByDefault(test.visibleOnly))
			fixture.assertExport(t, test.want)
		})
	}
}

func (f *exportFixture) assertExport(t *testing.T, want [][]string) {
	t.Helper()
	f.Table = map[string]any{"component": "orders"}
	f.State = map[string]any{"format": "csv"}
	f.start(t, "export")
	f.process(t)
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(f.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, want)
}

func TestExportActionReappliesGlobalAndColumnSearchesWhenWriting(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction().MaxRows(1))
	fixture.Table = map[string]any{"component": "orders", "search": " A-01 ", "columnSearches": map[string]string{"status": "sent"}}
	result := fixture.start(t, "export")
	if err := model.Create(fixture.client.Context(), &exportOrder{ID: 5, Number: "A-01", Status: "draft"}); err != nil {
		t.Fatal(err)
	}
	fixture.process(t)
	fixture.client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.data.rows", 1)
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, fixture.CSV[:2])
}

func TestExportBulkActionRechecksSearchAccessForRetainedKeysInTheWorker(t *testing.T) {
	allowed := true
	orders := filament.NewResource[exportOrder]().Table(tables.NewTable().DeselectAllRecordsWhenFiltered(false).Columns(
		tables.NewTextColumn("number").Searchable(func(context.Context) (bool, error) { return allowed, nil }),
		tables.NewTextColumn("status").Searchable(true),
	))
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(orderExporter{}))
	selection := fixture.client.PostJSON(editPage, call("orders", "getRecords", map[string]any{"search": "A-01", "selectAll": true}, nil)).
		AssertOK().AssertJSONPath("result.recordSelection.count", 1).JSON[selectionResponse]().Result.RecordSelection
	fixture.Table = map[string]any{"component": "orders", "selection": selection.Token}
	result := fixture.start(t, "exportSelected")
	allowed = false
	fixture.process(t)
	fixture.client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.outcome", "failure")
	fixture.client.AssertDatabaseCount("filament_notifications", 0)
}

func TestExportBulkActionFreezesKeysAndReadIdentifiersAfterExclusions(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction())
	client := fixture.client
	client.PostJSON(editPage, fixture.request("exportSelected")).AssertNotFound()
	fixture.Table["selection"] = strings.Repeat("x", 40)
	client.PostJSON(editPage, fixture.request("exportSelected")).AssertConflict()
	fixture.jobs.AssertNothingPushed()
	selection := client.PostJSON(editPage, call("orders", "getRecords", map[string]any{"selectAll": true}, nil)).AssertOK().AssertJSONPath("result.recordSelection.count", 3).JSON[selectionResponse]().Result.RecordSelection
	selection = client.PostJSON(editPage, call("orders", "getRecords", map[string]any{"selection": selection.Token, "deselect": []string{"1"}}, nil)).AssertOK().AssertJSONPath("result.recordSelection.excluded", 1).JSON[selectionResponse]().Result.RecordSelection
	fixture.Table = map[string]any{
		"component": "orders", "selection": selection.Token, "filters": map[string]any{"status": "draft"},
		"search": "C-02", "columnSearches": map[string]string{"status": "draft"},
	}
	result := fixture.start(t, "exportSelected")
	if _, err := db.Table("export_orders").WhereEq("id", 2).Update(client.Context(), db.Values{"number": "Changed"}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &exportOrder{ID: 5, Number: "New", Status: "sent"}); err != nil {
		t.Fatal(err)
	}
	fixture.process(t)
	client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.data.rows", 1)
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, fixture.CSV[:2])
}

func TestExportActionChecksTheLimitAtAcceptanceAndDuringWriting(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction().MaxRows(3))
	client := fixture.client
	table := fixture.Table
	fixture.Table = map[string]any{"component": "orders"}
	client.PostJSON(editPage, fixture.request("export")).AssertOK().AssertJSONPath("result.errors.format", "This file exceeds the row limit of 3.")
	fixture.jobs.AssertNothingPushed()
	fixture.Table = table
	result := fixture.start(t, "export")
	for _, id := range []int64{5, 6} {
		if err := model.Create(client.Context(), &exportOrder{ID: id, Number: "New", Status: "sent"}); err != nil {
			t.Fatal(err)
		}
	}
	fixture.process(t)
	client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.outcome", "failure")
	assertUploadFiles(t, client, "local")
	client.AssertDatabaseCount("filament_notifications", 0)
}

func TestExportActionKeepsQueryLimitsAndExportsUncheckedColumnsWithoutMapping(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction().ColumnMapping(false).MaxRows(1).
		ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[exportOrder]) *model.Builder[exportOrder] {
			return query.Limit(1)
		}))
	fixture.State = map[string]any{"format": "csv"}
	result := fixture.start(t, "export")
	fixture.process(t)
	fixture.client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.data.rows", 1)
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, [][]string{{"Number", "Order status", "Notes", "Items count", "Reference", "Id"}, {"a-01", "Shipped", "'=1+1", "2", "#4", "4"}})
}

type orderOptionsExporter struct{ exportColumns }

func (orderOptionsExporter) OptionsFormComponents() []filament.Component {
	return []filament.Component{forms.NewTextInput("order").Required(true)}
}

func TestExportActionKeepsNumericOverridesExactForTheQueryAndFormatting(t *testing.T) {
	const id int64 = 9007199254740993
	exporter := orderOptionsExporter{exportColumns{
		exports.NewExportColumn("number").FormatStateUsing(func(ctx *filament.Context, state any) (string, error) {
			return fmt.Sprintf("%s (#%s)", state, ctx.ExportOptions()["order"].(json.Number).String()), nil
		}),
	}}
	var queried []int64
	action := actions.NewExportAction().Exporter(exporter).ColumnMapping(false).MaxRows(1).
		Options(map[string]any{"order": id}).
		ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[exportOrder]) *model.Builder[exportOrder] {
			order, err := ctx.ExportOptions()["order"].(json.Number).Int64()
			if err != nil {
				t.Error(err)
			}
			queried = append(queried, order)

			return query.WhereEq("id", order)
		})
	orders := filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(tables.NewTextColumn("number")))
	fixture := newOrderExportFixture(t, orders, action)
	if err := model.Create(fixture.client.Context(), &exportOrder{ID: id, Number: "E-05"}); err != nil {
		t.Fatal(err)
	}
	fixture.Table = map[string]any{"component": "orders"}
	fixture.State = map[string]any{"format": "csv", "order": "1"}
	fixture.start(t, "export")
	assertJSONEqual(t, queried, []int64{id})
	fixture.process(t)
	assertJSONEqual(t, queried, []int64{id, id})
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, [][]string{{"Number"}, {"E-05 (#9007199254740993)"}})
}

func TestProcessFileScopesStandaloneExportsToTheRequestingTenant(t *testing.T) {
	export := actions.NewExportAction().Model[tenantProject]().Exporter(exportColumns{exports.NewExportColumn("id")}).ColumnMapping(false).
		ModifyQueryUsing(func(ctx *filament.Context, records *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			if count, err := records.Count(ctx); err != nil || count != 2 {
				t.Fatalf("expected the two northern projects before the modifier, got %v, %v", count, err)
			}

			return records.OrWhereEq("id", 12)
		})
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Tenant[organization]().TenantSlugAttribute("slug").
		ScopeModelToTenant[tenantProject]().DatabaseNotifications(true).Pages(filament.NewPage("projects").Content(filament.NewSchema(export)))
	client := newClient(t, panel).ActingAs(&panelUser{ID: 1})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("panel_users").Insert(client.Context(), db.Values{"id": 1, "name": "Alex", "email": "alex@example.com", "password": "unused"}); err != nil {
		t.Fatal(err)
	}
	fixture := &exportFixture{client: client, jobs: queuetest.New(client), State: map[string]any{"format": "csv"}}
	north := client.Get("/admin/north/projects").AssertOK().Prop[string]("page.methodsUrl")
	south := client.Get("/admin/south/projects").AssertOK().Prop[string]("page.methodsUrl")
	response := client.PostJSON(north, fixture.request("export")).AssertOK().AssertJSONPath("result.outcome", "accepted")
	result := call("export", "actionResult", map[string]any{"requestId": response.JSON[map[string]any]()["result"].(map[string]any)["requestId"]}, nil)
	fixture.process(t)
	client.PostJSON(north, result).AssertOK().AssertJSONPath("result.data.rows", 2)
	client.PostJSON(south, result).AssertNotFound()
	link := fixture.downloadLink(t, "/admin/north/projects")
	client.Get(strings.Replace(link, "/north/", "/south/", 1)).AssertNotFound()
	body := client.Get(link).AssertOK().AssertDownload("tenant-projects.csv").Body
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(body, "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, [][]string{{"Id"}, {"11"}, {"13"}})
}

func TestProcessFileRestoresTheOriginalTenantPageQueryForTheWorkerAndDownload(t *testing.T) {
	const query = "project=13&label=two%20words&archived=&label=other"
	const path = "/admin/north/projects?" + query
	action := actions.NewExportAction().Exporter(exportColumns{exports.NewExportColumn("id")}).ColumnMapping(false).
		ModifyQueryUsing(func(ctx *filament.Context, records *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return records.WhereEq("id", ctx.Request().URL.Query().Get("project"))
		})
	projects := filament.NewResource[tenantProject]().Slug("projects").Actions(action).
		Table(tables.NewTable().Columns(tables.NewTextColumn("id")))
	export, err := actions.Lookup(projects, "export")
	if err != nil {
		t.Fatal(err)
	}
	allowed := true
	page := filament.NewPage("projects").AuthorizeAccess(func(ctx *filament.Context) error {
		request := ctx.Request()

		return auth.Allow(allowed && request.URL.RawQuery == query && request.PathValue("tenant") == "north" && filament.Tenant[organization](ctx).ID == 1)
	}).Content(filament.NewSchema(projects.GetTable().ToolbarActions(export)))
	panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Tenant[organization]().TenantSlugAttribute("slug").
		DatabaseNotifications(true).Resources(projects).Pages(page)
	client := newClient(t, panel).ActingAs(&panelUser{ID: 1})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("panel_users").Insert(client.Context(), db.Values{"id": 1, "name": "Alex", "email": "alex@example.com", "password": "unused"}); err != nil {
		t.Fatal(err)
	}
	fixture := &exportFixture{client: client, jobs: queuetest.New(client), Table: map[string]any{"component": "projects"}, State: map[string]any{"format": "csv"}}
	methods := client.Get(path).AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(methods, fixture.request("export")).AssertOK().AssertJSONPath("result.outcome", "accepted")
	fixture.process(t)
	link := fixture.downloadLink(t, path)
	client.Get(strings.Replace(link, "/north/", "/south/", 1)).AssertNotFound()
	body := client.Get(link + "&project=11").AssertOK().AssertDownload("tenant-projects.csv").Body
	rows, err := csv.NewReader(strings.NewReader(strings.TrimPrefix(body, "\ufeff"))).ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows, [][]string{{"Id"}, {"13"}})
	allowed = false
	client.Get(link).AssertNotFound()
}

func TestProcessFileDoesNotPublishAfterRevocationOrToAnUnsafeLocation(t *testing.T) {
	for _, test := range []struct {
		name   string
		action *actions.Action
		revoke bool
	}{
		{"revoked requester", actions.NewExportAction(), true},
		{"public disk", actions.NewExportAction().FileDisk("public"), false},
		{"unsafe name", actions.NewExportAction().FileName("../report"), false},
		{"invalid delimiter", actions.NewExportAction().CSVDelimiter("||"), false},
	} {
		t.Run(test.name, func(t *testing.T) {
			fixture := newExportFixture(t, test.action)
			result := fixture.start(t, "export")
			if test.revoke {
				if _, err := db.Table("project_users").WhereEq("id", 7).Update(fixture.client.Context(), db.Values{"editor": false}); err != nil {
					t.Fatal(err)
				}
			}
			fixture.process(t)
			fixture.client.PostJSON(editPage, result).AssertOK().AssertJSONPath("result.outcome", "failure")
			fixture.client.AssertDatabaseCount("filament_notifications", 0)
			assertUploadFiles(t, fixture.client, "local")
			assertUploadFiles(t, fixture.client, "public")
		})
	}
}

func TestSpreadsheetEscapesFinalHeadingsAndValuesButKeepsSignedNumbers(t *testing.T) {
	fixture := newExportFixture(t, actions.NewExportAction().CSVDelimiter(";"))
	for key, heading := range map[string]string{"number": "=Title", "status": "+42", "notes": "-3.14", "items_count": "-1.5e+3", "reference": "a;\"b"} {
		fixture.State["columnMap."+key+".label"] = heading
	}
	for index, value := range []string{"\t5", "\n5", "\r5", "  =5", "\ufeff=5", "-2+3", "+44 123", "＠name"} {
		if err := model.Create(fixture.client.Context(), &exportOrder{ID: int64(5 + index), Number: fmt.Sprintf("E-%d", index), Status: "sent", Notes: value}); err != nil {
			t.Fatal(err)
		}
	}
	fixture.start(t, "export")
	fixture.process(t)
	reader := csv.NewReader(strings.NewReader(strings.TrimPrefix(fixture.download(t, "csv"), "\ufeff")))
	reader.Comma = ';'
	rows, err := reader.ReadAll()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, rows[0], []string{"'=Title", "+42", "-3.14", "-1.5e+3", "a;\"b"})
	var notes []string
	for _, row := range rows[3:] {
		notes = append(notes, row[2])
	}
	assertJSONEqual(t, notes, []string{"'\t5", "'\n5", "'\r5", "'  =5", "'\ufeff=5", "'-2+3", "'+44 123", "'＠name"})
}
