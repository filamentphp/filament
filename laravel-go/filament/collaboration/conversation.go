package collaboration

import (
	"context"
	"encoding/json"
	"net/http"
	"strconv"
	"strings"
	"unicode/utf8"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/audience"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
)

func (c *conversation[U]) page(ctx *filament.Context, cursor, focus *string) (*filament.TimelinePage, error) {
	rows, err := c.store.page(ctx, cursor, focus)
	if err != nil {
		return nil, err
	}
	following, err := c.store.following().Exists(ctx)
	if err != nil {
		return nil, err
	}
	resolved, err := c.store.resolved(ctx)
	if err != nil {
		return nil, err
	}
	page := &filament.TimelinePage{Props: map[string]any{
		"scope": c.scope, "following": following, "resolved": resolved, "readOnly": c.readOnly,
		"replyable": c.replyable, "resolvable": c.resolvable, "mentionable": !c.readOnly && c.discussion.search != nil,
	}}
	if !resolved {
		agent, err := c.agent(ctx)
		if err != nil {
			return nil, err
		}
		if agent != nil {
			page.Props["agent"] = agent.Key
		}
	}
	if len(rows) > 25 {
		rows = rows[:25]
		page.NextCursor = new(strconv.FormatInt(rows[24].ID, 10))
	}
	names := map[string]*string{agentAuthor: nil}
	for _, row := range rows {
		var identities []string
		if err := json.Unmarshal([]byte(row.Mentions), &identities); err != nil {
			return nil, err
		}
		for _, identity := range append(identities, row.Author) {
			if _, known := names[identity]; known {
				continue
			}
			user, err := ctx.CollaborationParticipant(identity, c.authorize)
			if err != nil {
				return nil, err
			}
			names[identity] = nil
			if user != nil {
				names[identity] = new(audience.DisplayName(ctx, user))
			}
		}
		mentions := []string{}
		for _, identity := range identities {
			if name := names[identity]; name != nil {
				mentions = append(mentions, *name)
			}
		}
		var replyTo *string
		if row.ReplyTo != nil {
			replyTo = new(strconv.FormatInt(*row.ReplyTo, 10))
		}
		data := map[string]any{"author": names[row.Author], "body": row.Body, "replyTo": replyTo, "mentions": mentions, "read": row.Seen != nil}
		if row.Author == agentAuthor {
			data["agent"] = true
		}
		page.Entries = append(page.Entries, filament.TimelineEntry{
			ID: strconv.FormatInt(row.ID, 10), OccurredAt: row.CreatedAt.UTC().Format("2006-01-02T15:04:05.000000Z"),
			Data: data,
		})
	}

	return page, nil
}

type candidate struct {
	Key      string `json:"key"`
	Name     string `json:"name"`
	identity string
}

func (c *conversation[U]) searchMentions(ctx *filament.Context, arguments map[string]any) (any, error) {
	resolved, err := c.store.resolved(ctx)
	if err != nil {
		return nil, err
	}
	if resolved || c.readOnly {
		return nil, auth.Deny(localization.Get(ctx, "filament-schemas::components.discussion.errors.mentions_unavailable"))
	}

	return c.candidates(ctx, arguments["search"])
}

func (c *conversation[U]) candidates(ctx *filament.Context, input any) ([]candidate, error) {
	if c.discussion.search == nil {
		return nil, auth.Deny(localization.Get(ctx, "filament-schemas::components.discussion.errors.mentions_unavailable"))
	}
	search, ok := input.(string)
	if !ok || utf8.RuneCountInString(search) > 100 {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.mention_search"))
	}
	users, err := c.discussion.search(ctx.Clone(), c.participant, search)
	if err != nil {
		return nil, err
	}
	options := []candidate{}
	seen := map[string]bool{c.store.identity: true}
	for _, user := range users {
		identity := audience.Identity(user)
		if seen[identity] {
			continue
		}
		seen[identity] = true
		participant, err := ctx.CollaborationParticipant(identity, c.authorize)
		if err != nil {
			return nil, err
		}
		if participant == nil {
			continue
		}
		key, err := subjects.Digest(ctx, "mention", c.scope, identity)
		if err != nil {
			return nil, err
		}
		options = append(options, candidate{Key: key, Name: audience.DisplayName(ctx, participant), identity: identity})
		if len(options) == 20 {
			break
		}
	}

	return options, nil
}

func (c *conversation[U]) post(ctx *filament.Context, arguments map[string]any) (any, error) {
	if c.readOnly {
		return nil, auth.Deny(localization.Get(ctx, "filament-schemas::components.discussion.errors.read_only"))
	}
	body, ok := arguments["body"].(string)
	if !ok || strings.TrimSpace(body) == "" || utf8.RuneCountInString(body) > 5000 {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.message"))
	}
	replyTo := arguments["replyTo"]
	if replyTo != nil {
		if !c.replyable {
			return nil, auth.Deny(localization.Get(ctx, "filament-schemas::components.discussion.errors.replies_unavailable"))
		}
		if id, ok := replyTo.(string); !ok || !validID(id) {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-schemas::components.discussion.errors.message_not_found"))
		}
	}
	mentions := []string{}
	if selected, exists := arguments["mentions"]; exists {
		var err error
		mentions, err = c.mentions(ctx, selected)
		if err != nil {
			return nil, err
		}
	}

	return c.save(ctx, c.store.identity, strings.TrimSpace(body), replyTo, mentions)
}

func (c *conversation[U]) save(ctx *filament.Context, author, body string, replyTo any, mentions []string) (string, error) {
	id, err := c.store.post(ctx, c.discussion.Key(), author, body, replyTo, mentions)
	if err != nil {
		return "", err
	}
	if !filament.CanStoreNotificationReference(ctx) {
		return id, nil
	}
	after := ctx.Clone()
	if err := db.AfterCommit(ctx.Context, func(committed context.Context) error {
		after.Context = committed
		c.notify(after, author, id, mentions)

		return nil
	}); err != nil {
		laravel.Report(ctx, err)
	}

	return id, nil
}

type messageReference struct {
	Scope string `json:"scope"`
	ID    string `json:"id"`
}

func (c *conversation[U]) notify(ctx *filament.Context, author, id string, mentions []string) {
	followers, err := c.store.followers().Pluck[string](ctx, "identity")
	if err != nil {
		laravel.Report(ctx, err)
	}
	seen := map[string]bool{author: true}
	for _, identity := range append(mentions, followers...) {
		if seen[identity] {
			continue
		}
		seen[identity] = true
		user, err := ctx.CollaborationParticipant(identity, c.authorize)
		if err != nil {
			laravel.Report(ctx, err)
			continue
		}
		if user == nil {
			continue
		}
		if err := filament.StoreNotificationReference(ctx, *user, c.discussion.Key(), messageReference{Scope: c.store.key, ID: id}); err != nil {
			laravel.Report(ctx, err)
		}
	}
}

func (c *conversation[U]) mentions(ctx *filament.Context, selected any) ([]string, error) {
	invalid := web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.mentions"))
	items, ok := selected.([]any)
	if !ok || len(items) > 10 {
		return nil, invalid
	}
	seen := map[string]bool{}
	identities := make([]string, len(items))
	for index, item := range items {
		mention, _ := item.(map[string]any)
		key, _ := mention["key"].(string)
		if len(mention) != 2 || len(key) != 64 || seen[key] {
			return nil, invalid
		}
		seen[key] = true
		options, err := c.candidates(ctx, mention["search"])
		if err != nil {
			return nil, err
		}
		for _, option := range options {
			if option.Key == key {
				identities[index] = option.identity
				break
			}
		}
		if identities[index] == "" {
			return nil, invalid
		}
	}

	return identities, nil
}

func (c *conversation[U]) follow(ctx *filament.Context, arguments map[string]any) (any, error) {
	following, ok := arguments["following"].(bool)
	if !ok {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.follow"))
	}
	if !following {
		_, err := c.store.following().Delete(ctx)

		return nil, err
	}
	if _, err := c.store.saveOrigin(ctx, c.discussion.Key()); err != nil {
		return nil, err
	}
	_, err := c.store.following().InsertOrIgnore(ctx, db.Values{"scope": c.store.key, "participant": c.store.participant, "identity": c.store.identity})

	return nil, err
}

func (c *conversation[U]) resolve(ctx *filament.Context, arguments map[string]any) (any, error) {
	if !c.resolvable {
		return nil, auth.Deny(localization.Get(ctx, "filament-schemas::components.discussion.errors.resolution_unavailable"))
	}
	resolved, ok := arguments["resolved"].(bool)
	if !ok {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.resolution"))
	}
	_, err := c.store.discussion().Upsert(ctx, []db.Values{
		{"scope": c.store.key, "resolved": resolved},
	}, []string{"scope"}, []string{"resolved"})

	return nil, err
}

func (c *conversation[U]) markRead(ctx *filament.Context, arguments map[string]any) (any, error) {
	items, ok := arguments["ids"].([]any)
	if !ok || len(items) > 100 {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.message_ids"))
	}
	ids := make([]string, len(items))
	for index, item := range items {
		id, ok := item.(string)
		if !ok || !validID(id) {
			return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.message_id"))
		}
		ids[index] = id
	}

	return nil, c.store.markRead(ctx, ids)
}

func validID(value string) bool {
	id, err := strconv.ParseInt(value, 10, 64)

	return err == nil && id > 0 && strconv.FormatInt(id, 10) == value
}
