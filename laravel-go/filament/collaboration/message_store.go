package collaboration

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"net/http"
	"strconv"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// Participant identities always include the user's model type and a colon.
const agentAuthor = "agent"

type messageStore struct {
	key, identity, participant string
}

type message struct {
	ID                     int64
	Author, Body, Mentions string
	ReplyTo, Seen          *int64
	CreatedAt              time.Time
}

type discussionOrigin struct {
	filament.ComponentOrigin
	Source string `json:"source"`
}

func (s messageStore) saveOrigin(ctx *filament.Context, source string) (string, error) {
	origin := filament.CaptureComponentOrigin(ctx)
	if origin == nil {
		// Only messages predating origin tracking have a NULL origin.
		return "", nil
	}
	directory, err := ctx.CollaborationDirectory()
	if err != nil {
		return "", err
	}
	location, err := json.Marshal(discussionOrigin{ComponentOrigin: *origin, Source: source})
	if err != nil {
		return "", err
	}
	id := fmt.Sprintf("%x", sha256.Sum256([]byte(s.key+string(location))))
	// tenantquery:allow db.Table: Only the authorized scope and current panel and tenant are recorded.
	_, err = db.Table(origins).InsertOrIgnore(ctx, db.Values{
		"id": id, "directory": directory, "scope": s.key, "location": string(location),
	})

	return id, err
}

func (s messageStore) discussion() *db.Query {
	// tenantquery:allow db.Table: The key includes the panel, verified tenant and target.
	return db.Table(discussions).WhereEq("scope", s.key)
}

func (s messageStore) messages() *db.Query {
	// tenantquery:allow db.Table: Every message lookup uses the verified discussion scope.
	return db.Table(messages).WhereEq("scope", s.key)
}

func (s messageStore) reads() *db.Query {
	// tenantquery:allow db.Table: Only message IDs from the scoped query receive receipts.
	return db.Table(reads).WhereEq("participant", s.participant)
}

func (s messageStore) followers() *db.Query {
	// tenantquery:allow db.Table: Recipients belong to the verified discussion scope.
	return db.Table(followers).WhereEq("scope", s.key)
}

func (s messageStore) following() *db.Query {
	return s.followers().WhereEq("participant", s.participant)
}

func (s messageStore) hasMessage(ctx context.Context, id any) (bool, error) {
	return s.messages().WhereEq("id", id).Exists(ctx)
}

func (s messageStore) body(ctx context.Context, id string) (string, error) {
	return s.messages().WhereEq("id", id).Value[string](ctx, "body")
}

func (s messageStore) resolved(ctx context.Context) (bool, error) {
	return s.discussion().WhereEq("resolved", true).Exists(ctx)
}

func (s messageStore) page(ctx context.Context, cursor, focus *string) ([]message, error) {
	seen := s.reads().Select("message_id").WhereColumn("message_id", "=", messages+".id")
	query := s.messages().Select("id", "author", "body", "reply_to", "mentions", "created_at").SelectSub(seen, "seen")
	if focus != nil && validID(*focus) {
		found, err := s.hasMessage(ctx, *focus)
		if err != nil {
			return nil, err
		}
		if found {
			query = query.WhereLe("id", *focus)
			cursor = nil
		}
	}
	if cursor != nil && validID(*cursor) {
		query = query.WhereLt("id", *cursor)
	}

	return query.OrderByDesc("id").Limit(26).Get[message](ctx)
}

func (s messageStore) post(ctx *filament.Context, source, author, body string, replyTo any, mentions []string) (string, error) {
	encoded, err := json.Marshal(mentions)
	if err != nil {
		return "", err
	}
	var id int64
	err = db.Transaction(ctx, func(transaction context.Context) error {
		if _, err := s.discussion().InsertOrIgnore(transaction, db.Values{"scope": s.key}); err != nil {
			return err
		}
		resolved, err := s.discussion().LockForUpdate().Value[bool](transaction, "resolved")
		if err != nil {
			return err
		}
		if resolved {
			return web.Errorf(http.StatusConflict, "%s", localization.Get(transaction, "filament-schemas::components.discussion.errors.resolved"))
		}
		if replyTo != nil {
			found, err := s.hasMessage(transaction, replyTo)
			if err != nil {
				return err
			}
			if !found {
				return web.Errorf(http.StatusNotFound, "%s", localization.Get(transaction, "filament-schemas::components.discussion.errors.message_not_found"))
			}
		}

		writing := *ctx
		writing.Context = transaction
		origin, err := s.saveOrigin(&writing, source)
		if err != nil {
			return err
		}
		id, err = s.messages().InsertGetID(transaction, db.Values{
			"scope": s.key, "origin": origin, "author": author, "body": body, "reply_to": replyTo,
			"mentions": string(encoded), "created_at": time.Now().UTC(),
		})
		if err != nil || author == agentAuthor {
			return err
		}

		return s.reads().Insert(transaction, db.Values{"message_id": id, "participant": s.participant})
	})

	return strconv.FormatInt(id, 10), err
}

func (s messageStore) markRead(ctx context.Context, ids []string) error {
	visible, err := s.messages().WhereIn("id", ids).Pluck[int64](ctx, "id")
	if err != nil || len(visible) == 0 {
		return err
	}
	rows := make([]db.Values, len(visible))
	for index, id := range visible {
		rows[index] = db.Values{"message_id": id, "participant": s.participant}
	}
	_, err = s.reads().InsertOrIgnore(ctx, rows...)

	return err
}
