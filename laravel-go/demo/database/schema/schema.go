// Package schema embeds the schema dumps that schema:dump writes, such as
// default-schema.sql, so migrate can build a new database from the binary
// after schema:dump --prune deletes the migrations.
package schema

import "embed"

// Dumps holds the application's schema dumps.
//
//go:embed *
var Dumps embed.FS
