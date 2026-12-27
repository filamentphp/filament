package actions

import "github.com/filamentphp/filament-laravel-go"

// Approval requires a reviewer's decision before an action runs, or records a standalone decision.
type Approval = filament.Approval

// ApprovalRequest is one round of review. A revision starts a new one.
type ApprovalRequest = filament.ApprovalRequest

// ApprovalTarget is the key and the handler input that a request covers.
type ApprovalTarget = filament.ApprovalTarget

// ApprovalDecision is the decision on one round.
type ApprovalDecision = filament.ApprovalDecision

// ApprovalStatus is where a round's review stands.
type ApprovalStatus = filament.ApprovalStatus

// A round starts pending and takes one decision.
const (
	ApprovalPending          = filament.ApprovalPending
	ApprovalApproved         = filament.ApprovalApproved
	ApprovalRejected         = filament.ApprovalRejected
	ApprovalChangesRequested = filament.ApprovalChangesRequested
)

// Approvals shows a record's approval requests in a timeline.
type Approvals[T any] = filament.Approvals[T]

// NewApproval returns an approval that denies every request and decision until
// AuthorizeRequestUsing and AuthorizeDecisionUsing allow them.
func NewApproval() *Approval { return filament.NewApproval() }

// ApprovalsForRecord lists the requests of the resource's approval-required
// actions for the timeline's subject.
func ApprovalsForRecord[T any](resource *filament.Resource[T]) *Approvals[T] {
	return filament.ApprovalsForRecord(resource)
}
