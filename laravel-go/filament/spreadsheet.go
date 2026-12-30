package filament

import (
	"encoding/csv"
	"errors"
	"io"
	"os"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"

	"github.com/xuri/excelize/v2"
)

// ExportFormat identifies the spreadsheet format by its file extension.
type ExportFormat string

// Supported spreadsheet formats.
const (
	ExportFormatCSV  ExportFormat = "csv"
	ExportFormatXLSX ExportFormat = "xlsx"
)

var signedNumber = regexp.MustCompile(`^[+-](?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$`)

func protectCSVCell(value string) string {
	start := strings.TrimLeft(value, " ")
	if start == "" || signedNumber.MatchString(value) {
		return value
	}
	if start[0] < 32 || strings.ContainsRune("=+-@＝＋－＠\ufeff", []rune(start)[0]) || strings.HasPrefix(start, "\xff\xfe") || strings.HasPrefix(start, "\xfe\xff") {
		return "'" + value
	}

	return value
}

type spreadsheetCell struct {
	value       string
	unprotected bool
}

type spreadsheetRows func(write func([]spreadsheetCell) error) error

func writeSpreadsheet(format ExportFormat, delimiter string, headerOffset int, rows spreadsheetRows) (*os.File, error) {
	file, err := os.CreateTemp("", "filament-*")
	if err != nil {
		return nil, err
	}
	complete := false
	defer func() {
		if !complete {
			removeTemporaryFile(file)
		}
	}()
	switch format {
	case ExportFormatCSV:
		if len(delimiter) != 1 || strings.ContainsAny(delimiter, "\r\n\x00\"") || !utf8.ValidString(delimiter) {
			return nil, errors.New("filament: expected a single-byte CSV delimiter")
		}
		if _, err := file.WriteString("\ufeff"); err != nil {
			return nil, err
		}
		writer := csv.NewWriter(file)
		writer.Comma = rune(delimiter[0])
		// A blank line wouldn't count as a record when the CSV is imported again.
		for range headerOffset {
			if err := writer.Write([]string{"-"}); err != nil {
				return nil, err
			}
		}
		if err := rows(func(row []spreadsheetCell) error {
			cells := make([]string, len(row))
			for index, cell := range row {
				cells[index] = cell.value
				if !cell.unprotected {
					cells[index] = protectCSVCell(cell.value)
				}
			}

			return writer.Write(cells)
		}); err != nil {
			return nil, err
		}
		writer.Flush()
		err = writer.Error()
	case ExportFormatXLSX:
		err = writeWorkbook(file, rows)
	default:
		err = errors.New("filament: expected CSV or XLSX")
	}
	if err != nil {
		return nil, err
	}
	complete = true

	return file, nil
}

func writeWorkbook(destination io.Writer, rows spreadsheetRows) (err error) {
	workbook := excelize.NewFile()
	defer func() { err = errors.Join(err, workbook.Close()) }()
	writer, err := workbook.NewStreamWriter("Sheet1")
	if err != nil {
		return err
	}
	number := 0
	err = rows(func(row []spreadsheetCell) error {
		number++
		cells := make([]any, len(row))
		for index, cell := range row {
			if utf8.RuneCountInString(cell.value) > excelize.TotalCellChars {
				return errors.New("filament: a value exceeds the Excel cell limit")
			}
			// Excelize writes strings as inline text, even when they start with '='.
			cells[index] = cell.value
		}

		return writer.SetRow("A"+strconv.Itoa(number), cells)
	})
	if err != nil {
		return err
	}
	if err := writer.Flush(); err != nil {
		return err
	}

	return workbook.Write(destination)
}
