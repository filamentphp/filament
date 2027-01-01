package migrations

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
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
	{Name: "2026_12_12_000001_create_projects_table", Run: createProjectsTable},
	{Name: "2026_12_12_000002_create_tasks_table", Run: createTasksTable},
	{Name: "2026_12_12_000003_create_project_briefs_table", Run: createProjectBriefsTable},
	{Name: "2026_12_17_000001_add_is_admin_to_users", Run: addIsAdminToUsers},
	{Name: "2026_12_17_000002_create_organizations_table", Run: createOrganizationsTable},
	{Name: "2026_12_17_000003_add_organization_id_to_projects", Run: addOrganizationIDToProjects},
	{Name: "2026_12_17_000004_create_project_templates_table", Run: createProjectTemplatesTable},
	filament.ActionReceiptsMigration(),
	{Name: "2026_12_21_000000_create_filament_discussions", Run: collaboration.CreateTables},
	{Name: "2026_12_22_000001_add_organization_name", Run: addOrganizationName},
	{Name: "2026_12_22_000001_create_filament_notifications_table", Run: filament.CreateNotificationsTable},
	{Name: "2026_12_22_000002_add_project_follow_up", Run: addProjectFollowUp},
	filament.ApprovalRoundsMigration(),
	{Name: "2026_12_23_000001_create_products", Run: createProducts},
	{Name: "2026_12_26_000000_create_filament_discussion_origins", Run: collaboration.AddOrigins},
	{Name: "2026_12_28_000001_add_two_factor_to_users", Run: addTwoFactorToUsers},
	{Name: "2026_12_30_000000_create_project_project_template", Run: createProjectProjectTemplate},
	{Name: "2026_12_30_000001_create_organization_user_table", Run: createOrganizationUserTable},
	{Name: "2026_12_31_000000_add_published_at_to_products", Run: addPublishedAtToProducts},
	{Name: "2026_12_31_000000_add_project_labels", Run: addProjectLabels},
	{Name: "2027_01_01_000000_add_is_featured_to_products", Run: addIsFeaturedToProducts},
}
