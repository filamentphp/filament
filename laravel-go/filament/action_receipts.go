package filament

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/db"
	"go.laravel.com/schema"
	"go.laravel.com/str"
	"go.laravel.com/web"
)

const receiptsTable = "filament_action_receipts"

// ActionReceiptsMigration is required for retryable actions, including
// retryable create pages. Keep claims permanently, including unknown outcomes.
func ActionReceiptsMigration() db.Migration {
	return db.Migration{Name: "2026_12_21_000000_create_filament_action_receipts", Run: func(ctx context.Context) error {
		return schema.Create(ctx, receiptsTable, func(table *schema.Blueprint) {
			table.UUID("id").Primary()
			table.Char("request_key").Length(64).Unique()
			table.Char("fingerprint").Length(64)
			table.LongText("identity")
			table.String("outcome")
			table.LongText("data").Nullable()
			table.Text("evidence").Nullable()
			table.Timestamps()
		})
	}}
}

// ActionReceipt identifies an attempt by the caller's request ID and contains only authorized values.
type ActionReceipt struct {
	ID      string         `json:"id"`
	Outcome string         `json:"outcome"`
	Data    map[string]any `json:"data"`
}

type receiptIDKey struct{}

// ActionReceiptID returns the global provider key during a claimed operation, or "" outside one.
func ActionReceiptID(ctx context.Context) string {
	id, _ := ctx.Value(receiptIDKey{}).(string)
	return id
}

// ResolveActionReceipt records a verified final outcome by server ID, never a caller's request ID.
func ResolveActionReceipt(ctx context.Context, id, outcome, evidence string, data map[string]any) (bool, error) {
	if strings.TrimSpace(evidence) == "" || (outcome != "success" && outcome != "failure" && outcome != "partialSuccess") {
		return false, errors.New("filament: resolving an action receipt requires evidence and a confirmed outcome")
	}

	return settleReceipt(ctx, id, "unknown", outcome, data, evidence)
}

type storedReceipt struct {
	ID, Fingerprint, Identity, Outcome string
	Data                               *string
}

var requestIDPattern = regexp.MustCompile(`^[A-Za-z0-9._:-]{1,255}$`)

func validRequestID(id string) bool {
	return id != "." && id != ".." && requestIDPattern.MatchString(id)
}

func receiptKey(ctx context.Context, scope any, requestID string) (string, error) {
	if !validRequestID(requestID) {
		return "", web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::action.validation.invalid_request_id"))
	}

	return receiptHash(scope, requestID)
}

func receiptHash(identity, input any) (string, error) {
	canonical, err := canonicalJSON([]any{identity, input})
	if err != nil {
		return "", err
	}

	return fmt.Sprintf("%x", sha256.Sum256(canonical)), nil
}

// canonicalJSON normalizes object order even for nested custom marshalers. It never rounds integer IDs through float64.
func canonicalJSON(value any) ([]byte, error) {
	raw, err := json.Marshal(value)
	if err != nil {
		return nil, err
	}
	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()
	var values any
	if err := decoder.Decode(&values); err != nil {
		return nil, err
	}

	return json.Marshal(values)
}

func lookupReceipt(ctx context.Context, key string) (storedReceipt, error) {
	// tenantquery:allow db.Table: The key includes requester, panel and verified tenant.
	return db.Table(receiptsTable).WhereEq("request_key", key).First[storedReceipt](db.Writer(ctx))
}

// ActionReceiptIdentity is the original request behind accepted work, not the worker's principal.
// Types are model table names. Panel, TenantType, TenantID and Target are "" when absent.
type ActionReceiptIdentity struct {
	RequesterType, RequesterID string
	Panel                      string
	TenantType, TenantID       string
	Resource, Action, Target   string
	Mount                      string `json:",omitempty"`
}

// AcceptedActionIdentity returns the original requester and target of accepted work.
// It returns nil without an error if the ID has no accepted receipt.
func AcceptedActionIdentity(ctx context.Context, id string) (*ActionReceiptIdentity, error) {
	// tenantquery:allow db.Table: Workers restore the verified scope from the server-issued ID only.
	encoded, err := db.Table(receiptsTable).WhereEq("id", id).WhereEq("outcome", "accepted").Value[string](db.Writer(ctx), "identity")
	if _, missing := errors.AsType[*db.NotFoundError](err); missing {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var stored receiptIdentity
	if err := json.Unmarshal([]byte(encoded), &stored); err != nil {
		return nil, err
	}
	identity := ActionReceiptIdentity{
		RequesterType: stored.Scope.RequesterType, RequesterID: stored.Scope.Requester, Panel: stored.Scope.Panel,
		TenantType: stored.Scope.TenantType, TenantID: stored.Scope.Tenant, Resource: stored.Resource, Action: stored.Action,
		Mount: stored.Mount,
	}
	if stored.Target != nil {
		identity.Target = *stored.Target
	}

	return &identity, nil
}

func insertReceipt(ctx context.Context, id, key, fingerprint string, identity receiptIdentity, initial string) error {
	encoded, err := json.Marshal(identity)
	if err != nil {
		return err
	}
	now := time.Now()
	// tenantquery:allow db.Table: The unique request key includes requester, panel and verified tenant.
	return db.Table(receiptsTable).Insert(ctx, db.Values{
		"id": id, "request_key": key, "identity": string(encoded), "fingerprint": fingerprint,
		"outcome": initial, "created_at": now, "updated_at": now,
	})
}

func claimReceipt(ctx context.Context, key string, identity receiptIdentity, input any, initial string, missing bool) (storedReceipt, bool, error) {
	if db.InTransaction(ctx) {
		return storedReceipt{}, false, errors.New("filament: claim the action before starting a transaction")
	}
	fingerprint, err := receiptHash(identity, input)
	if err != nil {
		return storedReceipt{}, false, err
	}
	if !missing {
		id := str.UUID()
		err = insertReceipt(ctx, id, key, fingerprint, identity, initial)
		if err == nil {
			return storedReceipt{ID: id, Outcome: initial}, true, nil
		}
		if !db.IsUniqueViolation(err) {
			return storedReceipt{}, false, err
		}
	}
	row, err := lookupReceipt(ctx, key)
	if err != nil {
		return storedReceipt{}, false, err
	}
	if row.Fingerprint != fingerprint {
		return storedReceipt{}, false, web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-actions::action.errors.request_id_conflict"))
	}

	return row, false, nil
}

// CompleteActionReceipt records a successful job if it is still accepted.
func CompleteActionReceipt(ctx context.Context, id string, data map[string]any) (bool, error) {
	return settleReceipt(ctx, id, "accepted", "success", data, "")
}

// FailActionReceipt records a confirmed failure, not an uncertain delivery.
func FailActionReceipt(ctx context.Context, id string, data map[string]any) (bool, error) {
	return settleReceipt(ctx, id, "accepted", "failure", data, "")
}

// PartialSuccessActionReceipt records the results of a partially completed job.
func PartialSuccessActionReceipt(ctx context.Context, id string, data map[string]any) (bool, error) {
	return settleReceipt(ctx, id, "accepted", "partialSuccess", data, "")
}

// MarkActionReceiptUnknown leaves uncertain work for reconciliation with ResolveActionReceipt.
func MarkActionReceiptUnknown(ctx context.Context, id string) (bool, error) {
	return settleReceipt(ctx, id, "accepted", "unknown", nil, "")
}

func settleReceipt(ctx context.Context, id, from, outcome string, data map[string]any, evidence string) (bool, error) {
	switch outcome {
	case "success", "failure", "partialSuccess", "halt", "cancel", "accepted", "unknown":
	default:
		return false, errors.New("filament: invalid final action outcome")
	}
	raw, err := json.Marshal(data)
	if err != nil {
		return false, err
	}
	// tenantquery:allow db.Table: Only server code settles by the globally unique worker ID.
	changed, err := db.Table(receiptsTable).WhereEq("id", id).WhereEq("outcome", from).Update(ctx, db.Values{
		"outcome": outcome, "data": string(raw), "evidence": evidence, "updated_at": time.Now(),
	})

	return changed == 1, err
}
