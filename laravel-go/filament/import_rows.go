package filament

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/storage"
)

func (i boundImporter[T]) process(ctx *Context, raw []byte) (*fileResult, error) {
	var input importInput
	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()
	if err := decoder.Decode(&input); err != nil {
		return nil, err
	}
	if !db.InTransaction(ctx) || input.Model != importType(reflect.TypeFor[T]()) || input.Importer != importType(reflect.TypeOf(i.definition)) ||
		!strings.HasPrefix(input.Path, "filament-imports/") || !safeFileName(input.Path) || !privateFileDisk(config.From(ctx).Filesystems, input.Disk, 0) ||
		input.Count < 1 || input.ChunkSize < 1 || len(input.Mapping) == 0 || input.Options == nil {
		return nil, errInvalidCSV
	}
	stream, err := storage.Use(input.Disk).ReadStream(ctx, input.Path)
	if err != nil {
		return nil, err
	}
	defer func() { _ = stream.Close() }()
	reader, headers, err := input.CSV.open(stream)
	if err != nil {
		return nil, err
	}
	here, columns, err := i.columns(ctx, input.Options)
	if err != nil {
		return nil, err
	}
	errorHeader := localization.Get(ctx, "filament-actions::import.failure_csv.error_header")
	sensitiveHeaders := make([]bool, len(headers))
	mapped := 0
	for _, column := range columns {
		index, ok := input.Mapping[column.name]
		required, err := column.required.Resolve(here)
		if err != nil {
			return nil, err
		}
		if !ok && required || ok && (index < 0 || index >= len(headers)) {
			return nil, errInvalidCSV
		}
		if ok {
			mapped++
		}
		sensitive, err := column.sensitive.Resolve(here)
		if err != nil {
			return nil, err
		}
		if !sensitive {
			continue
		}
		if ok {
			sensitiveHeaders[index] = true
		}
		matches, err := column.matches(here)
		if err != nil {
			return nil, err
		}
		for position, header := range headers {
			if matches[normalizeHeader(header)] {
				sensitiveHeaders[position] = true
			}
		}
	}
	if mapped != len(input.Mapping) {
		return nil, errInvalidCSV
	}
	project := func(row []string, message string) []spreadsheetCell {
		visible := make([]spreadsheetCell, 0, len(row)+1)
		for index, value := range row {
			// Replace an old error column without treating its contents as secrets.
			if !sensitiveHeaders[index] && headers[index] != errorHeader {
				visible = append(visible, spreadsheetCell{value: value})
			}
		}

		return append(visible, spreadsheetCell{value: message})
	}
	result := &fileResult{disk: input.Disk, name: localization.Get(ctx, "filament-actions::import.failure_csv.file_name")}
	result.file, err = writeSpreadsheet(ExportFormatCSV, cmp.Or(input.CSV.Delimiter, ","), input.CSV.HeaderOffset, func(write func([]spreadsheetCell) error) error {
		chunk := make([][]string, min(input.ChunkSize, input.Count))
		for remaining := input.Count; remaining > 0; remaining -= len(chunk) {
			chunk = chunk[:min(len(chunk), remaining)]
			for index := range chunk {
				row, err := readCSVRow(reader)
				if err != nil {
					return err
				}
				chunk[index] = row
			}
			for _, row := range chunk {
				original := make(map[string]string, len(headers))
				for index, header := range headers {
					original[header] = row[index]
				}
				data := make(map[string]string, len(input.Mapping))
				for name, index := range input.Mapping {
					data[name] = row[index]
				}
				var saved bool
				var failure error
				rejected := errors.New("filament: import row rejected")
				err := db.Transaction(here, func(tx context.Context) error {
					current := *here
					current.Context = tx
					saved, failure = i.row(&current, columns, data, original)
					if failure != nil {
						return rejected
					}

					return nil
				})
				if err != nil && err != rejected { //nolint:errorlint // A rollback error joined to the rejection invalidates the whole file.
					return err
				}
				if failure == nil {
					if saved {
						result.rows++
					} else {
						result.skipped++
					}

					continue
				}
				if result.failed == 0 {
					if err := write(project(headers, errorHeader)); err != nil {
						return err
					}
				}
				message := importFailure(ctx, failure, result.rows+result.failed+result.skipped+1)
				for index, value := range row {
					if secret := strings.TrimSpace(value); sensitiveHeaders[index] && secret != "" {
						message = strings.ReplaceAll(message, secret, "***")
					}
				}
				if err := write(project(row, message)); err != nil {
					return err
				}
				result.failed++
			}
		}
		if _, err := readCSVRow(reader); !errors.Is(err, io.EOF) {
			return errInvalidCSV
		}

		return nil
	})
	if err != nil {
		return nil, err
	}
	if result.failed == 0 {
		removeTemporaryFile(result.file)
		result.file = nil
	}
	result.title = localization.Get(ctx, "filament-actions::import.notifications.completed.title")
	if provider, ok := i.definition.(exporterNotificationTitle); ok {
		result.title = provider.CompletedNotificationTitle()
	}
	if provider, ok := i.definition.(importNotificationBody); ok {
		result.body = provider.CompletedNotificationBody(result.rows, result.failed, result.skipped)
	} else {
		result.body = localization.Get(ctx, "filament-actions::import.notifications.completed.body", "count", result.rows)
		if result.failed > 0 {
			result.body += " " + localization.Get(ctx, "filament-actions::import.notifications.completed.failed", "count", result.failed)
		}
		if result.skipped > 0 {
			result.body += " " + localization.Get(ctx, "filament-actions::import.notifications.completed.skipped", "count", result.skipped)
		}
	}
	result.modifier, _ = i.definition.(importNotificationModifier)

	return result, nil
}

func importFailure(ctx *Context, err error, number int) string {
	if failure, ok := errors.AsType[RowImportFailed](err); ok {
		return failure.Error()
	}
	_, denied := errors.AsType[*auth.Denial](err)
	_, missing := errors.AsType[*db.NotFoundError](err)
	if denied || missing {
		return localization.Get(ctx, "filament-actions::import.failure_csv.denied")
	}
	laravel.Report(ctx, fmt.Errorf("filament: import row %d failed: %T", number, err))

	return localization.Get(ctx, "filament-actions::import.failure_csv.system_error")
}
