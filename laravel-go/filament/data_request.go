package filament

import (
	"bytes"
	"cmp"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"maps"
	"net/http"
	"reflect"
	"regexp"
	"slices"
	"strconv"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

const (
	maxDataBody       = 64 << 10
	maxDataAttributes = 100
	maxDataText       = 255
)

var (
	dataAttributeName       = regexp.MustCompile(`^[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)?$`)
	dataInputs              = []string{"key", "list", "attributes", "filters", "search", "columnSearches", "sort", "direction", "grouping", "groupingDirection", "page", "perPage", "cursor", "options", "optionLabels"}
	errNotFound       error = &web.Error{Status: http.StatusNotFound}
)

// dataRequest is a validated POST body for a data source.
type dataRequest struct {
	key               string
	lookup            bool
	list              string
	attributes        []string
	filters           map[string]any
	search            *string
	columnSearches    map[string]string
	sort              string
	direction         string
	grouping          *string
	groupingDirection string
	page              int
	perPage           int
	cursor            string
	options           bool
	optionSearch      *string
	optionLabels      []string
}

func (d dataRequest) listOptions() ListOptions {
	if d.options || d.optionLabels != nil {
		return ListOptions{List: d.list, Page: d.page}
	}

	return ListOptions{
		List: d.list, Filters: d.filters, Search: d.search, ColumnSearches: d.columnSearches,
		Grouping: d.grouping, GroupingDirection: d.groupingDirection,
		Sort: d.sort, Direction: d.direction, Page: d.page, PerPage: d.perPage, Cursor: d.cursor,
	}
}

// serveData answers a data request with the read's result, or the input it rejects.
func serveData(r *web.Request, read func(dataRequest) (any, error)) *web.Response {
	request, err := parseDataRequest(r)
	var result any
	if err == nil {
		result, err = read(request)
	}
	if field, invalid := errors.AsType[InvalidSelection](err); invalid {
		return web.JSON(struct {
			Message   string `json:"message"`
			Parameter string `json:"parameter"`
		}{localization.Get(r.Context(), "filament-panels::resources/validation.invalid_data_request"), string(field)}).WithStatus(http.StatusUnprocessableEntity)
	}
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(result).WithHeader("Cache-Control", "private, no-store")
}

func parseDataRequest(r *web.Request) (dataRequest, error) {
	request := dataRequest{direction: "asc", page: 1}
	body, err := dataBody(r)
	if err != nil {
		return request, err
	}

	present := func(names ...string) string {
		for _, name := range names {
			if _, ok := body[name]; ok {
				return name
			}
		}

		return ""
	}
	// A null input is the same as leaving it out, unless only its presence matters.
	value := func(name string) jsontext.Value {
		if input := body[name]; input.Kind() != 'n' {
			return input
		}

		return nil
	}

	_, request.lookup = body["key"]
	_, request.options = body["options"]
	_, labels := body["optionLabels"]
	switch {
	case request.lookup && (request.options || labels):
		return request, InvalidSelection("key")
	case request.options && labels:
		return request, InvalidSelection("options")
	}
	if request.lookup {
		var ok bool
		if request.key, ok = dataKeyInput(body["key"]); !ok {
			return request, InvalidSelection("key")
		}
		if name := present("list", "filters", "search", "columnSearches", "sort", "direction", "grouping", "groupingDirection", "page", "perPage", "cursor"); name != "" {
			return request, InvalidSelection(name)
		}
	}
	if request.options || labels {
		if name := present("attributes", "filters", "search", "columnSearches", "sort", "direction", "grouping", "groupingDirection", "page", "perPage", "cursor"); name != "" {
			return request, InvalidSelection(name)
		}
	}

	if input := value("list"); input != nil {
		if !unmarshalData(input, &request.list) || !apiSegment.MatchString(request.list) {
			return request, InvalidSelection("list")
		}
	}
	if input := value("attributes"); input != nil {
		if !unmarshalData(input, &request.attributes) || !isDataNameList(request.attributes) {
			return request, InvalidSelection("attributes")
		}
		if request.attributes == nil {
			request.attributes = []string{}
		}
	}
	if input := value("filters"); input != nil {
		if request.filters, err = dataFilters(input); err != nil {
			return request, err
		}
	}
	if input, ok := body["search"]; ok && !unmarshalData(input, &request.search) {
		return request, InvalidSelection("search")
	}
	if input, ok := body["columnSearches"]; ok {
		var values any
		if !unmarshalData(input, &values) {
			return request, InvalidSelection("columnSearches")
		}
		if request.columnSearches, err = columnSearches(values); err != nil {
			return request, err
		}
	}
	if input := value("sort"); input != nil {
		if !unmarshalData(input, &request.sort) || request.sort == "" {
			return request, InvalidSelection("sort")
		}
	}
	if _, ok := body["direction"]; ok && request.sort == "" {
		return request, InvalidSelection("direction")
	}
	if input := value("direction"); input != nil {
		if !unmarshalData(input, &request.direction) || request.direction != "asc" && request.direction != "desc" {
			return request, InvalidSelection("direction")
		}
	}
	request.grouping, request.groupingDirection, err = parseGrouping(body["grouping"], body["groupingDirection"])
	if err != nil {
		return request, err
	}
	if input := value("page"); input != nil {
		if request.page, err = dataPositive(input, "page"); err != nil {
			return request, err
		}
	}
	if input := value("perPage"); input != nil {
		if request.perPage, err = dataPositive(input, "perPage"); err != nil {
			return request, err
		}
	}
	if input, present := body["cursor"]; present {
		if !unmarshalData(input, &request.cursor) || request.cursor == "" {
			return request, InvalidSelection("cursor")
		}
	}

	if request.options {
		var options map[string]jsontext.Value
		if !emptyDataArray(body["options"]) && (!unmarshalData(body["options"], &options) || options == nil) {
			return request, InvalidSelection("options")
		}
		for name := range options {
			if name != "search" && name != "page" {
				return request, InvalidSelection("options")
			}
		}
		if input := options["search"]; input != nil && input.Kind() != 'n' {
			var search string
			if !unmarshalData(input, &search) || utf8.RuneCountInString(search) > maxDataText {
				return request, InvalidSelection("options.search")
			}
			request.optionSearch = &search
		}
		if input := options["page"]; input != nil && input.Kind() != 'n' {
			if request.page, err = dataPositive(input, "options.page"); err != nil {
				return request, err
			}
		}
	}

	if labels {
		var values []jsontext.Value
		if !unmarshalData(body["optionLabels"], &values) || len(values) == 0 {
			return request, InvalidSelection("optionLabels")
		}
		request.optionLabels = []string{}
		for _, input := range values {
			key, ok := dataKeyInput(input)
			if !ok {
				return request, InvalidSelection("optionLabels")
			}
			if !slices.Contains(request.optionLabels, key) {
				request.optionLabels = append(request.optionLabels, key)
			}
		}
	}

	return request, nil
}

// dataBody returns the JSON object's inputs, rejecting the first unknown one
// in the order the body lists them.
func dataBody(r *web.Request) (map[string]jsontext.Value, error) {
	if !r.IsJSON() || r.Body == nil {
		return nil, InvalidSelection("body")
	}
	raw, err := io.ReadAll(r.Body)
	if err != nil {
		return nil, err
	}
	// Laravel PHP decodes an empty JSON array and an empty object alike.
	if emptyDataArray(raw) {
		return map[string]jsontext.Value{}, nil
	}
	decoder := jsontext.NewDecoder(bytes.NewReader(raw))
	if token, err := decoder.ReadToken(); err != nil || token.Kind() != '{' {
		return nil, InvalidSelection("body")
	}
	body := map[string]jsontext.Value{}
	for decoder.PeekKind() == '"' {
		token, err := decoder.ReadToken()
		if err != nil {
			return nil, InvalidSelection("body")
		}
		name := token.String()
		input, err := decoder.ReadValue()
		if err != nil {
			return nil, InvalidSelection("body")
		}
		if !slices.Contains(dataInputs, name) {
			return nil, InvalidSelection(name)
		}
		body[name] = slices.Clone(input)
	}
	if token, err := decoder.ReadToken(); err != nil || token.Kind() != '}' {
		return nil, InvalidSelection("body")
	}
	if _, err := decoder.ReadToken(); !errors.Is(err, io.EOF) {
		return nil, InvalidSelection("body")
	}

	return body, nil
}

// emptyDataArray reports whether the input is [], which a body, filters or
// options accept as an empty object.
func emptyDataArray(input jsontext.Value) bool {
	var values []jsontext.Value

	return bytes.HasPrefix(bytes.TrimLeft(input, " \t\r\n"), []byte("[")) && json.Unmarshal(input, &values) == nil && len(values) == 0
}

func emptyDataObject(input jsontext.Value) bool {
	var values map[string]jsontext.Value

	return json.Unmarshal(input, &values) == nil && len(values) == 0
}

func unmarshalData(input jsontext.Value, target any) bool {
	return input.Kind() != 'n' && json.Unmarshal(input, target) == nil
}

func parseGrouping(grouping, direction jsontext.Value) (*string, string, error) {
	var name *string
	var order string
	if grouping != nil && !unmarshalData(grouping, &name) {
		return nil, "", InvalidSelection("grouping")
	}
	if direction != nil && (!unmarshalData(direction, &order) || order == "") {
		return nil, "", InvalidSelection("groupingDirection")
	}

	return name, order, nil
}

// dataInteger accepts only an integer literal, as a JSON decoder that keeps
// integers apart from floats would.
func dataInteger(input jsontext.Value) (int64, bool) {
	if input.Kind() != '0' || bytes.ContainsAny(input, ".eE") {
		return 0, false
	}
	number, err := strconv.ParseInt(string(input), 10, 64)

	return number, err == nil
}

func dataPositive(input jsontext.Value, name string) (int, error) {
	number, ok := dataInteger(input)
	if !ok || number < 1 || int64(int(number)) != number {
		return 0, InvalidSelection(name)
	}

	return int(number), nil
}

func dataKeyInput(input jsontext.Value) (string, bool) {
	if number, ok := dataInteger(input); ok {
		return strconv.FormatInt(number, 10), true
	}
	var key string
	if input.Kind() != '"' || !unmarshalData(input, &key) {
		return "", false
	}

	return key, key != "" && utf8.RuneCountInString(key) <= maxDataText
}

func isDataNameList(names []string) bool {
	if len(names) > maxDataAttributes {
		return false
	}
	for index, name := range names {
		if !dataAttributeName.MatchString(name) || slices.Contains(names[:index], name) {
			return false
		}
	}

	return true
}

// A filter value is a scalar, or a form's fields: scalars, nulls or lists of
// scalars. The list validates it. Numbers decode as float64, as they do in
// component methods.
func dataFilters(input jsontext.Value) (map[string]any, error) {
	var values map[string]jsontext.Value
	if !emptyDataArray(input) && (!unmarshalData(input, &values) || values == nil) {
		return nil, InvalidSelection("filters")
	}
	filters := make(map[string]any, len(values))
	for _, name := range slices.Sorted(maps.Keys(values)) {
		filter, ok := dataFilterValue(values[name])
		if !ok {
			return nil, InvalidSelection("filters." + name)
		}
		filters[name] = filter
	}

	return filters, nil
}

func dataFilterValue(input jsontext.Value) (any, bool) {
	if input.Kind() != '{' && input.Kind() != '[' {
		return dataFilterField(input, false)
	}
	fields := map[string]any{}
	if emptyDataArray(input) {
		return fields, true
	}
	var values map[string]jsontext.Value
	if json.Unmarshal(input, &values) != nil || values == nil || len(values) > maxDataAttributes {
		return nil, false
	}
	for name, value := range values {
		// Laravel PHP decodes an empty object field as an empty list.
		if value.Kind() == '{' && emptyDataObject(value) {
			fields[name] = []any{}

			continue
		}
		if value.Kind() != '[' {
			field, ok := dataFilterField(value, true)
			if !ok {
				return nil, false
			}
			fields[name] = field

			continue
		}
		// A field holds one value, or a list of them for a multiple select.
		var items []jsontext.Value
		if json.Unmarshal(value, &items) != nil || len(items) > maxDataAttributes {
			return nil, false
		}
		list := make([]any, len(items))
		for index, item := range items {
			var ok bool
			if list[index], ok = dataFilterField(item, false); !ok {
				return nil, false
			}
		}
		fields[name] = list
	}

	return fields, true
}

func dataFilterField(input jsontext.Value, nullable bool) (any, bool) {
	var value any
	switch input.Kind() {
	case 'n':
		return nil, nullable
	case '"', '0', 't', 'f':
		if json.Unmarshal(input, &value) != nil {
			return nil, false
		}
	default:
		return nil, false
	}
	if text, ok := value.(string); ok && utf8.RuneCountInString(text) > maxDataText {
		return nil, false
	}

	return value, true
}

// selectAttributes narrows the offered attributes to the requested ones, in the requested order.
func (d dataRequest) selectAttributes(offered []string) ([]string, error) {
	if d.attributes == nil {
		return offered, nil
	}
	for _, name := range d.attributes {
		if !slices.Contains(offered, name) {
			return nil, InvalidSelection("attributes")
		}
	}

	return d.attributes, nil
}

func orderedFields(fields map[string]resourceField) []string {
	return slices.SortedFunc(maps.Keys(fields), func(left, right string) int {
		return fields[left].order - fields[right].order
	})
}

func narrowFields(fields map[string]resourceField, only []string) []string {
	names := orderedFields(fields)
	if only == nil {
		return names
	}

	return slices.DeleteFunc(names, func(name string) bool { return !slices.Contains(only, name) })
}

func pickFields(fields map[string]resourceField, names []string) map[string]resourceField {
	picked := make(map[string]resourceField, len(names))
	for _, name := range names {
		picked[name] = fields[name]
	}

	return picked
}

// dataTitle returns the record title attribute when the source offers it.
func dataTitle(fields map[string]resourceField, title string, only []string) string {
	field, offered := fields[title]
	if !offered || field.related != nil || only != nil && !slices.Contains(only, title) {
		return ""
	}

	return title
}

func dataLabel(values map[string]any, title, key string) string {
	if title == "" {
		return key
	}
	value := reflect.Indirect(reflect.ValueOf(values[title]))
	switch {
	case !value.IsValid():
	case value.Kind() == reflect.String:
		return cmp.Or(value.String(), key)
	case keys.IsScalar(value.Kind()):
		return keys.String(value)
	case value.Kind() == reflect.Float32 || value.Kind() == reflect.Float64:
		return formatNumber(value.Float())
	}

	return key
}

// dataValues encodes attributes in the order the source offers them.
type dataValues struct {
	names  []string
	values map[string]any
}

func (v dataValues) MarshalJSONTo(encoder *jsontext.Encoder) error {
	if err := encoder.WriteToken(jsontext.BeginObject); err != nil {
		return err
	}
	for _, name := range v.names {
		if err := encoder.WriteToken(jsontext.String(name)); err != nil {
			return err
		}
		if err := json.MarshalEncode(encoder, v.values[name]); err != nil {
			return fmt.Errorf("filament: encoding data attribute %q: %w", name, err)
		}
	}

	return encoder.WriteToken(jsontext.EndObject)
}

type dataRecord struct {
	Key        string       `json:"key"`
	Attributes dataValues   `json:"attributes"`
	Group      *RecordGroup `json:"group,omitzero"`
}

type dataRecordResponse struct {
	Record dataRecord `json:"record"`
}

type dataListResponse struct {
	Records           []dataRecord `json:"records"`
	Grouping          string       `json:"grouping,omitzero"`
	GroupingDirection string       `json:"groupingDirection,omitzero"`
	Page              int          `json:"page,omitzero"`
	PerPage           int          `json:"perPage"`
	Total             *int         `json:"total,omitzero"`
	HasMore           *bool        `json:"hasMore,omitzero"`
	*dataCursors
}

type dataCursors struct {
	Previous *string `json:"previousCursor"`
	Next     *string `json:"nextCursor"`
}

type dataOption struct {
	Value string `json:"value"`
	Label string `json:"label"`
}

type dataOptionsResponse struct {
	Options []dataOption `json:"options"`
	HasMore bool         `json:"hasMore"`
}

type dataLabelsResponse struct {
	OptionLabels dataValues `json:"optionLabels"`
}

// dataRow keeps the selected attributes the record has.
func dataRow(key any, attributes map[string]any, names []string) dataRecord {
	text, _ := dataKey(key)
	values := dataValues{names: []string{}, values: map[string]any{}}
	for _, name := range names {
		if value, ok := attributes[name]; ok {
			values.names = append(values.names, name)
			values.values[name] = value
		}
	}

	return dataRecord{Key: text, Attributes: values}
}

func dataPageResponse(rows []Record, names []string, selection *resolvedList, total int) dataListResponse {
	records := make([]dataRecord, len(rows))
	for index, row := range rows {
		records[index] = dataRow(row.Key, row.Attributes, names)
		records[index].Group = row.Group
	}

	response := dataListResponse{Records: records, PerPage: selection.options.PerPage}
	if selection.grouping != nil {
		response.Grouping = selection.grouping.id
		response.GroupingDirection = selection.options.GroupingDirection
	}
	switch selection.mode {
	case PaginationModeCursor:
		response.dataCursors = &dataCursors{selection.previousCursor, selection.nextCursor}
	case PaginationModeSimple:
		response.Page, response.HasMore = selection.options.Page, &selection.hasMore
	default:
		response.Page, response.Total = selection.options.Page, &total
	}

	return response
}

func dataOptions(rows []Record, title string, hasMore bool) dataOptionsResponse {
	choices := make([]dataOption, len(rows))
	for index, row := range rows {
		key, _ := dataKey(row.Key)
		choices[index] = dataOption{key, dataLabel(row.Attributes, title, key)}
	}

	return dataOptionsResponse{choices, hasMore}
}

func dataLabels(rows []Record, title string) dataLabelsResponse {
	labels := dataValues{names: []string{}, values: map[string]any{}}
	for _, row := range rows {
		key, _ := dataKey(row.Key)
		labels.names = append(labels.names, key)
		labels.values[key] = dataLabel(row.Attributes, title, key)
	}

	return dataLabelsResponse{labels}
}
