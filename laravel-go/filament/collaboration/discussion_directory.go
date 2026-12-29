package collaboration

import (
	"context"
	"encoding/json"
	"maps"
	"slices"
	"strconv"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/str"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

const discussionsPerPage = 25

type destination struct {
	store      messageStore
	title, url string
}

type discussionDirectory struct {
	byOrigin map[string]*destination
	byScope  map[string]*destination
}

type discussionItem struct {
	Title      string  `json:"title"`
	URL        string  `json:"url"`
	Preview    *string `json:"preview"`
	OccurredAt *string `json:"occurredAt"`
	Read       bool    `json:"read"`
}

// DiscussionPage is internal to Filament components. It supplies the collaboration
// center with counts and one page of authorized destinations.
func DiscussionPage(ctx *filament.Context, tab string, page int) (map[string]any, error) {
	counts := map[string]int{"joined": 0, "following": 0, "unread": 0, "mentions": 0}
	if _, valid := counts[tab]; !valid || page < 1 || page > 1_000_000 {
		return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-schemas::components.discussion.validation.page"))
	}
	props := map[string]any{"counts": counts, "items": []discussionItem{}}
	if auth.ID(ctx) == "" {
		return props, nil
	}
	directory, err := destinations(ctx)
	if err != nil || len(directory.byScope) == 0 {
		return props, err
	}
	window, err := directory.window(ctx, tab, (page-1)*discussionsPerPage, counts)
	if err != nil {
		return nil, err
	}
	props["items"], err = previews(ctx, window)

	return props, err
}

func destinations(ctx *filament.Context) (discussionDirectory, error) {
	directory := discussionDirectory{byOrigin: make(map[string]*destination), byScope: make(map[string]*destination)}
	key, err := ctx.CollaborationDirectory()
	if err != nil || key == "" {
		return directory, err
	}
	type row struct{ ID, Scope, Location string }
	// tenantquery:allow db.Table: The panel and verified tenant select candidates; each source rechecks access below.
	rows, err := db.Table(origins).WhereEq("directory", key).OrderBy("id").Get[row](ctx)
	if err != nil {
		return directory, err
	}
	for _, row := range rows {
		var origin discussionOrigin
		if err := json.Unmarshal([]byte(row.Location), &origin); err != nil {
			return directory, err
		}
		err := origin.Resolve(ctx, func(ctx *filament.Context, component filament.Component, title func(bool) (string, error)) error {
			timeline, ok := component.(interface {
				TimelineSource(string) filament.TimelineSource
			})
			if !ok {
				return nil
			}
			discussion, ok := timeline.TimelineSource(origin.Source).(interface {
				destination(*filament.Context, discussionOrigin, string, func(bool) (string, error)) (*destination, error)
			})
			if !ok {
				return nil
			}
			link, err := discussion.destination(ctx, origin, row.Scope, title)
			if err != nil || link == nil {
				return err
			}
			directory.byOrigin[row.ID] = link
			if directory.byScope[row.Scope] == nil {
				directory.byScope[row.Scope] = link
			}

			return nil
		})
		if err != nil {
			return directory, err
		}
	}

	return directory, nil
}

type selection struct {
	link *destination
	id   int64
	read bool
}

func (d discussionDirectory) window(ctx context.Context, tab string, offset int, counts map[string]int) ([]selection, error) {
	scopes := slices.Collect(maps.Keys(d.byScope))
	viewer := d.byScope[scopes[0]].store
	// tenantquery:allow db.Table: Only this participant's follows in reauthorized discussions.
	following, err := db.Table(followers).WhereEq("participant", viewer.participant).WhereIn("scope", scopes).OrderBy("scope").Pluck[string](ctx, "scope")
	if err != nil {
		return nil, err
	}
	counts["following"] = len(following)
	seen := viewer.reads().Select("message_id").WhereColumn("message_id", "=", messages+".id")
	// tenantquery:allow db.Table: Only reauthorized scopes and this participant's receipts.
	query := db.Table(messages).WhereIn("scope", scopes).Select("id", "scope", "origin", "author", "mentions").SelectSub(seen, "seen").OrderByDesc("id")
	type activity struct {
		ID                      int64
		Scope, Author, Mentions string
		Origin                  *string
		Seen                    *int64
	}
	joined, latest := map[string]bool{}, map[string]bool{}
	var recent, window []selection
	for row, err := range query.Cursor[activity](ctx) {
		if err != nil {
			return nil, err
		}
		// Only legacy messages may fall back to another location for this scope.
		link := d.byScope[row.Scope]
		if row.Origin != nil {
			link = d.byOrigin[*row.Origin]
		}
		if link == nil || link.store.key != row.Scope {
			continue
		}
		item := selection{link: link, id: row.ID, read: row.Seen != nil}
		if !latest[row.Scope] {
			latest[row.Scope] = true
			recent = append(recent, item)
		}
		if row.Author == viewer.identity {
			joined[row.Scope] = true
		}
		var mentions []string
		if err := json.Unmarshal([]byte(row.Mentions), &mentions); err != nil {
			return nil, err
		}
		mentioned := slices.Contains(mentions, viewer.identity)
		if !item.read {
			counts["unread"]++
		}
		if mentioned {
			counts["mentions"]++
		}
		if ((tab == "unread" && !item.read) || (tab == "mentions" && mentioned)) && counts[tab] > offset && len(window) < discussionsPerPage {
			window = append(window, item)
		}
	}
	counts["joined"] = len(joined)
	if tab == "unread" || tab == "mentions" {
		return window, nil
	}
	selected := joined
	if tab == "following" {
		selected = make(map[string]bool, len(following))
		for _, scope := range following {
			selected[scope] = true
			if !latest[scope] {
				recent = append(recent, selection{link: d.byScope[scope], read: true})
			}
		}
	}
	for _, item := range recent {
		if !selected[item.link.store.key] {
			continue
		}
		if offset > 0 {
			offset--

			continue
		}
		window = append(window, item)
		if len(window) == discussionsPerPage {
			break
		}
	}

	return window, nil
}

func previews(ctx context.Context, window []selection) ([]discussionItem, error) {
	items := make([]discussionItem, len(window))
	positions := make(map[int64]int, len(window))
	for index, item := range window {
		items[index] = discussionItem{Title: item.link.title, URL: item.link.url, Read: item.read}
		if item.id != 0 {
			positions[item.id] = index
			items[index].URL += "&entry=" + strconv.FormatInt(item.id, 10)
		}
	}
	if len(positions) == 0 {
		return items, nil
	}
	// tenantquery:allow db.Table: Fetch bodies only for message IDs in the authorized window.
	rows, err := db.Table(messages).WhereIn("id", slices.Collect(maps.Keys(positions))).Select("id", "body", "created_at").Get[message](ctx)
	if err != nil {
		return nil, err
	}
	for _, row := range rows {
		item := &items[positions[row.ID]]
		item.Preview = new(str.LimitWith(row.Body, 180, "…"))
		item.OccurredAt = new(row.CreatedAt.UTC().Format("2006-01-02T15:04:05.000000Z"))
	}

	return items, nil
}
