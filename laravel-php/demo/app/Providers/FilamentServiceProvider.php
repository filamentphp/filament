<?php

namespace App\Providers;

use App\Filament\Auth\EmailVerificationPrompt;
use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Filament\Billing;
use App\Filament\Callouts;
use App\Filament\Contact;
use App\Filament\Dashboard;
use App\Filament\Discussions;
use App\Filament\EmptyStates;
use App\Filament\FileUploads;
use App\Filament\FollowUpCalls;
use App\Filament\Icons;
use App\Filament\Posts;
use App\Filament\ProjectResource;
use App\Filament\Projects;
use App\Filament\Publishing;
use App\Filament\RegisterOrganization;
use App\Filament\Sections;
use App\Filament\Settings;
use App\Filament\Site;
use App\Filament\Tables;
use App\Filament\Teams;
use App\Filament\WorkspaceProjects;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectTemplate;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\FilamentRealtime;
use Filament\Heroicon;
use Filament\Navigation\NavigationGroup;
use Filament\Page;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Inbox;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\ServiceProvider;

class FilamentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (config('app.shared_project')) {
            FilamentRealtime::observe(Project::class);
        }

        Panel::make('admin')
            ->brandName('Admin')
            ->databaseNotifications()
            ->login(Login::class)
            ->profile()
            ->emailChangeVerification()
            ->canAccessPanel(static fn (User $user): bool => $user->is_admin)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->navigationGroups([NavigationGroup::make('Settings')->icon(Heroicon::OutlinedCog6Tooth)])
            ->resources([ProjectResource::class])
            ->pages([
                Dashboard::make()->navigationIcon(Heroicon::OutlinedHome)->activeNavigationIcon(Heroicon::Home)->subheading('Your workspace at a glance.'),
                Sections::class,
                Callouts::class,
                EmptyStates::class,
                Icons::class,
                Contact::class,
                Publishing::class,
                Teams::class,
                Projects::class,
                Discussions::class,
                Tables::class,
                FileUploads::class,
                Site::make()->navigationGroup('Settings'),
                Billing::make()->navigationGroup('Settings'),
                Settings::make()->navigationGroup('Settings')->navigationLabel('Preferences'),
            ])
            ->register();

        $workspace = Panel::make('workspace');

        Panel::make('app')
            ->brandName('App')
            ->middleware(['auth'])
            ->resources([
                Resource::make(ProjectTemplate::class)
                    ->table(Table::make()->columns([TextColumn::make('name')->sortable()])->defaultSort('name'))
                    ->pages(['index' => ListRecords::route('/')->subheading('These templates are shared across all workspaces.')]),
                Resource::make(Organization::class)
                    ->modelLabel('workspace')
                    ->authorizeResourceUsing(static fn (User $user): bool => $user->is_admin)
                    ->modifyQueryUsing(static fn (Builder $query, User $user) => $query->where('user_id', $user->id))
                    ->table(Table::make()
                        ->columns([TextColumn::make('slug')->label('Workspace')->sortable()])
                        ->defaultSort('slug')
                        ->recordUrl(static fn (Record $record): string => $workspace->getResource('projects')->getUrl(tenant: Organization::query()->findOrFail($record->key))))
                    ->pages(['index' => ListRecords::route('/')->subheading('Select a workspace to view its projects.')]),
            ])
            ->pages([Page::make('dashboard'), Posts::class])
            ->register();

        $templates = Resource::make(ProjectTemplate::class)
            ->scopeToTenant(false)
            ->attributes([Attribute::make('name')]);

        $workspace->brandName('Workspace')
            ->login(Login::class)
            ->canAccessPanel(true)
            ->tenant(Organization::class, slugAttribute: 'slug')
            ->tenantRegistration(RegisterOrganization::make()
                ->redirectUrl(static fn (Organization $tenant): string => $workspace->getResource('projects')->getUrl(tenant: $tenant)))
            ->tenantProfile(EditTenantProfile::make()->label('Workspace profile'))
            ->searchableTenantMenu()
            ->tenantMenuItems([
                Action::make('workspaces')->icon(Heroicon::Squares2x2)->url('/app/organizations')
                    ->visible(static fn (#[CurrentUser] User $user): bool => $user->is_admin),
            ])
            ->resources([
                Resource::make(Project::class)
                    ->table(Table::make()->columns([TextColumn::make('name')->sortable()])->emptyStateHeading('No projects'))
                    ->pages([
                        'index' => ListRecords::route('/list')
                            ->title('Project list')
                            ->navigationLabel('Project list')
                            ->headerActions([
                                Action::make('openEditor')->label('Open project editor')
                                    ->url(static fn (#[RouteParameter] Organization $tenant): string => route('filament.workspace.pages.projects', ['tenant' => $tenant->slug])),
                            ]),
                    ]),
                $templates,
            ])
            ->pages([
                app(WorkspaceProjects::class, ['templates' => $templates]),
                Page::make('inbox')->content([Inbox::make()->sources([FollowUpCalls::items(...)])]),
            ])
            ->register();

        Panel::make('account')
            ->brandName('Workspace')
            ->login()
            ->profile(isSimple: false)
            ->canAccessPanel(true)
            ->registration(Register::class)
            ->passwordReset()
            ->emailVerification(EmailVerificationPrompt::class)
            ->register();
    }
}
