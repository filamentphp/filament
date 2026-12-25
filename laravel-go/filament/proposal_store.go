package filament

import (
	"context"
	"encoding/json"
	"strconv"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/schema"
)

const proposalsTable = "filament_proposals"

// CreateProposalsTable is a migration for stored proposals.
func CreateProposalsTable(ctx context.Context) error {
	return schema.Create(ctx, proposalsTable, func(table *schema.Blueprint) {
		table.ID()
		table.Char("scope").Length(64)
		table.String("action")
		table.Text("proposer")
		table.JSON("original")
		table.JSON("changes")
		table.String("status").Default("open")
		table.Text("decided_by").Nullable()
		table.DateTime("decided_at").Precision(6).Nullable()
		table.DateTime("created_at").Precision(6)
		table.Index("scope", "id")
	})
}

type proposalStore struct{ scope string }

type proposalRow struct {
	ID                       int64
	Action, Proposer, Status string
	Original, Changes        string
	DecidedBy                *string
	CreatedAt                time.Time
}

// proposals runs on the context's connection, like the record it belongs to,
// so applying commits the status in the same transaction as the write.
func (s proposalStore) proposals() *db.Query {
	// tenantquery:allow db.Table: The scope includes the verified panel, tenant, resource and record.
	return db.Table(proposalsTable).WhereEq("scope", s.scope)
}

func (s proposalStore) create(ctx context.Context, action, proposer string, original, changes map[string]any) error {
	encodedOriginal, err := json.Marshal(original)
	if err != nil {
		return err
	}
	encodedChanges, err := json.Marshal(changes)
	if err != nil {
		return err
	}
	_, err = s.proposals().InsertGetID(ctx, db.Values{
		"scope": s.scope, "action": action, "proposer": proposer, "original": string(encodedOriginal),
		"changes": string(encodedChanges), "status": "open", "created_at": time.Now().UTC(),
	})

	return err
}

func (s proposalStore) find(ctx context.Context, id string) (*proposalRow, error) {
	if !validProposalID(id) {
		return nil, nil
	}
	row, err := s.proposals().WhereEq("id", id).First[proposalRow](ctx)
	if db.IsNotFound(err) {
		return nil, nil
	}

	return &row, err
}

func (s proposalStore) page(ctx context.Context, cursor, focus *string, limit int) ([]proposalRow, error) {
	query := s.proposals().OrderByDesc("id")
	// A focused proposal loads with everything newer, so it appears in place.
	if focus != nil && validProposalID(*focus) {
		found, err := s.proposals().WhereEq("id", *focus).Exists(ctx)
		if err != nil {
			return nil, err
		}
		if found {
			return query.WhereGe("id", *focus).Get[proposalRow](ctx)
		}
	}
	if cursor != nil && validProposalID(*cursor) {
		query = query.WhereLt("id", *cursor)
	}

	return query.Limit(limit).Get[proposalRow](ctx)
}

// decide closes an open proposal once, so concurrent reviewers can't both decide it.
func (s proposalStore) decide(ctx context.Context, id int64, status, reviewer string) (bool, error) {
	updated, err := s.proposals().WhereEq("id", id).WhereEq("status", "open").Update(ctx, db.Values{
		"status": status, "decided_by": reviewer, "decided_at": time.Now().UTC(),
	})

	return updated == 1, err
}

func validProposalID(id string) bool {
	_, err := strconv.ParseUint(id, 10, 63)

	return err == nil
}
