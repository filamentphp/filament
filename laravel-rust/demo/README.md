# Filament demo for Laravel Rust

A [Laravel Rust](https://laravel.com/rust) application demonstrating Filament panels, forms, custom fields and model persistence. It uses the `filament-laravel` crate in `../filament` and the shared frontend in `../../ui`.

> [!WARNING]
> The login page displays the shared demo credentials. Use disposable data only. Filament for Laravel Rust is unreleased and experimental, with no compatibility guarantees.

## Running the demo

From the monorepo root in an Amp orb, run:

```bash
.agents/demo start laravel-rust
```

If you install the demo's frontend dependencies manually, run `npm ci` followed by `npm run postinstall` in `laravel-rust/demo`. The demo blocks automatic install scripts, so the second command copies Filament's UI and the billing plugin for type checking.

For application setup, see the [installation guide](../docs/01-introduction/02-installation.md). The demo's `tests/` directory shows how to test its panels over HTTP.

## Trying authentication

On first use, sign in at `/admin` with `admin@example.com` and `password`. The orb seeds this verified administrator on startup. Outside an orb, run `cargo run -- db:seed admin` after migrating.

To try discussions, open `/admin/discussions` in two browser profiles. In a freshly seeded demo, sign in to the second profile with `colleague@example.com` and `password`. Reload to see the other participant's messages.

Mention the other participant in a message. In their profile, open `/admin/collaboration-center`, select **Mentions**, then open the message.

All four panels share one session. Only administrators can open `/admin`. The `/app` panel uses Laravel's `Authenticate` middleware and accepts any signed-in user. The `/account` panel requires a verified email address.

Open `/admin/profile` to try the simple profile page or `/account/profile` to see the same account in the panel layout. An email change on the admin profile sends a confirmation link to the new address and a link to block the change to the old one.

If you change the administrator’s email address or password, use the new credentials instead of the defaults shown on the login page. Reseeding keeps the administrator who owns both `north` and `south` and does not reset the account.

Sign out and open `/account/register` to try [registration](../docs/02-panels/05-authentication.md). Open the verification link from the application log in the same browser. To try password reset, sign out and request a link at `/account/login`. The orb processes mail immediately. With the default database queue outside an orb, run `cargo run -- queue:work`.

## Trying panel navigation

On `/admin`, press Tab to reach **Collapse sidebar**, then Enter. Tab to **Settings** and press the down arrow to open the group menu. On `/app`, the same sidebar button hides the entire sidebar. `/workspace/north` uses top navigation instead.

On a narrow screen, open the menu with Enter. Tab and Shift+Tab cycle through the drawer. Escape returns focus to the menu button, and following a link closes the drawer.

## Trying resource lists

Open `/app/project-templates` and click **Name** to sort the shared templates. Any signed-in user can see this list. Only administrators can open `/app/organizations`, which lists the workspaces they own.

Choose **Attach** next to **north** and add **Demo Colleague** as a manager. Add the same person to **south** as a manager too. The role belongs to each membership and doesn't grant access to the workspace.

Choose **View** next to **south** to see its **Members** table with each member's role. Click **Edit** on **Demo Colleague** and change the role to contributor. The edit form changes only the role, not the shared account's name. **Demo Colleague** stays a manager in **north**. Use **Attach** at the top of the page to add another member.

Select **north** or **south** to open that workspace’s project list. Click **New project** and try **Create** with an empty name to see the validation error. Enter a name and brief, then click **Create & create another**. The name clears and the brief stays in the form. Enter another name and click **Create** to open the new project in the editor.

Choose **Project list** and open a row to see the project name and creation date. As an administrator, click **Edit** and open the editor in two tabs. Rename the project in both and save in one tab. Save in the other to compare your draft with the saved name. To try **Refresh**, edit only the brief in one tab and save a new name in the other. Refresh brings in the new name and keeps your brief.

Switch workspaces to see the other organization’s list. A project’s view and edit URLs return 404 if you change only the workspace slug.

To try losing access, open the editor and set your user’s `is_admin` to `false` in the demo database. **Save changes** now denies the update and the view page hides **Edit**. Restore `is_admin` to `true` when you’re done.

Register a non-administrator at `/account/register` and create a workspace at `/workspace`. The list hides **New project**. Replace `/list` with `/create` in the URL to see the access denial.

## Trying real-time updates

Sign in as the demo administrator and save a test project at `/admin/projects`. Open it in two tabs of the same session. Edit the brief in one tab, rename the project and save in the other, then click **Refresh** in the first tab. The name changes without replacing your draft.

Set `FILAMENT_DEMO_SHARED_PROJECT_ID` in `.env` to the ID next to “Editing project”. Only signed-in administrators can see the shared name. The tasks, brief and editing controls stay private to the owner's session.

Configure `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` in `.env` to publish to an existing Reverb server. Point the [browser connection options](../../ui/docs/02-pages-and-schemas.md#receiving-real-time-updates) at a reachable WebSocket endpoint (`VITE_REVERB_SCHEME=https` on HTTPS pages).

Rebuild the frontend and restart the demo. Reopen `/admin/projects` in two side-by-side windows of the same session. Repeat the edit with both windows visible. The name should update without clicking **Refresh** or switching tabs.

In a separate browser session, register a second account at `/account/register` and set `is_admin` to `true` for that user in the demo database.

Open `/admin/settings` as each administrator to try [presence and field focus](../docs/03-schemas/09-presence.md). Focus **Site name** in one session. The other shows the administrator's name beside the field without showing what they type.

Open `/admin/projects` as each administrator, keeping both windows visible. Rename the project and click **Save project** in the owner's original session. **Shared project** should update in the other window without reloading. Remove `FILAMENT_DEMO_SHARED_PROJECT_ID` and restart to stop sharing.

## Trying tenancy

As the demo administrator, open `/workspace/north/projects` and `/workspace/south/projects` in separate tabs. Save a project and brief in each. The two [organizations](../docs/02-panels/06-tenancy.md) share templates but keep their projects separate.

Run `cargo run -- db:seed projects`, then open **Website redesign** at `/workspace/north/projects/list`. See the project's tasks and shared templates in [relation managers](../docs/08-resources/07-managing-relationships.md), or open the separate tasks page.

Use the workspace menu to search for another workspace, rename the current one in **Workspace profile**, or choose **Create workspace**. A new account visiting `/workspace` goes straight to the creation form. Saving opens the new workspace's project list.

## Trying direct uploads to private S3

The **File uploads** page uses the private `local` disk by default. To send PDFs directly to a disposable private bucket, set `FILAMENT_DEMO_S3=true` and configure Laravel Rust's `s3` disk with `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`. For path-style S3-compatible storage set `AWS_ENDPOINT` to an origin both the app and browser can reach and `AWS_USE_PATH_STYLE_ENDPOINT=true`. Leave `AWS_URL` unset. Configure [bucket access, CORS and cleanup](../docs/04-forms/11-upload-policies.md#using-private-s3-storage), including a lifecycle rule to abort incomplete multipart uploads. Don't expose this public demo with production credentials or data.

Restart the application after changing its environment. PDFs up to 5 MiB use one signed PUT. Larger PDFs up to 8 MiB use native multipart uploads with 5 MiB parts. Photos and all permanent files stay local.
