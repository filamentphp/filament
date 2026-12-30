package tables

import "github.com/filamentphp/filament-laravel-go"

// Summarizer calculates a summary with [filament.Summarizer.Using].
type Summarizer = filament.Summarizer

// Sum adds up an attribute's values.
type Sum = filament.Sum

// Count counts the records.
type Count = filament.Count

// Average averages an attribute's values.
type Average = filament.Average

// Range shows the lowest and highest of an attribute's values.
type Range = filament.Range

// NewSummarizer starts a summary without a calculation of its own.
func NewSummarizer() *Summarizer { return filament.NewSummarizer() }

// NewSum adds up the values, formatted as numbers.
func NewSum() *Sum { return filament.NewSum() }

// NewCount counts the records, formatted as a number.
func NewCount() *Count { return filament.NewCount() }

// NewAverage averages the values, formatted as numbers.
func NewAverage() *Average { return filament.NewAverage() }

// NewRange shows the lowest and highest values, leaving out null.
func NewRange() *Range { return filament.NewRange() }
