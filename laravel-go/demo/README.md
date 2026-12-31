# Filament demo for Laravel Go

A Laravel Go application demonstrating Filament panels, forms, custom fields and model persistence. It uses the Go module in `../filament` and the shared frontend in `../../ui`. The feature tests in `tests/feature/` show how to test panels over HTTP.

> [!WARNING]
> The login page displays the shared demo credentials. Use disposable data only. Filament for Laravel Go is unreleased and experimental, with no compatibility guarantees.

## Running the demo

In an Amp orb, run this command from the monorepo root:

```bash
.agents/demo start laravel-go
```

For application setup, see the [installation guide](../docs/01-introduction/02-installation.md).

Open `/admin/settings` as two different administrators to try [presence and field focus](../docs/03-schemas/09-presence.md).

## Trying authentication

On first use, sign in at `/admin` with `admin@example.com` and `password`. The orb seeds this verified administrator on startup. Outside an orb, run `go run . db:seed admin` after migrating.

To try discussions, open `/admin/discussions` in two browser profiles. In a freshly seeded demo, sign in to the second profile with `colleague@example.com` and `password`. Reload to see the other participant's messages.

Mention the other participant in a message. In their profile, open `/admin/collaboration-center`, select **Mentions**, then open the message.

All panels share one session. Only administrators can open `/admin`. The `/app` panel uses Laravel's `Authenticate` middleware and accepts any signed-in user. The `/account` panel requires a verified email address.

Open `/admin/profile` to try the simple profile page or `/account/profile` to see the same account in the panel layout. An email change on the admin profile sends a confirmation link to the new address and a link to block the change to the old one.

If you change the administrator’s email address or password, use the new credentials instead of the defaults shown on the login page. Reseeding keeps the administrator who owns both `north` and `south` and does not reset the account.

Sign out and open `/account/register` to try [registration](../docs/02-panels/05-authentication.md). Open the verification link from the application log in the same browser. To try password reset, sign out and request a link at `/account/login`. The orb processes mail immediately. With the default database queue outside an orb, run `go run . queue:work`.

## Trying panel navigation

On `/admin`, press Tab to reach **Collapse sidebar**, then Enter. Tab to **Settings** and press the down arrow to open the group menu. On `/app`, the same sidebar button hides the entire sidebar. `/workspace/north` uses top navigation instead.

On a narrow screen, open the menu with Enter. Tab and Shift+Tab cycle through the drawer. Escape returns focus to the menu button, and following a link closes the drawer.

## Trying resource lists

Open `/app/project-templates` and click **Name** to sort the shared templates. Any signed-in user can see this list. Only administrators can open `/app/organizations`, which lists the workspaces they own.

Choose **Attach** next to **north** and add **Demo Colleague** as a manager. Add the same person to **south** as a manager too. The role belongs to each membership and doesn't grant access to the workspace.

Choose **View** next to **south** to see its **Members** table with each member's role. Click **Edit** on **Demo Colleague** and change the role to contributor. The edit form changes only the role, not the shared account's name. **Demo Colleague** stays a manager in **north**. Use **Attach** at the top of the page to add another member.

Select **north** or **south** to open that workspace’s project list. Click **New project** and try **Create** with an empty name to see the validation error. Enter a name and brief, then click **Create & create another**. The name clears and the brief stays in the form. Enter another name and click **Create** to open the new project in the editor.

Choose **Project list** and open a row to view the project name and creation date. Administrators can click **Edit** to change the name and brief.

Open **Website redesign** in **north**. Switch between **Tasks** and **Templates** to see the project's own tasks and its linked templates. On **Edit**, the tables appear below the form. Choose **View tasks** to open the [relation page](../docs/08-resources/07-managing-relationships.md).

Open the editor in two tabs. Rename the project in both and save in one tab. Save in the other to compare your draft with the saved name. To try **Refresh**, edit only the brief in one tab and save a new name in the other. Refresh brings in the new name and keeps your brief.

Switch workspaces to see the other organization’s list. A project’s view and edit URLs return 404 if you change only the workspace slug.

To try losing access, open the editor and set your user’s `is_admin` to `false` in the demo database. **Save changes** now denies the update. You can still view the project, but **Edit** is hidden. Restore `is_admin` to `true` when you’re done.

Register a non-administrator at `/account/register` and create a workspace at `/workspace`. The list hides **New project**. Replace `/list` with `/create` in the URL to see the access denial.

## Trying real-time updates

Sign in as the [seeded administrator](#trying-authentication) and create a test project at `/admin/projects`. Open it in two tabs of the same session. Edit the brief in one tab, rename the project and save in the other, then click **Refresh** in the first tab. The name changes without replacing your draft.

Set `FILAMENT_DEMO_SHARED_PROJECT_ID` in `.env` to the ID next to “Editing project”. Only signed-in administrators can see the shared name, and only the original browser session can edit the project.

In a separate browser session, register a second user at `/account/register`. Set that user's `is_admin` column to `true` in the demo's `users` table.

Configure `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` in `.env` to publish to an existing Reverb server. Point the [browser connection options](../../ui/docs/02-pages-and-schemas.md#receiving-real-time-updates) at a reachable WebSocket endpoint (`wss` on HTTPS pages).

Rebuild the frontend and restart the demo. Reopen `/admin/projects` in two side-by-side windows of the same session. Repeat the edit with both windows visible. The name should update without clicking **Refresh** or switching tabs.

In another administrator's session, only **Shared project** updates. Remove `FILAMENT_DEMO_SHARED_PROJECT_ID` and restart to stop sharing.

## Trying tenancy

Create an account at `/account/register`, then visit `/workspace` to create your first workspace. Open **Workspace profile** to rename it. The URL stays the same. Use **Create workspace** to add another, then search the menu to switch between them.

As the demo administrator, open `/workspace/north/projects` and `/workspace/south/projects` in separate tabs. Save a different project and brief in each, then reload both tabs. The two [organizations](../docs/02-panels/06-tenancy.md) share templates but keep their projects separate.

## Trying direct uploads

By default, `/admin/file-uploads` sends whole photos and PDFs through the panel. To send PDFs directly to private S3 storage, set `FILAMENT_DEMO_S3=true` in the demo's `.env` before starting the app. Set `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`. For a path-style S3-compatible service set `AWS_ENDPOINT` to its HTTPS URL and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Leave `AWS_URL` unset. Use an endpoint on a separate origin reachable by the browser and the app. Allow the panel origin in bucket CORS for `PUT` and `GET`, and configure [temporary file and incomplete upload cleanup](../docs/04-forms/11-upload-policies.md#cleaning-up-files).

PDFs over 5 MiB and up to 8 MiB use native S3 multipart upload with 5 MiB parts. Smaller PDFs use one signed `PUT`. Photos and all permanent files stay on `local`.
