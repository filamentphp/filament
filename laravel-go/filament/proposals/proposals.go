// Package proposals stores suggested changes to a record for someone else to review and apply.
package proposals

import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
)

// Operation is what a user does with a proposal.
type Operation = filament.ProposalOperation

const (
	// Suggest stores suggested values without changing the record.
	Suggest = filament.ProposalOperationSuggest
	// View shows a stored suggestion.
	View = filament.ProposalOperationView
	// Dismiss closes a suggestion without changing the record.
	Dismiss = filament.ProposalOperationDismiss
	// Apply runs the action with the reviewed values.
	Apply = filament.ProposalOperationApply
)

// Proposals lets people suggest values for a resource action's fields.
type Proposals = filament.Proposals

// New accepts the attributes people may suggest. The action's schema must
// hold one field for each of them and nothing else.
func New[A interface {
	~string
	Attribute() *filament.Attribute
}](attributes ...A) *Proposals {
	return filament.NewProposals(attributes...)
}

// RecordProposals is a timeline source for a record's proposals.
type RecordProposals[T any] = filament.RecordProposals[T]

// ForRecord lists the proposals of the resource's actions for the timeline's subject.
func ForRecord[T any](resource *filament.Resource[T]) *RecordProposals[T] {
	return filament.ProposalsForRecord(resource)
}

// CreateTable is a migration for stored proposals.
func CreateTable(ctx context.Context) error { return filament.CreateProposalsTable(ctx) }
