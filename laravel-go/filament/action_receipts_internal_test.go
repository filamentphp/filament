package filament

import (
	"context"
	"errors"
	"testing"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
)

type receiptUser struct{ ID string }

func (u receiptUser) AuthIdentifier() string    { return u.ID }
func (u receiptUser) AuthPassword() string      { return "" }
func (u receiptUser) AuthRememberToken() string { return "" }

type receiptAdmin struct{ receiptUser }

func (*receiptAdmin) TableName() string { return "staff_accounts" }

func TestActionReceiptsDistinguishPrincipalsWithTheSameIDByModelTable(t *testing.T) {
	export := NewAction("export").Retryable(true).
		ContextHandler(func(context.Context) (int, error) { return 1, nil }).
		AuthorizeResultUsing(func(context.Context, ActionRequest[struct{}]) error { return nil })
	users := NewResource[receiptUser]().Actions(export)
	panel := NewPanel("staff").CanAccessPanel[receiptUser](true).Resources(users)
	ctx := withMemo(t.Context())
	memoOf(ctx).panel = panel
	user := receiptUser{ID: "7"}
	admin := auth.WithUser(ctx, &receiptAdmin{user})
	binding := export.binding(users)
	first, err := binding.identity(auth.WithUser(ctx, &user))
	if err != nil || first.Scope.RequesterType != "receipt_users" {
		t.Fatalf("user scope %+v, %v", first.Scope, err)
	}
	if _, err := binding.identity(admin); !errors.Is(err, auth.ErrUnauthenticated) {
		t.Fatalf("mismatched principal: got %v, want unauthenticated", err)
	}
	panel.CanAccessPanel[receiptAdmin](true)
	second, err := binding.identity(admin)
	if err != nil || second.Scope.RequesterType != "staff_accounts" {
		t.Fatalf("admin scope %+v, %v", second.Scope, err)
	}
	key, err := receiptKey(ctx, first.Scope, "export-1")
	if err != nil {
		t.Fatal(err)
	}
	if other, err := receiptKey(ctx, second.Scope, "export-1"); err != nil || key == other {
		t.Fatalf("admin key %q, %v, want distinct from %q", other, err, key)
	}
}

func TestActionReceiptsAllowOneWorkerToSettleAcceptedWork(t *testing.T) {
	connection, err := db.Open(db.Config{URL: "sqlite::memory:"}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = connection.Close() })
	ctx := connection.Context(t.Context())
	if err := ActionReceiptsMigration().Run(ctx); err != nil {
		t.Fatal(err)
	}
	identity := receiptIdentity{Scope: receiptScope{Requester: "7"}, Action: "export"}
	key, err := receiptKey(ctx, identity.Scope, "export-1")
	if err != nil {
		t.Fatal(err)
	}
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		if _, _, err := claimReceipt(ctx, key, identity, nil, "accepted", false); err == nil {
			t.Error("allowed a claim that could roll back")
		}

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	row, fresh, err := claimReceipt(ctx, key, identity, nil, "accepted", false)
	if err != nil || !fresh {
		t.Fatalf("claim %v, %v", fresh, err)
	}
	if stored, err := AcceptedActionIdentity(ctx, row.ID); err != nil || stored == nil || *stored != (ActionReceiptIdentity{RequesterID: "7", Action: "export"}) {
		t.Fatalf("identity %+v, %v", stored, err)
	}
	if changed, err := settleReceipt(ctx, row.ID, "accepted", "partialSuccess", nil, ""); err != nil || !changed {
		t.Fatalf("first worker %v, %v", changed, err)
	}
	if stored, err := AcceptedActionIdentity(ctx, row.ID); err != nil || stored != nil {
		t.Fatalf("settled identity %+v, %v, want nil, nil", stored, err)
	}
	if changed, err := settleReceipt(ctx, row.ID, "accepted", "success", nil, ""); err != nil || changed {
		t.Fatalf("second worker %v, %v", changed, err)
	}
	if stored, err := lookupReceipt(ctx, key); err != nil || stored.Outcome != "partialSuccess" {
		t.Fatalf("stored receipt %+v, %v", stored, err)
	}
}
