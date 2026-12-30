package filament

import (
	"context"
	"errors"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/web"
)

const jsonAPIMediaType = "application/vnd.api+json"

var (
	jsonAPIMember = regexp.MustCompile(`^[A-Za-z0-9 _\x80-\x{10FFFF}-]+$`)
	apiProfile    = regexp.MustCompile(`^"[^"]+"$`)
	apiQuality    = regexp.MustCompile(`^(0(\.[0-9]{0,3})?|1(\.0{0,3})?)$`)
)

func isJSONAPIMember(name string) bool {
	return utf8.ValidString(name) && strings.Trim(name, " _-") == name && jsonAPIMember.MatchString(name)
}

func isJSONAPIAttribute(name string) bool {
	return name != "id" && name != "type" && isJSONAPIMember(name)
}

func jsonAPIResponse(r *web.Request, next web.Next) *web.Response {
	return serveJSONAPI(r, next, false)
}

func serveJSONAPI(r *web.Request, next web.Next, write bool) *web.Response {
	var response *web.Response
	switch {
	case !supportsJSONAPIContentType(r.Header.Values("Content-Type")):
		response = web.NoContent().WithStatus(http.StatusUnsupportedMediaType)
	case !acceptsJSONAPI(r.Header.Values("Accept")):
		response = web.NoContent().WithStatus(http.StatusNotAcceptable)
	default:
		response = next(r)
	}

	return apiResponse(r.Context(), response, jsonAPIMediaType, write)
}

func apiResponse(ctx context.Context, response *web.Response, mediaType string, write bool) *web.Response {
	// Laravel has already rendered and reported failures, including panics.
	// Keep the original cause, status and headers unrelated to the rendered body.
	if status := response.Status; status >= 400 {
		title := localization.Status(ctx, status)
		problem := map[string]any{"status": strconv.Itoa(status), "title": title}
		if field, ok := errors.AsType[InvalidSelection](response.Cause()); ok && status == http.StatusBadRequest {
			problem["title"] = localization.Get(ctx, "filament-panels::resources/validation.invalid_selection")
			problem["source"] = map[string]string{"parameter": string(field)}
		}
		if denial, ok := errors.AsType[*auth.Denial](response.Cause()); ok && denial.Status == status && status < 500 {
			if message := denial.Message; message != "" && message != title && message != auth.Allow(false).Error() {
				problem["detail"] = message
			}
		}
		document := map[string]any{"errors": []map[string]any{problem}}
		if write {
			document["meta"] = map[string]string{"outcome": "rejected"}
		}
		response.Body = web.JSON(document).Body
		response.Header.Del("Content-Encoding")
		response.Header.Del("Content-Length")
		response.Header.Del("ETag")
	}
	response.Header.Add("Vary", "Accept")

	return response.WithHeader("Content-Type", mediaType)
}

func supportsJSONAPIContentType(headers []string) bool {
	for _, header := range headers {
		mediaType, _, _ := strings.Cut(header, ";")
		if strings.EqualFold(strings.TrimSpace(mediaType), jsonAPIMediaType) && !supportsAPIParameters(header, false) {
			return false
		}
	}

	return true
}

func acceptsJSONAPI(headers []string) bool {
	if len(headers) == 0 {
		return true
	}

	// Laravel's Accepts drops parameters and zero weights. The most specific
	// matching range wins even if none of its alternatives are acceptable.
	var vendor, application, wildcard bool
	var hasVendor, hasApplication bool
	for _, header := range headers {
		for header != "" {
			var entry string
			entry, header, _ = cutAPIHeader(header, ',')
			mediaType, _, _ := strings.Cut(entry, ";")
			switch strings.ToLower(strings.TrimSpace(mediaType)) {
			case jsonAPIMediaType:
				hasVendor = true
				vendor = vendor || supportsAPIParameters(entry, true)
			case "application/*":
				hasApplication = true
				application = application || supportsAPIParameters(entry, true)
			case "*/*":
				wildcard = wildcard || supportsAPIParameters(entry, true)
			}
		}
	}
	if hasVendor {
		return vendor
	}
	if hasApplication {
		return application
	}

	return wildcard
}

func supportsAPIParameters(entry string, accept bool) bool {
	var profile, quality bool
	_, parameters, more := strings.Cut(entry, ";")
	for more {
		var parameter string
		parameter, parameters, more = cutAPIHeader(parameters, ';')
		name, value, _ := strings.Cut(parameter, "=")
		value = strings.TrimSpace(value)
		switch strings.ToLower(strings.TrimSpace(name)) {
		case "profile":
			if profile || !apiProfile.MatchString(value) {
				return false
			}
			profile = true
		case "q":
			if !accept || quality || !apiQuality.MatchString(value) || strings.Trim(value, "0.") == "" {
				return false
			}
			quality = true
		default:
			return false
		}
	}

	return true
}

// A quoted profile or extension URI can itself contain commas and semicolons.
func cutAPIHeader(header string, separator byte) (string, string, bool) {
	quoted := false
	for index := 0; index < len(header); index++ {
		switch header[index] {
		case '\\':
			if quoted {
				index++
			}
		case '"':
			quoted = !quoted
		case separator:
			if !quoted {
				return header[:index], header[index+1:], true
			}
		}
	}

	return header, "", false
}
