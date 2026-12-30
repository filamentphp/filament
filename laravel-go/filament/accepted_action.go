package filament

import (
	"context"
	"errors"
	"sync"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/str"
)

type acceptanceKey struct{}

type actionAcceptance struct {
	mu     sync.Mutex
	accept func() (string, error)
	id     string
	bulk   bool
}

// AcceptAction creates a receipt for a registered resource handler to dispatch and return.
// Its ID is the worker's server-issued ID, not a retryable caller's request ID.
func AcceptAction(ctx context.Context) (ActionReceipt, error) {
	current, _ := ctx.Value(acceptanceKey{}).(*actionAcceptance)
	if current != nil {
		current.mu.Lock()
		defer current.mu.Unlock()
	}
	if current != nil && current.bulk {
		return ActionReceipt{}, errors.New("filament: bulk actions can't accept background work")
	}
	if current == nil || current.accept == nil {
		return ActionReceipt{}, errors.New("filament: call AcceptAction once inside a registered resource handler with AuthorizeResultUsing")
	}
	accept := current.accept
	current.accept = nil
	id, err := accept()
	if err != nil {
		return ActionReceipt{}, err
	}
	current.id = id

	return ActionReceipt{ID: id, Outcome: "accepted"}, nil
}

func (b receiptBinding[Input, Result]) accept(ctx context.Context, target any, claim string) (string, error) {
	if claim != "" {
		changed, err := settleReceipt(ctx, claim, "unknown", "accepted", nil, "")
		if err == nil && !changed {
			return "", errors.New("filament: the receipt was already resolved")
		}

		return claim, err
	}
	if b.template.retryable {
		return "", errors.New("filament: use Attempt to accept retryable work")
	}
	identity, err := b.identity(ctx)
	if err != nil {
		return "", err
	}
	if mark, _ := ctx.Value(approvedRunKey{}).(*approvedMark); mark != nil && mark.template == b.template {
		identity.Approval = mark.id
	}
	if target != nil {
		key, err := keys.Model(target)
		if err != nil {
			return "", err
		}
		identity.Target = &key
	}
	id := str.UUID()
	key, err := receiptKey(ctx, identity.Scope, id)
	if err != nil {
		return "", err
	}
	fingerprint, err := receiptHash(identity, nil)
	if err != nil {
		return "", err
	}

	return id, insertReceipt(ctx, id, key, fingerprint, identity, "accepted")
}

func (b receiptBinding[Input, Result]) invoke(ctx context.Context, target any, claim string, call func(context.Context) (Result, error)) (result Result, err error) {
	current := &actionAcceptance{}
	if b.guard != nil && (b.resource != nil || b.mounted != nil && b.template.resourceAction != nil && b.template.resourceAction.file != nil) {
		current.accept = func() (string, error) { return b.accept(ctx, target, claim) }
	}
	defer func() {
		current.mu.Lock()
		current.accept = nil
		id := current.id
		current.mu.Unlock()

		receipt, _ := any(result).(ActionReceipt)
		if id == "" && receipt.Outcome != "accepted" {
			return
		}
		if err == nil && (id == "" || receipt.ID != id || receipt.Outcome != "accepted" || receipt.Data != nil) {
			err = errors.New("filament: return the receipt from AcceptAction")
		}
		if err != nil && id != "" {
			_, failure := MarkActionReceiptUnknown(ctx, id)
			err = errors.Join(err, failure)
		}
	}()

	return call(context.WithValue(ctx, acceptanceKey{}, current))
}
