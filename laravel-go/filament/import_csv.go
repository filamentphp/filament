package filament

import (
	"bufio"
	"bytes"
	"encoding/csv"
	"errors"
	"io"
	"strings"
	"unicode/utf8"
)

type importCSV struct {
	Delimiter    string
	HeaderOffset int
}

var errInvalidCSV = errors.New("filament: invalid CSV")

func (c importCSV) open(source io.Reader) (*csv.Reader, []string, error) {
	if c.HeaderOffset < 0 {
		return nil, nil, errInvalidCSV
	}
	buffer := bufio.NewReader(source)
	if prefix, _ := buffer.Peek(3); string(prefix) == "\ufeff" {
		_, _ = buffer.Discard(3)
	}
	var input io.Reader = buffer
	delimiter := c.Delimiter
	if delimiter == "" {
		// Replay the preamble and header through encoding/csv to check quoting.
		var prefix bytes.Buffer
		var err error
		delimiter, err = c.guessDelimiter(buffer, &prefix)
		if err != nil {
			return nil, nil, err
		}
		input = io.MultiReader(&prefix, buffer)
	}
	if len(delimiter) != 1 || !utf8.ValidString(delimiter) || strings.ContainsAny(delimiter, "\r\n\x00\"") {
		return nil, nil, errInvalidCSV
	}
	reader := csv.NewReader(input)
	reader.Comma, reader.FieldsPerRecord = rune(delimiter[0]), -1
	var headers []string
	for index := 0; index <= c.HeaderOffset; index++ {
		var err error
		headers, err = readCSVRow(reader)
		if err != nil {
			return nil, nil, errInvalidCSV
		}
	}
	seen := map[string]bool{}
	for _, header := range headers {
		name := strings.TrimSpace(header)
		if name == "" || seen[name] {
			return nil, nil, errInvalidCSV
		}
		seen[name] = true
	}
	reader.FieldsPerRecord = len(headers)

	return reader, headers, nil
}

func (c importCSV) guessDelimiter(input *bufio.Reader, prefix *bytes.Buffer) (string, error) {
	const candidates = ",;|\t"
	counts := [len(candidates)]int{}
	quoted, empty := false, true
	index := 0
	for {
		line, err := input.ReadString('\n')
		if err != nil && (!errors.Is(err, io.EOF) || line == "") {
			return "", errInvalidCSV
		}
		prefix.WriteString(line)
		for _, char := range line {
			if char == '"' {
				quoted = !quoted
			} else if !quoted && index == c.HeaderOffset {
				if position := strings.IndexRune(candidates, char); position >= 0 {
					counts[position]++
				}
			}
			if char != '\r' && char != '\n' {
				empty = false
			}
		}
		if quoted || empty {
			continue
		}
		if index == c.HeaderOffset {
			best := 0
			for position, count := range counts {
				if count > counts[best] {
					best = position
				}
			}

			return string(candidates[best]), nil
		}
		empty = true
		index++
	}
}

func readCSVRow(reader *csv.Reader) ([]string, error) {
	row, err := reader.Read()
	if err != nil {
		if errors.Is(err, io.EOF) {
			return nil, io.EOF
		}

		return nil, errInvalidCSV
	}
	for _, value := range row {
		if !utf8.ValidString(value) || strings.IndexByte(value, 0) >= 0 {
			return nil, errInvalidCSV
		}
	}

	return row, nil
}
