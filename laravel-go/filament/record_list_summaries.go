package filament

import (
	"context"
	"slices"
	"strings"
)

// listSummary is a summarizer a list added, with the settings it had then.
type listSummary struct {
	id, attribute string
	settings      summarizerSettings
}

// Summarize adds summaries of an attribute, shown under its column. A
// summarizer replaces an earlier one with the same ID.
func (r *RecordList) Summarize(attribute string, summarizers ...ListSummarizer) *RecordList {
	if strings.TrimSpace(attribute) == "" {
		panic("filament: expected an attribute to summarize")
	}
	r.summarizers = slices.Clone(r.summarizers)
	for _, summarizer := range summarizers {
		if nilResourceDefinition(summarizer) {
			panic("filament: expected a summarizer, not nil")
		}
		summary := listSummary{attribute: attribute, settings: *summarizer.summarizer()}
		summary.id = summary.settings.id
		if summary.id == "" {
			summary.id = summary.settings.defaultID(attribute)
		}
		if !summaryID.MatchString(summary.id) {
			panic("filament: summary IDs may contain only letters, numbers, underscores and hyphens: " + summary.id)
		}
		if index := slices.IndexFunc(r.summarizers, func(existing listSummary) bool { return existing.id == summary.id }); index >= 0 {
			r.summarizers[index] = summary

			continue
		}
		r.summarizers = append(r.summarizers, summary)
	}

	return r
}

// SummariesPageCondition chooses whether the current page has summaries, which it does by default.
func (r *RecordList) SummariesPageCondition[V bool | func(context.Context) (bool, error)](condition V) *RecordList {
	r.pageSummary = resourceSetting[bool](condition)

	return r
}

// SummariesAllTableCondition chooses whether every matching record has summaries. By
// default they do with counted pagination, but not with simple or cursor
// pagination, which don't read every record.
func (r *RecordList) SummariesAllTableCondition[V bool | func(context.Context) (bool, error)](condition V) *RecordList {
	r.allTableSummary = resourceSetting[bool](condition)

	return r
}

// A more specific list's summaries follow the inherited ones, replacing those with the same ID.
func (r *RecordList) inheritSummaries(defaults *RecordList) {
	summaries := slices.DeleteFunc(slices.Clone(defaults.summarizers), func(inherited listSummary) bool {
		return slices.ContainsFunc(r.summarizers, func(own listSummary) bool { return own.id == inherited.id })
	})
	r.summarizers = slices.Concat(summaries, r.summarizers)
	if r.pageSummary == nil {
		r.pageSummary = defaults.pageSummary
	}
	if r.allTableSummary == nil {
		r.allTableSummary = defaults.allTableSummary
	}
	if r.summarySource == nil {
		r.summarySource = defaults.summarySource
	}
}

// summaryScopes reports whether the page and every matching record have
// summaries. A narrowed list can turn off its source's summaries, never add them.
func (r *RecordList) summaryScopes(ctx context.Context, mode PaginationMode) (bool, bool, error) {
	page, all := true, mode == PaginationModeDefault
	var err error
	if r.pageSummary != nil {
		if page, err = r.pageSummary(ctx); err != nil {
			return false, false, err
		}
	}
	if r.allTableSummary != nil {
		if all, err = r.allTableSummary(ctx); err != nil {
			return false, false, err
		}
	}
	if r.summarySource == nil {
		return page, all, nil
	}
	sourcePage, sourceAll, err := r.summarySource.summaryScopes(ctx, mode)

	return page && sourcePage, all && sourceAll, err
}
