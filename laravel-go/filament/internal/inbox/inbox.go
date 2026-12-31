// Package inbox carries the work that the built-in inbox sources list from the
// root package to the feature packages that build its items.
package inbox

import "context"

// Entry is one labelled value that a response's modal shows, or a bulleted list of Values.
type Entry struct {
	Name, Label, Value string
	Values             []string
}

// Approval is a pending request that the current user may decide or view.
type Approval struct {
	// Description names the action and the person who requested it.
	ID, Title, Description string
	// URL opens the record's view or edit page, or is empty when the user can't open either.
	URL                          string
	CanDecide, AppliedByReviewer bool
	Input                        []Entry
	// Decide records approve, requestChanges or reject through the same checks as the record's timeline.
	Decide func(ctx context.Context, decision string, explanation any) error
}

// Task is an outstanding question, confirmation or review of a delegated agent task.
type Task struct {
	ID, Title, Assignee, AssigneeName string
	Revision                          int64
	Mine                              bool
	// CanAnswer reports whether the current user is assigned the task's question.
	CanAnswer bool
	// Methods are the responses the task's owner may send to its confirmation or review, in order.
	Methods              []string
	Heading, Description string
	Input                []Entry
	// Respond sends a response at Revision through the same checks as the assistant.
	Respond func(ctx context.Context, method, answer string) error
}
