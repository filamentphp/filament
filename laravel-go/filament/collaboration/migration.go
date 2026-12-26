package collaboration

import (
	"context"

	"go.laravel.com/schema"
)

const (
	discussions = "filament_discussions"
	messages    = "filament_discussion_messages"
	followers   = "filament_discussion_followers"
	reads       = "filament_discussion_reads"
	origins     = "filament_discussion_origins"
)

// CreateTables is a migration for discussion messages, followers and read receipts.
func CreateTables(ctx context.Context) error {
	if err := schema.Create(ctx, discussions, func(table *schema.Blueprint) {
		table.Char("scope").Length(64).Primary()
		table.Boolean("resolved").Default(false)
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, messages, func(table *schema.Blueprint) {
		table.ID()
		table.Char("scope").Length(64)
		table.Text("author")
		table.BigInteger("reply_to").Nullable()
		table.Text("body")
		table.JSON("mentions")
		table.DateTime("created_at").Precision(6)
		table.Index("scope", "id")
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, followers, func(table *schema.Blueprint) {
		table.Char("scope").Length(64)
		table.Char("participant").Length(64)
		table.Text("identity")
		table.Primary("scope", "participant")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, reads, func(table *schema.Blueprint) {
		table.BigInteger("message_id")
		table.Char("participant").Length(64)
		table.Primary("message_id", "participant")
	})
}

// AddOrigins tracks each message's original timeline, leaving older messages unassigned.
func AddOrigins(ctx context.Context) error {
	if err := schema.Create(ctx, origins, func(table *schema.Blueprint) {
		table.Char("id").Length(64).Primary()
		table.Char("directory").Length(64).Index()
		table.Char("scope").Length(64)
		table.JSON("location")
	}); err != nil {
		return err
	}

	return schema.Alter(ctx, messages, func(table *schema.Blueprint) {
		table.Char("origin").Length(64).Nullable()
	})
}
