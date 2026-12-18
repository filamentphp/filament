<?php

namespace App\Providers;

use App\Filament\Auth\EmailVerificationPrompt;
use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Filament\Billing;
use App\Filament\Contact;
use App\Filament\Dashboard;
use App\Filament\EmptyStates;
use App\Filament\FileUploads;
use App\Filament\Icons;
use App\Filament\Posts;
use App\Filament\ProjectResource;
use App\Filament\Projects;
use App\Filament\Publishing;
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
use Filament\Facades\FilamentRealtime;
use Filament\Heroicon;
use Filament\Navigation\NavigationGroup;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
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
                EmptyStates::class,
                Icons::class,
                Contact::class,
                Publishing::class,
                Teams::class,
                Projects::class,
                Tables::class,
                FileUploads::class,
                Site::make()->navigationGroup('Settings'),
                Billing::make()->navigationGroup('Settings'),
                Settings::make()->navigationGroup('Settings')->navigationLabel('Preferences'),
            ])
            ->register();

        Panel::make('app')
            ->brandName('App')
            ->middleware(['auth'])
            ->pages([Page::make('dashboard'), Posts::class])
            ->register();

        $templates = Resource::make(ProjectTemplate::class)
            ->scopeToTenant(false)
            ->attributes([Attribute::make('name')]);

        Panel::make('workspace')
            ->brandName('Workspace')
            ->login(Login::class)
            ->canAccessPanel(true)
            ->tenant(Organization::class, slugAttribute: 'slug')
            ->resources([Resource::make(Project::class), $templates])
            ->pages([app(WorkspaceProjects::class, ['templates' => $templates])])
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
