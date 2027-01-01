package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"reflect"
	"regexp"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

var (
	parentParameterName = regexp.MustCompile(`^[a-z][a-z0-9_]*$`)
	routeParameter      = regexp.MustCompile(`\{(\w+)(?::\w+)?\}`)
)

// maxParentResources limits how deeply resources nest, which also stops parents nesting under each other.
const maxParentResources = 8

// ParentRecord returns a copy of the request's verified record of a parent
// resource whose model is P. Data source callbacks of a nested resource call
// it to scope the service request. Filament verifies the parent before
// calling them and refuses the request when the URL doesn't name an
// accessible parent. It returns an error when the current resource has no
// parent resource whose model is P.
func ParentRecord[P any](ctx context.Context) (*P, error) {
	resource := currentResource(ctx)
	if source, ok := ctx.Value(sourceResourceKey{}).(ResourceReader); ok {
		resource = source
	}
	for current := resource; current != nil && current.parentRegistration() != nil; current = current.parentRegistration().parent {
		if current.parentRegistration().parent.resourceModel() != reflect.TypeFor[P]() {
			continue
		}
		record, err := current.verifiedParent(ctx)
		if err != nil {
			return nil, err
		}
		if record == nil {
			return nil, fmt.Errorf("filament: ParentRecord needs a request that names the parent of resource %q", resource.resourceSlug())
		}
		parent := *record.(*P)

		return &parent, nil
	}
	if resource == nil {
		return nil, fmt.Errorf("filament: ParentRecord needs a nested resource with a %s parent", reflect.TypeFor[P]())
	}

	return nil, fmt.Errorf("filament: resource %q has no parent resource with model %s", resource.resourceSlug(), reflect.TypeFor[P]())
}

// sourceResourceKey holds the nested resource whose data source callback is running.
type sourceResourceKey struct{}

// currentResourceKey marks a data, API or embedded table route with the resource that owns it.
type currentResourceKey struct{}

func withCurrentResource(resource ResourceReader, handler web.Handler) web.Handler {
	return func(r *web.Request) *web.Response {
		return handler(r.WithContext(context.WithValue(r.Context(), currentResourceKey{}, resource)))
	}
}

// currentResource returns the resource that owns the request's page, data,
// API or embedded table route.
func currentResource(ctx context.Context) ResourceReader {
	if _, page := parentRoute(ctx); page != nil && !page.embedded {
		return page.resource
	}
	resource, _ := ctx.Value(currentResourceKey{}).(ResourceReader)

	return resource
}

// sameResource compares resources of the current panel by slug, since reads
// such as the API's work on a request-local copy of their resource.
func sameResource(resource, other ResourceReader) bool {
	return resource != nil && other != nil && resource.resourceSlug() == other.resourceSlug()
}

// currentParentRouteKey returns the route key that names the parent of a
// link, and its route parameter. The route supplies it when the current
// resource is the link's child or one of its descendants. Otherwise, a
// record page of the parent supplies its own record, so a table it embeds
// lists the record's nested records.
func currentParentRouteKey(ctx context.Context, link parentLink) (string, string) {
	request, page := parentRoute(ctx)
	if request == nil {
		return "", ""
	}
	current := currentResource(ctx)
	for resource := current; resource != nil && resource.parentRegistration() != nil; resource = resource.parentRegistration().parent {
		if sameResource(resource, link.child) {
			return request.PathValue(link.parameter), link.parameter
		}
	}
	if page != nil && sameResource(current, link.registration.parent) && strings.Contains(page.slug, "{record}") {
		return request.PathValue("record"), "record"
	}

	return "", ""
}

func (p *ParentResourceRegistration) relationshipName(child reflect.Type) string {
	return cmp.Or(p.relationship, str.Plural(db.ColumnName(child.Name())))
}

func (p *ParentResourceRegistration) inverseName(child reflect.Type) string {
	if p.inverse != "" {
		return p.inverse
	}
	name := db.ColumnName(p.parent.resourceModel().Name())
	if !hasRelationship(child, name) && hasRelationship(child, str.Plural(name)) {
		return str.Plural(name)
	}

	return name
}

func hasRelationship(record reflect.Type, name string) bool {
	return slices.ContainsFunc(slices.Collect(record.Fields()), func(field reflect.StructField) bool {
		_, tagged := field.Tag.Lookup("model")

		return tagged && field.IsExported() && db.ColumnName(field.Name) == name
	})
}

func (p *ParentResourceRegistration) parameter(child reflect.Type) string {
	return str.Singular(p.inverseName(child))
}

// pageName is the parent's record page that lists the nested records. A data
// source has no relationship, so its slug stands in for the relationship name.
func (p *ParentResourceRegistration) pageName(child ResourceReader) string {
	if isSourceResource(child) {
		return cmp.Or(p.page, child.resourceSlug())
	}

	return cmp.Or(p.page, strings.ReplaceAll(p.relationshipName(child.resourceModel()), "_", "-"))
}

// parentRelation is how the parent model's relationship finds the nested records.
type parentRelation struct {
	local   db.Field
	foreign string
	// A belongs_to_many relationship links the records through its pivot table.
	pivot, pivotParent, pivotRelated string
	scope                            string
}

func (p *ParentResourceRegistration) relation(child reflect.Type) (*parentRelation, error) {
	parent := p.parent.resourceModel()
	name := p.relationshipName(child)
	for field := range parent.Fields() {
		if !field.IsExported() || db.ColumnName(field.Name) != name {
			continue
		}
		kind, options := modelTag(field)
		related := field.Type
		if related.Kind() == reflect.Pointer || related.Kind() == reflect.Slice {
			related = related.Elem()
		}
		key, err := model.KeyField(parent)
		if err != nil {
			return nil, err
		}
		relation := &parentRelation{scope: options["scope"]}
		local := ""
		switch {
		case kind == "has_many" && field.Type.Kind() == reflect.Slice && related == child:
			local = options["local_key"]
			relation.foreign = cmp.Or(options["foreign_key"], db.ColumnName(parent.Name())+"_id")
			if !slices.ContainsFunc(db.Fields(child), func(column db.Field) bool { return column.Column == relation.foreign }) {
				return nil, fmt.Errorf("filament: %s has no column %q for the %s relationship on %s", child, relation.foreign, name, parent)
			}
		case kind == "belongs_to_many" && field.Type.Kind() == reflect.Slice && (related == child || joinModel(related, child) != nil):
			relation.pivot, relation.pivotParent, relation.pivotRelated = pivotColumns(parent, child, options)
		default:
			continue
		}
		for _, column := range db.Fields(parent) {
			if local == "" && slices.Equal(column.Index, key.Index) || local != "" && column.Column == local {
				relation.local = column
			}
		}
		if relation.local.Column == "" {
			return nil, fmt.Errorf("filament: %s has no column %q for the %s relationship", parent, local, name)
		}

		return relation, nil
	}

	return nil, fmt.Errorf("filament: the %s relationship on %s must be a has-many or many-to-many relationship to %s", name, parent, child)
}

// parentLink is one ancestor of a nested resource: the child it holds, its
// registration and the route parameter that names its record.
type parentLink struct {
	child        ResourceReader
	registration *ParentResourceRegistration
	parameter    string
}

// parentLinks returns a resource's ancestors from the nearest parent outward.
func parentLinks(resource ResourceReader) ([]parentLink, error) {
	var links []parentLink
	for child := resource; child.parentRegistration() != nil; child = child.parentRegistration().parent {
		registration := child.parentRegistration()
		parameter := registration.parameter(child.resourceModel())
		reserved := []string{"record", "tenant", "key", "file"}
		if slices.Contains(reserved, parameter) || !parentParameterName.MatchString(parameter) ||
			slices.ContainsFunc(links, func(link parentLink) bool { return link.parameter == parameter }) {
			return nil, fmt.Errorf("filament: resource %q needs a distinct parent route parameter instead of %q; set InverseRelationship on its parent registration", resource.resourceSlug(), parameter)
		}
		if len(links) >= maxParentResources {
			return nil, fmt.Errorf("filament: resource %q has too many parent resources; check that parents don't nest under each other", resource.resourceSlug())
		}
		links = append(links, parentLink{child: child, registration: registration, parameter: parameter})
	}

	return links, nil
}

// routePath is the path of the resource's pages, API and data routes, which
// includes each ancestor's slug and route parameter, such as
// courses/{course}/lessons.
func routePath(resource ResourceReader) string {
	path := resource.resourceSlug()
	links, _ := parentLinks(resource)
	for _, link := range links {
		path = link.registration.parent.resourceSlug() + "/{" + link.parameter + "}/" + path
	}

	return path
}

func (r *Resource[T]) checkParent(panel *Panel) error {
	if r.parent == nil {
		return nil
	}
	if !slices.Contains(r.parent.parent.resourcePanels(), panel) || panel.resources[r.parent.parent.resourceSlug()] != r.parent.parent {
		return fmt.Errorf("filament: register the parent of resource %q on panel %q", r.slug, panel.id)
	}
	if isSourceResource(r.parent.parent) {
		return fmt.Errorf("filament: the parent of resource %q must be backed by a model", r.slug)
	}
	if _, err := parentLinks(r); err != nil {
		return err
	}
	// A data source has no relationship. Its callbacks scope each service request to ParentRecord instead.
	if r.source != nil {
		if len(r.parent.pivotAttributes) != 0 {
			return errors.New("filament: pivot attributes require a many-to-many relationship")
		}

		return nil
	}
	if _, err := r.parent.relation(reflect.TypeFor[T]()); err != nil {
		return err
	}
	// Actions create, link and check membership through the same relationship, which the API reads pivot values from.
	parent := r.recordsForActions().bindParent(r.parentForActions())
	if parent.invalid != nil {
		return parent.invalid
	}

	return checkPivotRelationship(parent, r.parent.pivotAttributes)
}

func isSourceResource(resource ResourceReader) bool {
	return resource.resourceModel() == reflect.TypeFor[Record]()
}

// Pages use route binding, the API the primary key, as for the nested record.
type apiRequestKey struct{}

func markAPIRequest(r *web.Request, next web.Next) *web.Response {
	return next(r.WithContext(context.WithValue(r.Context(), apiRequestKey{}, true)))
}

type parentLookup struct {
	resource ResourceReader
	key      string
	api      bool
}

// verifiedParent returns the request's parent record after checking that the
// caller can list the parent resource and view the record, through every
// ancestor, or nil outside a request.
func (r *Resource[T]) verifiedParent(ctx context.Context) (any, error) {
	if r.parent == nil {
		return nil, nil
	}
	links, err := parentLinks(r)
	if err != nil {
		return nil, err
	}
	request, _ := parentRoute(ctx)
	if request == nil {
		// Code outside a request, such as a direct action run, has no current
		// parent. An action's ForParent scopes the records it changes instead.
		return nil, nil
	}
	key, parameter := currentParentRouteKey(ctx, links[0])
	if key == "" {
		return nil, errParentNotFound(ctx)
	}
	api, _ := ctx.Value(apiRequestKey{}).(bool)
	lookup := parentLookup{resource: r.parent.parent, key: key, api: api}
	memo := memoOf(ctx)
	if memo != nil {
		if record, ok := memo.parents[lookup]; ok {
			return record, nil
		}
	}
	var primary any
	if api {
		primary = key
	}
	record, err := r.parent.parent.lookupParent(ctx, routeLookup{ctx, request}, parameter, primary)
	if err != nil {
		return nil, err
	}
	if memo != nil {
		memo.parents[lookup] = record
	}

	return record, nil
}

// hasCurrentParent reports whether the request names every ancestor, so the
// resource can read without refusing.
func hasCurrentParent(ctx context.Context, resource ResourceReader) bool {
	links, err := parentLinks(resource)

	return err == nil && !slices.ContainsFunc(links, func(link parentLink) bool {
		key, _ := currentParentRouteKey(ctx, link)

		return key == ""
	})
}

// lookupParent finds the parent by its primary key, as the API and direct
// runs name it, or otherwise binds the page route's parameter.
func (r *Resource[T]) lookupParent(ctx context.Context, request routeLookup, param string, key any) (any, error) {
	if err := parentDenial(r.AuthorizeViewAny(ctx)); err != nil {
		return nil, err
	}
	var record T
	var err error
	if key != nil {
		record, err = r.findModel(ctx, key, false)
	} else {
		var query *model.Builder[T]
		query, err = r.query(ctx, nil, nil, PaginationModeDefault)
		if err == nil {
			record, err = query.FromRoute(request, param)
		}
	}
	if db.IsNotFound(err) {
		return nil, errParentNotFound(ctx)
	}
	if err != nil {
		return nil, err
	}
	if err := parentDenial(r.AuthorizeView(ctx, &record)); err != nil {
		return nil, err
	}

	return &record, nil
}

// A denied parent refuses the nested request outright, instead of reading as
// an empty or absent nested resource.
func parentDenial(err error) error {
	if denial, denied := errors.AsType[*auth.Denial](err); denied {
		return &web.Error{Status: denial.Status, Message: denial.Error(), Err: err}
	}

	return err
}

func errParentNotFound(ctx context.Context) error {
	return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.http.404"))
}

// routeLookup binds a route parameter in the caller's context, which may hold a transaction.
type routeLookup struct {
	context.Context
	request *web.Request
}

func (l routeLookup) PathValue(name string) string { return l.request.PathValue(name) }

func (l routeLookup) RouteField(name string) string { return l.request.RouteField(name) }

// parentRoute returns the request whose route names the parent records, and its page.
func parentRoute(ctx context.Context) (*web.Request, *Page) {
	if memo := memoOf(ctx); memo != nil {
		return memo.route, memo.routePage
	}
	request, _ := ctx.(*web.Request)

	return request, nil
}

// parentScope restricts a query to the keys of the verified parent's related records.
func (r *Resource[T]) parentScope(ctx context.Context) (*db.Query, error) {
	record, err := r.verifiedParent(ctx)
	if err != nil || record == nil {
		return nil, err
	}
	relation, err := r.parent.relation(reflect.TypeFor[T]())
	if err != nil {
		return nil, err
	}
	value := relation.local.Value(reflect.ValueOf(record).Elem()).Interface()
	// tenantquery:allow model.Query: The relationship's keys intersect the resource query, which applies tenant ownership itself.
	query := model.Query[T]()
	if relation.pivot != "" {
		query = query.Join(relation.pivot, relation.pivotRelated, "=", modelTable[T]()+"."+r.key.Column).WhereEq(relation.pivotParent, value)
	} else {
		query = query.WhereEq(relation.foreign, value)
	}
	if relation.scope != "" {
		method := reflect.ValueOf(new(T)).MethodByName(relation.scope)
		if !method.IsValid() {
			return nil, fmt.Errorf("filament: invalid relationship scope %q", relation.scope)
		}
		scope, ok := method.Interface().(func(*model.Builder[T]) *model.Builder[T])
		if !ok {
			return nil, fmt.Errorf("filament: invalid relationship scope %q", relation.scope)
		}
		query = query.Scope(scope)
	}

	return query.Reorder().Select(r.key.Column), nil
}

// parentRouteKeys returns the route keys of the request's verified ancestors
// by parameter, which are none outside a request.
func parentRouteKeys(ctx context.Context, resource ResourceReader) (map[string]string, error) {
	links, err := parentLinks(resource)
	if err != nil {
		return nil, err
	}
	keys := map[string]string{}
	for _, link := range links {
		record, err := link.child.verifiedParent(ctx)
		if err != nil || record == nil {
			return keys, err
		}
		keys[link.parameter], err = resourceRouteKey(record, "")
		if err != nil {
			return nil, err
		}
	}

	return keys, nil
}

// currentParentKey returns the route key the request supplies for a parent
// resource, so links stay under the same parent: a verified ancestor of the
// current resource, or the record of the parent's own record page.
func currentParentKey(ctx context.Context, parent ResourceReader) (string, error) {
	current := currentResource(ctx)
	for resource := current; resource != nil && resource.parentRegistration() != nil; resource = resource.parentRegistration().parent {
		if sameResource(resource.parentRegistration().parent, parent) {
			record, err := resource.verifiedParent(ctx)
			if err != nil || record == nil {
				return "", err
			}

			return resourceRouteKey(record, "")
		}
	}
	if request, page := parentRoute(ctx); page != nil && sameResource(current, parent) && strings.Contains(page.slug, "{record}") {
		return request.PathValue("record"), nil
	}

	return "", nil
}

// routeParents returns the parent route parameters of the request, without its tenant or record.
func routeParents(request *web.Request) map[string]string {
	parents := map[string]string{}
	if request == nil {
		return parents
	}
	for _, match := range routeParameter.FindAllStringSubmatch(request.Route().URI, -1) {
		if name := match[1]; name != "tenant" && name != "record" {
			parents[name] = request.PathValue(name)
		}
	}

	return parents
}

// pageParameters returns the parent route parameters of a page path.
func pageParameters(path string) []string {
	var names []string
	for _, match := range routeParameter.FindAllStringSubmatch(path, -1) {
		if name := match[1]; name != "tenant" && name != "record" {
			names = append(names, name)
		}
	}

	return names
}

// fillPagePath substitutes each route parameter of a page path.
func fillPagePath(path string, value func(name string) string) string {
	return routeParameter.ReplaceAllStringFunc(path, func(parameter string) string {
		name := routeParameter.FindStringSubmatch(parameter)[1]
		if name == "tenant" {
			return parameter
		}

		return url.PathEscape(value(name))
	})
}

// pagePathPattern matches a page path, capturing one segment for each route parameter.
func pagePathPattern(path string) *regexp.Regexp {
	parts := routeParameter.Split(path, -1)
	for index, part := range parts {
		parts[index] = regexp.QuoteMeta(part)
	}

	return regexp.MustCompile("^" + strings.Join(parts, "([^/]+)") + "$")
}

// parentTitle is the nested page's browser title, which names the parent so
// tabs under different parents stay distinguishable.
func parentTitle(ctx context.Context, resource ResourceReader, title string) (string, error) {
	registration := resource.parentRegistration()
	record, err := resource.verifiedParent(ctx)
	if err != nil {
		return "", err
	}
	label, err := registration.parent.parentRecordTitle(ctx, record)

	return title + " - " + label, err
}

func (r *Resource[T]) parentRecordTitle(ctx context.Context, record any) (string, error) {
	return r.recordTitle(recordContext(newContext(ctx, nil), record.(*T)))
}

func (r *Resource[T]) breadcrumbLabel() string {
	plural := r.pluralLabel()
	if r.titleCaseModelLabel {
		plural = str.Title(plural)
	}

	return cmp.Or(r.breadcrumb, plural)
}

// parentBreadcrumbs returns each ancestor's list and record, linked where the user can open them.
func parentBreadcrumbs(ctx context.Context, resource ResourceReader) ([]Breadcrumb, error) {
	registration := resource.parentRegistration()
	if registration == nil {
		return nil, nil
	}
	parent := registration.parent
	record, err := resource.verifiedParent(ctx)
	if err != nil {
		return nil, err
	}
	breadcrumbs, err := parentBreadcrumbs(ctx, parent)
	if err != nil {
		return nil, err
	}
	index, err := accessiblePageURL(ctx, parent, "index", nil, false)
	if err != nil {
		return nil, err
	}
	link, err := accessiblePageURL(ctx, parent, "view", record, false)
	if err == nil && link == "" {
		link, err = accessiblePageURL(ctx, parent, "edit", record, false)
	}
	if err != nil {
		return nil, err
	}
	title, err := parent.parentRecordTitle(ctx, record)
	if err != nil {
		return nil, err
	}

	return append(breadcrumbs, Breadcrumb{Label: parent.breadcrumbLabel(), URL: index}, Breadcrumb{Label: title, URL: link}), nil
}

// accessiblePageURL returns a link to the resource's page under the request's
// verified parents, or "" when the user can't open it.
func accessiblePageURL(ctx context.Context, resource ResourceReader, name string, record any, absolute bool) (string, error) {
	memo := memoOf(ctx)
	if !resource.HasPage(name) || memo == nil || memo.panel == nil {
		return "", nil
	}
	routeName := resourceRouteName(memo.panel.id, resource.resourceSlug(), name)
	index := slices.IndexFunc(memo.panel.pages, func(page *Page) bool { return memo.panel.pageRouteName(page) == routeName })
	if index < 0 || strings.Contains(memo.panel.pages[index].slug, "{record}") != (record != nil) {
		return "", nil
	}
	var key string
	if record != nil {
		var err error
		if key, err = resourceRouteKey(record, ""); err != nil {
			return "", nil
		}
	}
	parents, err := parentRouteKeys(ctx, resource)
	if err != nil {
		return "", err
	}
	_, accessible, err := bindPage(ctx, memo.panel, routeName, key, parents, "", true)
	if allowed, err := resourceAllowed(err); err != nil || !allowed || accessible == nil {
		return "", err
	}
	link := resource.URL().Page(name).Absolute(absolute)
	for parameter, parent := range parents {
		link.Parent(parameter, parent)
	}
	if record != nil {
		link.Record(key)
	}

	return link.Build(ctx)
}

// accessibleIndexURL returns the list a user returns to, if they can open it.
// A nested resource falls back to its parent's view, edit and list pages.
func accessibleIndexURL(ctx context.Context, resource ResourceReader, absolute bool) (string, error) {
	registration := resource.parentRegistration()
	if registration == nil {
		return accessiblePageURL(ctx, resource, "index", nil, absolute)
	}
	parent := registration.parent
	record, err := resource.verifiedParent(ctx)
	if err != nil {
		return "", err
	}
	for _, candidate := range []func() (string, error){
		func() (string, error) { return accessibleListURL(ctx, resource, absolute) },
		func() (string, error) { return accessiblePageURL(ctx, parent, "view", record, absolute) },
		func() (string, error) { return accessiblePageURL(ctx, parent, "edit", record, absolute) },
		func() (string, error) { return accessibleIndexURL(ctx, parent, absolute) },
	} {
		if link, err := candidate(); err != nil || link != "" {
			return link, err
		}
	}

	return "", nil
}

// accessibleListURL returns where the user can list the resource's records.
// A nested resource uses the parent page its registration names first, then
// its own list, then the parent's page named after the relationship.
func accessibleListURL(ctx context.Context, resource ResourceReader, absolute bool) (string, error) {
	registration := resource.parentRegistration()
	if registration == nil {
		return accessiblePageURL(ctx, resource, "index", nil, absolute)
	}
	record, err := resource.verifiedParent(ctx)
	if err != nil {
		return "", err
	}
	candidates := []func() (string, error){
		func() (string, error) { return accessiblePageURL(ctx, resource, "index", nil, absolute) },
		func() (string, error) {
			return accessiblePageURL(ctx, registration.parent, registration.pageName(resource), record, absolute)
		},
	}
	if registration.page != "" {
		slices.Reverse(candidates)
	}
	for _, candidate := range candidates {
		if link, err := candidate(); err != nil || link != "" {
			return link, err
		}
	}

	return "", nil
}
