package migrations

import (
	"go.laravel.com/cache"
	"go.laravel.com/db"
	"go.laravel.com/queue"
)

var All = []db.Migration{
	{Name: "0001_01_01_000000_create_users_table", Run: createUsersTable},
	{Name: "0001_01_01_000001_create_cache_table", Run: cache.CreateTables},
	{Name: "0001_01_01_000002_create_jobs_table", Run: queue.CreateTables},
	{Name: "2026_12_07_000000_create_posts_table", Run: createPostsTable},
	{Name: "2026_12_08_000000_create_post_notes_table", Run: createPostNotesTable},
	{Name: "2026_12_12_000000_add_position_to_post_notes", Run: addPositionToPostNotes},
	{Name: "2026_12_12_000001_create_projects_table", Run: createProjectsTable},
	{Name: "2026_12_12_000002_create_tasks_table", Run: createTasksTable},
	{Name: "2026_12_12_000003_create_project_briefs_table", Run: createProjectBriefsTable},
}
