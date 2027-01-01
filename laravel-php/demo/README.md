# Filament demo for Laravel PHP

A Laravel application demonstrating Filament panels, forms, custom fields and model persistence. It uses the `filament/laravel` package in `../filament` and the shared frontend in `../../ui`. The feature tests in `tests/` show how to test panels over HTTP.

> [!WARNING]
> The login page displays the shared demo credentials. Use disposable data only. Filament for Laravel PHP is unreleased and experimental, with no compatibility guarantees.

## Running the demo

In an Amp orb, run this command from the monorepo root:

```bash
.agents/demo start laravel-php
```

For application setup, see the [installation guide](../docs/01-introduction/02-installation.md).

## Trying authentication

On first use, sign in at `/admin` with `admin@example.com` and `password`. The orb seeds this verified administrator on startup. Outside an orb, run `php artisan db:seed --class=AdminSeeder` after migrating.

To try discussions, open `/admin/discussions` in two browser profiles. In a freshly seeded demo, sign in to the second profile with `colleague@example.com` and `password`. Reload to see the other participant's messages.

Mention the other participant in a message. In their profile, open `/admin/collaboration-center`, select **Mentions**, then open the message.

All panels share one session. Only administrators can open `/admin`. The `/app` panel uses Laravel's `auth` middleware and accepts any signed-in user. The `/account` panel requires a verified email address.

Open `/admin/profile` to edit your name or request an email change. The mail log in `storage/logs/laravel.log` contains the confirmation and block links. Open `/account/profile` to try the full panel layout.

If you change the administrator’s email address or password, use the new credentials instead of the defaults shown on the login page. Reseeding keeps the administrator who owns both `north` and `south` and does not reset the account.

Sign out and open `/account/register` to try [registration](../docs/02-panels/05-authentication.md). Open the verification link from `storage/logs/laravel.log` in the same browser. To try password reset, sign out and request a link at `/account/login`.

## Trying panel navigation

On `/admin`, press Tab to reach **Collapse sidebar**, then Enter. Tab to **Settings** and press the down arrow to open the group menu. On `/app`, the same sidebar button hides the entire sidebar. `/workspace/north` uses top navigation instead.

On a narrow screen, open the menu with Enter. Tab and Shift+Tab cycle through the drawer. Escape returns focus to the menu button, and following a link closes the drawer.

## Trying resource lists

Open `/app/project-templates` and click **Name** to sort the shared templates. Any signed-in user can see this list. Only administrators can open `/app/organizations`, which lists the workspaces they own.

Choose **Attach** next to **north** and add **Demo Colleague** as a manager. Add the same person to **south** as a manager too. The role belongs to each membership and doesn't grant access to the workspace.

Choose **View** next to **south** to see its **Members** table with each member's role. Click **Edit** on **Demo Colleague** and change the role to contributor. The edit form changes only the role, not the shared account's name. **Demo Colleague** stays a manager in **north**. Use **Attach** at the top of the page to add another member.

Select **north** or **south** to open that workspace’s project list. Click **New project** and try **Create** with an empty name to see the validation error. Enter a name and brief, then click **Create & create another**. The name clears and the brief stays in the form. Enter another name and click **Create** to open the new project in the editor.

Choose **Project list** and click a row to view the project. As an administrator, click **Edit** and open the editor in two tabs. Rename the project in both and save in one tab. Save in the other to compare your draft with the saved name. To try **Refresh**, edit only the brief in one tab and save a new name in the other. Refresh brings in the new name and keeps your brief.

Open **Website redesign** in **north**. Switch between **Tasks** and **Project Templates** to see the project's own tasks and its linked templates. On **Edit**, the tables appear below the form. Choose **View tasks** to open the [relation page](../docs/08-resources/07-managing-relationships.md).

Switch workspaces to see the other organization’s list. A project’s view and edit URLs return 404 if you change only the workspace slug.

To try losing access, open a project and set your user’s `is_admin` to `false` in the demo database. **Save changes** now denies the update. Restore `is_admin` to `true` when you’re done.

Register a non-administrator at `/account/register` and create a workspace at `/workspace`. The list hides **New project**. Replace `/list` with `/create` in the URL to see the access denial.

## Trying real-time updates

In a separate browser session, register a second account at `/account/register` and set `is_admin` to `true` for that user in the demo database.

Open `/admin/settings` as each administrator to try [presence and field focus](../docs/03-schemas/09-presence.md). Focus **Site name** in one session. The other shows the administrator's name beside the field without showing what they type.

Save a test project at `/admin/projects` and open it in two tabs of the same session. Edit the brief in one tab, rename the project and save in the other, then click **Refresh** in the first tab. The name changes without replacing your draft.

Set `FILAMENT_DEMO_SHARED_PROJECT_ID` in `.env` to the ID next to “Editing project” to share **that project's name with all administrators**. Only the original session can edit it.

Configure `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` in `.env` for publishing. Run `php artisan reverb:start` or use an existing Reverb server. Set `VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"` and point the [browser connection options](../../ui/docs/02-pages-and-schemas.md#receiving-real-time-updates) at a reachable WebSocket endpoint (`wss` on HTTPS pages).

Rebuild the frontend and restart the demo. Reopen `/admin/projects` in two side-by-side windows of the same session. Repeat the edit with both windows visible. The name should update without clicking **Refresh** or switching tabs.

In another administrator's session, only **Shared project** updates. Remove `FILAMENT_DEMO_SHARED_PROJECT_ID` and restart to stop sharing.

## Trying tenancy

Create an account at `/account/register`, then visit `/workspace` to create your first workspace. Open **Workspace profile** to rename it. The URL stays the same. Use **Create workspace** to add another, then search the menu to switch between them.

Open `/workspace/north/projects` and `/workspace/south/projects` in separate tabs as the demo administrator. Save a different project and brief in each, then reload both tabs. The two organizations share a template catalogue but keep their projects separate.

## Trying direct uploads to private S3

The **File uploads** page at `/admin/file-uploads` uses private local storage by default. To send PDFs directly to private S3, set `FILAMENT_DEMO_S3=true` in `.env`. Set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_BUCKET` and `AWS_DEFAULT_REGION`. For path-style S3-compatible storage, set `AWS_ENDPOINT` to an endpoint both the app and the browser can reach, and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Configure the bucket's [CORS, permissions and lifecycle rules](../docs/04-forms/11-upload-policies.md#uploading-directly-to-s3). Never expose server credentials to the frontend.

PDFs up to 5 MiB use one signed `PUT`. Larger PDFs, up to 8 MiB, use multipart uploads with 5 MiB parts. Photos and all saved files stay on the local disk.
