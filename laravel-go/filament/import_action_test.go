package filament_test

import (
	"context"
	"encoding/csv"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/queuetest"
	"go.laravel.com/schema"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/webtest"
)

type importProduct struct {
	ID, Stock                int64
	SKU, Secret, Description string
	SponsorID                *int64
	Sponsor                  *organization   `model:"belongs_to"`
	Organizations            []organization  `model:"belongs_to_many"`
	Projects                 []tenantProject `model:"belongs_to_many"`
}

var importMigration = db.Migration{Name: "2026_12_30_000001_create_import_test_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "import_products", func(table *schema.Blueprint) {
		table.ID()
		table.String("sku").Unique()
		table.BigInteger("stock")
		table.String("secret")
		table.String("description")
		table.BigInteger("sponsor_id").Nullable()
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "import_product_organization", func(table *schema.Blueprint) {
		table.BigInteger("import_product_id")
		table.BigInteger("organization_id")
		table.String("note").Default("")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "import_product_tenant_project", func(table *schema.Blueprint) {
		table.BigInteger("import_product_id")
		table.BigInteger("tenant_project_id")
	})
}}

type productImporter struct{}

var _ imports.Importer[importProduct] = productImporter{}

func (productImporter) Model() importProduct { return importProduct{} }

func (productImporter) Columns() []*imports.ImportColumn {
	return []*imports.ImportColumn{
		imports.NewImportColumn("sku").Guesses([]string{"ITEM_code"}).RequiredMapping(true).Example("=sample"),
		imports.NewImportColumn("stock").Guesses([]string{"units"}).Integer(true).RequiredMappingForNewRecordsOnly(true).Rules([]validation.Rule{rule.Integer, rule.Min(0)}),
		imports.NewImportColumn("secret").Guesses([]string{"PIN"}).Sensitive(true),
		imports.NewImportColumn("description").Rules([]validation.Rule{rule.Required}),
		imports.NewImportColumn("sponsor").Relationship[importProduct, organization]("sponsor").RelationshipResolveUsing([]string{"slug"}),
		imports.NewImportColumn("organizations").Multiple("|").Relationship[importProduct, organization]("organizations"),
	}
}

func (productImporter) ResolveRecord(ctx *filament.Context, query *model.Builder[importProduct]) (imports.Resolution[importProduct], error) {
	switch ctx.ImportData()["sku"] {
	case "D":
		return imports.Skip[importProduct](), nil
	case "A":
		record, err := query.WhereEq("sku", "A").First(ctx)
		record.Description = "discard resolver changes"

		return imports.Update(record), err
	}

	return imports.Create[importProduct](), nil
}

func (productImporter) BeforeCreate(ctx *filament.Context) error {
	record, err := ctx.Subject[importProduct]()
	if err == nil && record.SKU == "F" {
		record.SKU = "A"
	}

	return err
}

func (productImporter) AfterSave(ctx *filament.Context) error {
	if ctx.ImportData()["sku"] == "E" {
		original := ctx.OriginalImportData()
		if secret, ok := original["Manual"]; ok {
			return imports.RowImportFailed("=rejected " + secret)
		}
		if original["=note"] != "after save" || ctx.ImportData()["=note"] != nil {
			return imports.RowImportFailed("expected unmapped cells only in the original row")
		}

		return imports.RowImportFailed("=rejected " + original["Secret"])
	}

	return nil
}

func (productImporter) ModifyCompletedNotification(notification *filament.Notification, rows, failed, skipped int) {
	if failed > 0 {
		message, err := json.Marshal(notification)
		if err != nil || !strings.Contains(string(message), "filament-files/download") {
			return
		}
	}
	notification.Title(fmt.Sprintf("%d imported, %d failed, %d skipped", rows, failed, skipped))
}

type importCases struct {
	CSV, Outcome       string
	Mapping            map[string]any
	ChunkSize, MaxRows int
	Counts, Stock      map[string]int
	Failed, Invalid    []string
}

func importFixture(t *testing.T, action *actions.Action) (*laraveltest.Client, *queuetest.Fake, importCases) {
	t.Helper()
	return importFixtureWith(t, action, productImporter{})
}

func importFixtureWith(t *testing.T, action *actions.Action, importer imports.Importer[importProduct]) (*laraveltest.Client, *queuetest.Fake, importCases) {
	t.Helper()
	raw, err := os.ReadFile("../../conformance/imports.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases importCases
	if err := json.Unmarshal(raw, &cases); err != nil {
		t.Fatal(err)
	}
	action.Importer(importer).ChunkSize(cases.ChunkSize).MaxRows(func(*filament.Context) (int, error) { return cases.MaxRows, nil })
	page := filament.NewPage("edit").Content(filament.NewSchema(action))
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[projectUser](func(user *projectUser) bool { return user.Editor }).DatabaseNotifications(true).Pages(page)).ActingAs(&projectUser{ID: 7, Editor: true})
	if err := db.Table("project_users").Insert(client.Context(), db.Values{"id": 7, "organization_id": 1, "editor": true}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &importProduct{SKU: "A", Description: "keep"}); err != nil {
		t.Fatal(err)
	}

	return client, queuetest.New(client), cases
}

func importRequest(client *laraveltest.Client, path, component, contents string, mapping map[string]any) map[string]any {
	file := uploadFile(client, path, component, webtest.File{Field: "file", Name: "items.csv", Content: []byte(contents)}).AssertCreated().JSON[filament.UploadFile]()
	state := map[string]any{"file": map[string]any{"reference": file.Reference, "name": "items.csv"}}
	for name, header := range mapping {
		state["columnMap."+name] = header
	}

	return call(component, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, state)}, nil)
}

func runImport(t *testing.T, client *laraveltest.Client, jobs *queuetest.Fake, path string, request map[string]any, before func()) *webtest.Response {
	t.Helper()
	response := client.PostJSON(path, request).AssertOK().AssertJSONPath("result.outcome", "accepted")
	result := response.JSON[map[string]any]()["result"].(map[string]any)
	if before != nil {
		before()
	}
	pushed := jobs.Pushed[interface{ Handle(context.Context) error }]()
	if len(pushed) != 1 {
		t.Fatalf("got %d jobs, want 1", len(pushed))
	}
	for range 2 {
		if err := pushed[0].Job.Handle(auth.WithUser(client.Context(), &projectUser{ID: 99})); err != nil {
			t.Fatal(err)
		}
	}

	return client.PostJSON(path, call(request["component"].(string), "actionResult", map[string]any{"requestId": result["requestId"]}, nil))
}

func failedImports(t *testing.T, client *laraveltest.Client, title, fileName string) [][]string {
	t.Helper()
	client.AssertDatabaseCount("filament_notifications", 1)
	scope := client.Get(editPage).AssertOK().Prop[string]("panel.databaseNotifications.scope")
	var link string
	client.PostJSON(editPage, call("filament:databaseNotifications", "getNotifications", map[string]any{"scope": scope, "page": 1}, nil)).AssertOK().
		AssertJSONPath("result.items.0.content.title", title).AssertJSONPathWhere("result.items.0.content.body.html", func(body string) bool {
		_, rest, ok := strings.Cut(body, `href="`)
		link, _, _ = strings.Cut(rest, `"`)

		return ok && link != ""
	})
	client.ActingAs(&projectUser{ID: 8, Editor: true}).Get(link).AssertNotFound()
	body := client.Get(link).AssertOK().AssertDownload(fileName).Body
	reader := csv.NewReader(strings.NewReader(strings.TrimPrefix(body, "\ufeff")))
	reader.FieldsPerRecord = -1
	rows, err := reader.ReadAll()
	if err != nil {
		t.Fatal(err)
	}

	return rows
}

func TestImportActionProcessesTheSharedRowsOnceAndRollsBackEachFailure(t *testing.T) {
	client, jobs, cases := importFixture(t, actions.NewImportAction())
	client.PostJSON(editPage, call("import", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.uploadTarget", "import").AssertJSONPath("result.schema.0.schema.0.props.withFileNames", true).
		AssertJSONPathWhere("result.schema.0.schema.0.props.exampleCsv", func(value string) bool { return strings.Contains(value, "'=sample") })
	request := importRequest(client, editPage, "import", cases.CSV, cases.Mapping)
	result := runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.outcome", cases.Outcome)
	for name, count := range cases.Counts {
		result.AssertJSONPath("result.data."+name, count)
	}
	client.AssertDatabaseCount("import_products", len(cases.Stock))
	for sku, stock := range cases.Stock {
		client.AssertDatabaseHas("import_products", db.Values{"sku": sku, "stock": stock})
	}
	client.AssertDatabaseHas("import_products", db.Values{"sku": "A", "description": "keep"})
	rows := failedImports(t, client, "3 imported, 6 failed, 1 skipped", "failed-rows.csv")
	assertJSONEqual(t, rows[0], []string{"Item Code", "Units", "'=note", "error"})
	if len(rows) != len(cases.Failed)+1 || rows[1][2] != "'=1+2" || rows[2][3] != "'=rejected ***" || strings.Contains(fmt.Sprint(rows), "private") || strings.Contains(fmt.Sprint(rows), "old") {
		t.Fatalf("unexpected failures: %v", rows)
	}
	for index, sku := range cases.Failed {
		if rows[index+1][0] != sku {
			t.Fatalf("unexpected failure order: %v", rows)
		}
	}
}

func TestImportActionRejectsAChangedImporterAtTheSameMount(t *testing.T) {
	type replacement struct{ productImporter }
	action := actions.NewImportAction()
	client, jobs, cases := importFixture(t, action)
	request := importRequest(client, editPage, "import", cases.CSV, cases.Mapping)
	runImport(t, client, jobs, editPage, request, func() {
		action.Importer(replacement{})
	}).AssertNotFound()
	client.AssertDatabaseHas("filament_action_receipts", db.Values{"outcome": "failure"}).
		AssertDatabaseCount("filament_notifications", 0).AssertDatabaseCount("import_products", 1)
}

func TestImportActionInheritsResourcePoliciesWithoutRegistration(t *testing.T) {
	allowed := true
	products := filament.NewResource[importProduct]().Slug("products").
		AuthorizeCreateUsing(func(context.Context) error { return auth.Allow(allowed) }).
		Pages(map[string]*filament.Page{"index": filament.NewResourcePage("/").Content(filament.NewSchema(
			actions.NewImportAction().Importer(productImporter{}),
		))})
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[projectUser](true).DatabaseNotifications(true).Resources(products)).ActingAs(&projectUser{ID: 7})
	if err := db.Table("project_users").Insert(client.Context(), db.Values{"id": 7, "organization_id": 1, "editor": true}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &importProduct{SKU: "A", Description: "original"}); err != nil {
		t.Fatal(err)
	}
	jobs := queuetest.New(client)
	const path = "/admin/products"
	request := importRequest(client, path, "import", "SKU,Stock,Description\nA,2,Updated\nB,3,New\n", map[string]any{"sku": "SKU", "stock": "Stock", "description": "Description"})
	runImport(t, client, jobs, path, request, func() { allowed = false }).AssertOK().
		AssertJSONPath("result.data.rows", 1).AssertJSONPath("result.data.failed", 1)
	client.AssertDatabaseHas("import_products", db.Values{"sku": "A", "description": "Updated"}).AssertDatabaseMissing("import_products", db.Values{"sku": "B"})
}

func TestImportActionRedactsSensitiveGuessesAndTheManualMappingButNotRepeatedErrors(t *testing.T) {
	for _, test := range []struct{ locale, heading, message, fileName string }{
		{"en", "error", "The row could not be saved.", "failed-rows.csv"},
		{"ar", "الخطأ", "تعذر حفظ الصف.", "الصفوف-الفاشلة.csv"},
	} {
		t.Run(test.locale, func(t *testing.T) {
			client, jobs, _ := importFixture(t, actions.NewImportAction().HeaderOffset(1))
			client = client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, test.locale) })
			client.PostJSON(editPage, call("import", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
				AssertJSONPathWhere("result.schema.0.schema.0.props.exampleCsv", func(value string) bool { return strings.HasPrefix(value, "\ufeff-\nsku,stock,") })
			contents := fmt.Sprintf("\ufeffPreamble\nSKU;PIN;Secret;%s;Manual;Units\nE;123;hidden;old;password;5\nF;123;hidden;%s;password;6\n", test.heading, test.message)
			request := importRequest(client, editPage, "import", contents, map[string]any{"sku": "SKU", "stock": "Units", "secret": "Manual"})
			runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.outcome", "failure")
			assertJSONEqual(t, failedImports(t, client, "0 imported, 2 failed, 0 skipped", test.fileName), [][]string{
				{"-"}, {"SKU", "Units", test.heading}, {"E", "5", "'=rejected ***"}, {"F", "6", test.message},
			})
		})
	}
}

type lateFailureImporter struct {
	productImporter
	committed *bool
}

func (i lateFailureImporter) AfterSave(ctx *filament.Context) error {
	return db.AfterCommit(ctx, func(context.Context) error {
		*i.committed = true
		return filament.ErrActionFailed
	})
}

func TestImportActionKeepsTheFailureReportWhenAnAfterCommitCallbackFails(t *testing.T) {
	var committed bool
	client, jobs, _ := importFixtureWith(t, actions.NewImportAction(), lateFailureImporter{committed: &committed})
	request := importRequest(client, editPage, "import", "SKU,Units\nA,3\nB,-1\n", map[string]any{"sku": "SKU", "stock": "Units"})
	runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.outcome", "partialSuccess")
	if !committed {
		t.Fatal("expected the callback to run after committing the import")
	}
	client.AssertDatabaseHas("import_products", db.Values{"sku": "A", "stock": 3})
	rows := failedImports(t, client, "1 imported, 1 failed, 0 skipped", "failed-rows.csv")
	if len(rows) != 2 || rows[1][0] != "B" {
		t.Fatalf("unexpected failure report: %v", rows)
	}
}

func TestImportActionBoundsTheHeaderOffsetByTheUploadLimit(t *testing.T) {
	offset := 1023
	action := actions.NewImportAction().HeaderOffset(func(*filament.Context) (int, error) { return offset, nil })
	action.UploadPolicy().MaxSize(2)
	client, jobs, _ := importFixture(t, action)
	prepare := call("import", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON(editPage, prepare).AssertOK().AssertJSONPathWhere("result.schema.0.schema.0.props.exampleCsv", func(value string) bool {
		return strings.HasPrefix(value, "\ufeff"+strings.Repeat("-\n", offset)+"sku,stock,")
	})
	offset++
	client.PostJSON(editPage, prepare).AssertStatus(500)
	jobs.AssertNothingPushed()
}

func TestImportActionReloadsPanelAccessBeforeWriting(t *testing.T) {
	client, jobs, cases := importFixture(t, actions.NewImportAction())
	request := importRequest(client, editPage, "import", cases.CSV, cases.Mapping)
	runImport(t, client, jobs, editPage, request, func() {
		if _, err := db.Table("project_users").WhereEq("id", 7).Update(client.Context(), db.Values{"editor": false}); err != nil {
			t.Fatal(err)
		}
	}).AssertOK().AssertJSONPath("result.outcome", "failure")
	client.AssertDatabaseCount("filament_notifications", 0)
	client.AssertDatabaseCount("import_products", 1)
	client.AssertDatabaseHas("import_products", db.Values{"sku": "A", "stock": 0})
}

func TestImportActionRejectsMalformedOrOversizedFilesAndUnmappedColumnsBeforeDispatch(t *testing.T) {
	client, jobs, cases := importFixture(t, actions.NewImportAction())
	for _, contents := range append(cases.Invalid, cases.CSV+"H,old,10,p,create\n", "0,Units\nA,5\n") {
		request := importRequest(client, editPage, "import", contents, map[string]any{"sku": "Item Code", "stock": "Units"})
		client.PostJSON(editPage, request).AssertOK().AssertJSONPathWhere("result.errors", func(errors map[string]any) bool { return len(errors) > 0 })
	}
	jobs.AssertNothingPushed()
}

func TestImportActionGuessesNormalizedHeadingsAndClearsUnmatchedFields(t *testing.T) {
	client, jobs, _ := importFixture(t, actions.NewImportAction())
	file := uploadFile(client, editPage, "import", webtest.File{Field: "file", Name: "items.csv", Content: []byte("0|Item Code|Units\nother|A|5\n")}).AssertCreated().JSON[filament.UploadFile]()
	change := call("form", "afterStateUpdated", map[string]any{}, map[string]any{
		"file": map[string]any{"reference": file.Reference, "name": "items.csv"}, "columnMap.description": "0",
	})
	change["updated"] = []string{"file"}
	response := client.PostJSON(editPage, call("import", "surface", map[string]any{"surface": "modal", "key": "modal", "request": change}, nil)).AssertOK()
	response.AssertJSONPathWhere("result.state", func(state map[string]any) bool {
		description, cleared := state["columnMap.description"]
		return state["columnMap.sku"] == "Item Code" && state["columnMap.stock"] == "Units" && cleared && description == nil
	})
	jobs.AssertNothingPushed()
}

type optionsImporter struct{}

func (optionsImporter) Model() importProduct { return importProduct{} }

func (optionsImporter) OptionsFormComponents() []filament.Component {
	return []filament.Component{forms.NewTextInput("prefix").Required(true), forms.NewTextInput("description")}
}

func (optionsImporter) Columns() []*imports.ImportColumn {
	return []*imports.ImportColumn{
		imports.NewImportColumn("sku").CastStateUsing(func(ctx *filament.Context, value any) (any, error) {
			return fmt.Sprint(ctx.ImportOptions()["prefix"], value), nil
		}),
	}
}

func (optionsImporter) BeforeCreate(ctx *filament.Context) error {
	record, err := ctx.Subject[importProduct]()
	if err != nil {
		return err
	}
	record.Description = fmt.Sprint(ctx.ImportOptions()["description"])

	return nil
}

func TestImportActionDefaultsToCreatingWithValidatedOptionsAndServerOverrides(t *testing.T) {
	action := actions.NewImportAction().CSVDelimiter(func(*filament.Context) (string, error) { return ":", nil }).
		Options(func(*filament.Context) (map[string]any, error) { return map[string]any{"prefix": "new-"}, nil })
	client, jobs, _ := importFixtureWith(t, action, optionsImporter{})
	request := importRequest(client, editPage, "import", "SKU:Other\nA:unused\n", map[string]any{"sku": "SKU"})
	client.PostJSON(editPage, request).AssertOK().AssertJSONPathWhere("result.errors.prefix", func(message string) bool { return message != "" })
	jobs.AssertNothingPushed()
	state := request["arguments"].(map[string]any)["request"].(map[string]any)["state"].(map[string]any)
	state["prefix"], state["description"] = "untrusted-", "submitted"
	runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.outcome", "success")
	client.AssertDatabaseHas("import_products", db.Values{"sku": "new-A", "description": "submitted"})
}

func TestImportActionAppendsMissingLinksWithoutReplacingExistingPivotData(t *testing.T) {
	client, jobs, _ := importFixture(t, actions.NewImportAction())
	seedTenants(t, client)
	product, err := model.Query[importProduct]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	link := db.Values{"import_product_id": product.ID, "organization_id": 1, "note": "keep"}
	if err := db.Table("import_product_organization").Insert(client.Context(), link); err != nil {
		t.Fatal(err)
	}
	// Both 01 and 1 match the same existing key under database equality.
	request := importRequest(client, editPage, "import", "SKU,Sponsor,Members\nA,north,01|1|2|2\nA,south,1|2\nA,west,1|99\n", map[string]any{"sku": "SKU", "sponsor": "Sponsor", "organizations": "Members"})
	runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.data.rows", 2).AssertJSONPath("result.data.failed", 1)
	client.AssertDatabaseHas("import_products", db.Values{"sku": "A", "sponsor_id": 2})
	client.AssertDatabaseCount("import_product_organization", 2)
	client.AssertDatabaseHas("import_product_organization", link)
	client.AssertDatabaseHas("import_product_organization", db.Values{"import_product_id": product.ID, "organization_id": 2})
}

type importDescription struct{}

func (importDescription) Attribute() *filament.Attribute {
	return filament.NewAttribute("description").RulesWhen([]validation.Rule{rule.Required}, func(ctx *filament.Context) (bool, error) {
		return ctx.Get("stock") == int64(2), nil
	})
}

type conditionalImporter struct{ productImporter }

func (conditionalImporter) Columns() []*imports.ImportColumn {
	return []*imports.ImportColumn{
		imports.NewImportColumn("sku").Enum([]filament.SelectOption{{Value: "enabled"}, {Value: "disabled", Disabled: true}, {Value: "needs-description"}}),
		imports.NewImportColumn("stock").Integer(true),
		imports.NewImportColumnFromAttribute(importDescription{}),
	}
}

func (conditionalImporter) BeforeValidate(ctx *filament.Context) error {
	ctx.ImportData()["stock"] = ctx.ImportData()["stock"].(int64) + 1
	return nil
}

func TestImportActionUsesCurrentCastStateForAttributeRulesAndOnlyEnabledEnumOptions(t *testing.T) {
	client, jobs, _ := importFixtureWith(t, actions.NewImportAction(), conditionalImporter{})
	client.PostJSON(editPage, call("import", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.exampleCsv", "\ufeffsku,stock,description\nenabled,,\nneeds-description,,\n")
	request := importRequest(client, editPage, "import", "SKU,Units,Details\nenabled,0,ok\ndisabled,0,ok\nneeds-description,1,\n", map[string]any{"sku": "SKU", "stock": "Units", "description": "Details"})
	runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.data.rows", 1).AssertJSONPath("result.data.failed", 2)
	client.AssertDatabaseHas("import_products", db.Values{"sku": "enabled", "stock": 1})
	rows := failedImports(t, client, "1 imported, 2 failed, 0 skipped", "failed-rows.csv")
	if !strings.Contains(rows[2][3], "required") {
		t.Fatalf("expected the conditional validation error, got %v", rows)
	}
}

type relationshipImporter struct {
	productImporter
	lookups      *[]string
	ignoreBlank  bool
	rules        []validation.Rule
	saveProjects func(*filament.Context, any) error
}

func (i relationshipImporter) Columns() []*imports.ImportColumn {
	return []*imports.ImportColumn{
		imports.NewImportColumn("sku"),
		imports.NewImportColumn("sponsor").IgnoreBlankState(i.ignoreBlank).Rules(i.rules).Relationship[importProduct, organization]("sponsor").RelationshipResolveUsing(func(_ *filament.Context, value any) (any, error) {
			*i.lookups = append(*i.lookups, fmt.Sprint(value))
			if value == nil {
				return organization{ID: 2}, nil
			}
			if value == "1" {
				return (*organization)(nil), nil
			}

			return "slug", nil
		}),
		imports.NewImportColumn("projects").Multiple("|").IgnoreBlankState(i.ignoreBlank).Relationship[importProduct, tenantProject]("projects").RelationshipResolveUsing(func(_ *filament.Context, value any) (any, error) {
			*i.lookups = append(*i.lookups, fmt.Sprint(value))
			if len(value.([]any)) == 0 {
				return "name", nil
			}
			switch value.([]any)[0] {
			case "11":
				return []tenantProject(nil), nil
			case "custom":
				return []tenantProject{{ID: 11}}, nil
			}

			return "name", nil
		}).SaveRelationshipsUsing(i.saveProjects),
	}
}

func (relationshipImporter) BeforeFill(ctx *filament.Context) error {
	if ctx.ImportData()["sponsor"] == "north" {
		ctx.ImportData()["sponsor"] = "south"
	}

	return nil
}

func (relationshipImporter) BeforeSave(ctx *filament.Context) error {
	values, _ := ctx.ImportData()["projects"].([]any)
	if len(values) > 0 && values[0] == "single" {
		values[0] = "duplicate"
	}
	if len(values) > 0 && values[0] == "clear" {
		ctx.ImportData()["projects"] = []any{}
	}

	return nil
}

func TestImportActionRechecksIgnoredBlanksBeforeCustomRelationshipSaves(t *testing.T) {
	var lookups, saves []string
	client, jobs, _ := importFixtureWith(t, actions.NewImportAction(), relationshipImporter{
		lookups: &lookups, ignoreBlank: true,
		saveProjects: func(_ *filament.Context, value any) error {
			saves = append(saves, fmt.Sprint(value))
			return nil
		},
	})
	if err := db.Table("tenant_projects").Insert(client.Context(), db.Values{"id": 11, "name": "clear"}, db.Values{"id": 12, "name": "keep"}); err != nil {
		t.Fatal(err)
	}
	request := importRequest(client, editPage, "import", "SKU,Projects\nA,clear\nA,keep\n", map[string]any{"sku": "SKU", "projects": "Projects"})
	runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.data.rows", 2)
	assertJSONEqual(t, lookups, []string{"[clear]", "[keep]"})
	assertJSONEqual(t, saves, []string{"[keep]"})
}

func TestImportActionIgnoresBlankRelationshipLookupsWithoutBypassingValidation(t *testing.T) {
	for _, test := range []struct {
		name        string
		ignoreBlank bool
		rules       []validation.Rule
		lookups     []string
		rows        int
		sponsor     int64
	}{
		{"ignored", true, nil, nil, 1, 1},
		{"required", true, []validation.Rule{rule.Required}, nil, 0, 1},
		{"fallback", false, nil, []string{"<nil>"}, 1, 2},
	} {
		t.Run(test.name, func(t *testing.T) {
			var lookups []string
			client, jobs, _ := importFixtureWith(t, actions.NewImportAction(), relationshipImporter{lookups: &lookups, ignoreBlank: test.ignoreBlank, rules: test.rules})
			seedTenants(t, client)
			if _, err := db.Table("import_products").WhereEq("sku", "A").Update(client.Context(), db.Values{"sponsor_id": 1}); err != nil {
				t.Fatal(err)
			}
			request := importRequest(client, editPage, "import", "SKU,Sponsor\nA,\n", map[string]any{"sku": "SKU", "sponsor": "Sponsor"})
			runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.data.rows", test.rows).AssertJSONPath("result.data.failed", 1-test.rows)
			assertJSONEqual(t, lookups, test.lookups)
			client.AssertDatabaseHas("import_products", db.Values{"sku": "A", "sponsor_id": test.sponsor})
		})
	}
}

func TestImportActionResolvesAllMatchesPerValueAndRefreshesOnlyChangedRelationships(t *testing.T) {
	var lookups []string
	client, jobs, _ := importFixtureWith(t, actions.NewImportAction(), relationshipImporter{lookups: &lookups})
	seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), db.Values{"id": 11, "name": "duplicate"}, db.Values{"id": 12, "name": "duplicate"}, db.Values{"id": 13, "name": "single"}); err != nil {
		t.Fatal(err)
	}
	request := importRequest(client, editPage, "import", "SKU,Sponsor,Projects\nA,north,single\nA,west,duplicate|missing\nA,west,custom|other\nA,west,11\nA,1,single\n", map[string]any{"sku": "SKU", "sponsor": "Sponsor", "projects": "Projects"})
	runImport(t, client, jobs, editPage, request, nil).AssertOK().AssertJSONPath("result.data.rows", 1).AssertJSONPath("result.data.failed", 4)
	assertJSONEqual(t, lookups, []string{"north", "[single]", "south", "[duplicate]", "west", "[duplicate missing]", "west", "[custom other]", "west", "[11]", "1"})
	client.AssertDatabaseHas("import_products", db.Values{"sku": "A", "sponsor_id": 2})
	client.AssertDatabaseCount("import_product_tenant_project", 2)
	for _, id := range []int64{11, 12} {
		client.AssertDatabaseHas("import_product_tenant_project", db.Values{"tenant_project_id": id})
	}
}

type importProject struct {
	ID, OrganizationID int64
	SponsorID          *int64
	Name               string
	Organization       *organization `model:"belongs_to"`
}

func (importProject) TableName() string { return "tenant_projects" }

type projectImporter struct{ changeSponsor bool }

func (projectImporter) Model() importProject { return importProject{} }

func (i projectImporter) Columns() []*imports.ImportColumn {
	name := imports.NewImportColumn("name")
	if i.changeSponsor {
		name.FillRecordUsing(func(ctx *filament.Context, value any) error {
			record, err := ctx.Subject[importProject]()
			if err != nil {
				return err
			}
			record.Name = value.(string)
			*record.SponsorID = 99

			return nil
		})
	}

	return []*imports.ImportColumn{imports.NewImportColumn("id").Integer(true), name}
}

func (projectImporter) ResolveRecord(ctx *filament.Context, _ *model.Builder[importProject]) (imports.Resolution[importProject], error) {
	// The worker must not trust a resolver returning an arbitrary key.
	return imports.Update(importProject{ID: ctx.ImportData()["id"].(int64)}), nil
}

func TestImportActionRechecksTheRegisteredScopePermissionsAndSharedControlInTheWorker(t *testing.T) {
	for _, test := range []struct {
		name, slug string
		shared     bool
		ids        []int64
	}{
		{"north", "north", false, []int64{11, 13}},
		{"south", "south", false, []int64{12}},
		{"shared", "north", true, []int64{11, 12, 13}},
		{"attribute", "north", false, nil},
		{"pointer", "north", false, nil},
		{"edit", "south", false, nil},
		{"view", "north", false, nil},
		{"action", "north", false, nil},
		{"tenant", "north", false, nil},
		{"page", "north", false, nil},
	} {
		t.Run(test.name, func(t *testing.T) {
			denied := ""
			var checkedSponsors []int64
			projects := filament.NewResource[importProject]().Slug("projects").ScopeToTenant(!test.shared).
				Attributes([]filament.ResourceAttribute{
					filament.NewAttribute("name").AuthorizeUpdate(func(*filament.Context) error { return auth.Allow(denied != "attribute") }),
					filament.NewAttribute("sponsor_id").AuthorizeUpdate(func(ctx *filament.Context) error {
						record, err := ctx.Subject[importProject]()
						if err != nil {
							return err
						}
						checkedSponsors = append(checkedSponsors, *record.SponsorID)

						return auth.Allow(false)
					}),
				}).
				AuthorizeRecordUsing(func(context.Context, *importProject) error { return auth.Allow(denied != "view") }).
				AuthorizeEditUsing(func(context.Context, *importProject) error { return auth.Allow(denied != "edit") }).
				Actions(actions.NewImportAction().Importer(projectImporter{changeSponsor: test.name == "pointer"}).AuthorizeUsing(func(*filament.Context) error { return auth.Allow(denied != "action") }))
			action, err := actions.Lookup(projects, "import")
			if err != nil {
				t.Fatal(err)
			}
			page := filament.NewPage("projects").AuthorizeAccess(func(*filament.Context) error { return auth.Allow(denied != "page") }).Content(filament.NewSchema(action))
			panel := filament.NewPanel("admin").CanAccessPanel[panelUser](true).Tenant[organization]().TenantSlugAttribute("slug").DatabaseNotifications(true).Resources(projects).Pages(page)
			client := newClient(t, panel).ActingAs(&panelUser{ID: 1})
			cases := seedTenants(t, client)
			if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
				t.Fatal(err)
			}
			if err := db.Table("panel_users").Insert(client.Context(), db.Values{"id": 1, "name": "Alex", "email": "alex@example.com", "password": "unused"}); err != nil {
				t.Fatal(err)
			}
			jobs := queuetest.New(client)
			path := client.Get("/admin/" + test.slug + "/projects").AssertOK().Prop[string]("page.methodsUrl")
			request := importRequest(client, path, "import", "ID,Name\n11,Updated\n12,Updated\n13,Updated\n", map[string]any{"id": "ID", "name": "Name"})
			result := runImport(t, client, jobs, path, request, func() {
				denied = test.name
				if denied == "tenant" {
					if _, err := db.Table("panel_users").WhereEq("id", 1).Update(client.Context(), db.Values{"membership": "south"}); err != nil {
						t.Fatal(err)
					}
				}
			})
			if denied == "page" || denied == "action" || denied == "tenant" {
				client.AssertDatabaseCount("filament_notifications", 0)
			} else {
				result.AssertOK().AssertJSONPath("result.data.rows", len(test.ids)).AssertJSONPath("result.data.failed", 3-len(test.ids))
			}
			if denied == "pointer" {
				assertJSONEqual(t, checkedSponsors, []int64{2, 3})
				client.AssertDatabaseMissing("tenant_projects", db.Values{"sponsor_id": 99})
			}
			for _, id := range test.ids {
				client.AssertDatabaseHas("tenant_projects", db.Values{"id": id, "name": "Updated"})
			}
			if count, err := db.Table("tenant_projects").WhereEq("name", "Updated").Count(client.Context()); err != nil || int(count) != len(test.ids) {
				t.Fatalf("got %d writes, %v, want %d", count, err, len(test.ids))
			}
		})
	}
}

func TestImportColumnCastsScientificNumbersAndExactIntegerKeys(t *testing.T) {
	ctx := &filament.Context{Context: context.Background()}
	for _, test := range []struct {
		raw     string
		integer bool
		want    any
	}{
		{"1.23457E+12", false, 1234570000000.0},
		{"2.5e-3", false, 0.0025},
		{"9007199254740993.0", true, int64(9007199254740993)},
		{"-0.5", true, int64(-1)},
		{"£1,250.50", false, 1250.5},
		{"12.3.4", false, nil},
		{"1e+", false, nil},
		{"1,23", true, nil},
		{"1e999", false, nil},
		{"1e3", true, nil},
		{"9223372036854775808", true, nil},
	} {
		column := imports.NewImportColumn("value").Numeric(true)
		if test.integer {
			column.Integer(true)
		}
		got, err := column.CastState(ctx, test.raw)
		if got != test.want || (err != nil) != (test.want == nil) {
			t.Fatalf("%s: got %v, %v, want %v", test.raw, got, err, test.want)
		}
	}

	price := imports.NewImportColumn("price").Numeric(true)
	for _, test := range []struct {
		raw    string
		places int
		want   float64
	}{
		{"1.005", 2, 1.01}, {"-1.005", 2, -1.01}, {"125", -1, 130},
	} {
		got, err := price.NumericDecimalPlaces(test.places).CastState(ctx, test.raw)
		if err != nil || got != test.want {
			t.Fatalf("%s: got %v, %v, want %v", test.raw, got, err, test.want)
		}
	}
}
