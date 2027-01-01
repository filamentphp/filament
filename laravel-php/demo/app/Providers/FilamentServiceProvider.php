<?php

namespace App\Providers;

use Acme\Billing\BillingPlugin;
use App\Filament\Auth\EmailVerificationPrompt;
use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Filament\Billing;
use App\Filament\Callouts;
use App\Filament\Contact;
use App\Filament\CountryAttribute;
use App\Filament\Dashboard;
use App\Filament\Discussions;
use App\Filament\EmptyStates;
use App\Filament\FileUploads;
use App\Filament\FollowUpCalls;
use App\Filament\Icons;
use App\Filament\Images;
use App\Filament\MembershipAttribute;
use App\Filament\Posts;
use App\Filament\ProductResource;
use App\Filament\Products;
use App\Filament\ProjectAttribute;
use App\Filament\ProjectResource;
use App\Filament\Projects;
use App\Filament\ProjectViews;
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
use App\Models\Task;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Approvals;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\ViewAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\FilamentHistory;
use Filament\Facades\FilamentRealtime;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieTagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\History\Tracking;
use Filament\Infolists\Components\SpatieTagsEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Navigation\NavigationGroup;
use Filament\Page;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Pages\ManageRecords;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\RecordPage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\CollaborationCenter;
use Filament\Schemas\Components\Inbox;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\SpatieTagsColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\UserMenuPosition;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FilamentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::ignoreRoutes();
        config(['fortify.features' => [Features::twoFactorAuthentication(['confirm' => true])]]);
    }

    public function boot(): void
    {
        FilamentHistory::observe(Project::class, Tracking::make()
            ->fields(['name'])
            ->when(static fn (Project $record): bool => $record->organization_id === null));

        if (config('app.shared_project')) {
            FilamentRealtime::observe(Project::class);
        }

        $products = ProductResource::make()
            ->globallySearchable()
            ->recordTitleAttribute('name')
            ->globallySearchableAttributes(['name'])
            ->globalSearchResultDetails(['In stock' => 'stock'])
            ->globalSearchResultUrl(static fn (Record $record): string => '/admin/products?product=' . $record->key);

        Panel::make('admin')
            ->brandName('Admin')
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->sidebarCollapsibleOnDesktop()
            ->databaseNotifications()
            ->login(Login::class)
            ->multiFactorAuthentication(AppAuthentication::make()->recoverable())
            ->profile()
            ->emailChangeVerification()
            ->userMenuItems([
                Action::make('documentation')->icon(Heroicon::BookOpen)->url('https://filamentphp.com/docs')->openUrlInNewTab(),
            ])
            ->canAccessPanel(static fn (User $user): bool => $user->is_admin)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->navigationGroups([
                NavigationGroup::make('Components')->icon(Heroicon::OutlinedRectangleStack)->collapsed(),
                NavigationGroup::make('Forms')->icon(Heroicon::OutlinedPencilSquare)->collapsed(),
                NavigationGroup::make('Settings')->icon(Heroicon::OutlinedCog6Tooth),
            ])
            ->resources([ProjectResource::class, $products])
            ->plugin(BillingPlugin::make()->currency('GBP'))
            ->pages([
                Dashboard::make()->navigationIcon(Heroicon::OutlinedHome)->activeNavigationIcon(Heroicon::Home)->subheading('Your workspace at a glance.'),
                Teams::make()->navigationIcon(Heroicon::OutlinedUsers),
                Projects::make()->navigationIcon(Heroicon::OutlinedFolder),
                Discussions::make()->navigationIcon(Heroicon::OutlinedChatBubbleLeftRight),
                Page::make('collaboration-center')->title('Collaboration center')->navigationIcon(Heroicon::OutlinedInbox)->content([CollaborationCenter::make()]),
                app(Products::class, ['products' => $products])->navigationIcon(Heroicon::OutlinedShoppingBag),
                Page::make('inbox')->navigationIcon(Heroicon::OutlinedInboxStack)->content([Inbox::make()->sources([Approvals::inbox($products)])]),
                Sections::make()->navigationGroup('Components'),
                Callouts::make()->navigationGroup('Components'),
                EmptyStates::make()->navigationGroup('Components'),
                Icons::make()->navigationGroup('Components'),
                Images::make()->navigationGroup('Components'),
                Tables::make()->navigationGroup('Components'),
                Contact::make()->navigationGroup('Forms'),
                Publishing::make()->navigationGroup('Forms'),
                FileUploads::make()->navigationGroup('Forms'),
                Site::make()->navigationGroup('Settings'),
                Billing::make()->navigationGroup('Settings'),
                Settings::make()->navigationGroup('Settings')->navigationLabel('Preferences'),
            ])
            ->register();

        $workspace = Panel::make('workspace');
        $countries = $this->countries();
        Route::middleware('auth')->group($countries->register(...));

        $sharedTemplates = Resource::make(ProjectTemplate::class)
            ->recordTitleAttribute('name')
            ->form(Schema::make()->components([TextInput::make('name')->required()->maxLength(100)]))
            ->actions([CreateAction::make(), ViewAction::make(), EditAction::make(), DeleteAction::make()]);

        $attach = AttachAction::make()
            ->relationship('members', 'name')
            ->authorizeOptionUsing(static fn (User $record): bool => $record->is_admin)
            ->allowPivotAttributes([MembershipAttribute::Role])
            ->preloadRecordSelect()
            ->recordSelect(static fn (Select $select) => $select->hiddenLabel(false)->label(static fn (): string => Lang::string('Member')))
            ->modal(static fn (Modal $modal) => $modal->heading(static fn (): string => Lang::string('Attach member')))
            ->attachAnother(false);

        $organizations = Resource::make(Organization::class)
            ->infolist(Schema::make()->components([TextEntry::make('slug')->label('Workspace')]))
            ->actions([
                $attach->schema([
                    $attach->getRecordSelect(),
                    Select::fromAttribute(MembershipAttribute::Role),
                ]),
                ViewAction::make(),
            ])
            ->relations([
                'members' => RelationManager::make('members')
                    ->title(static fn (): string => Lang::string('Members'))
                    ->readOnly(false)
                    ->lazyLoaded(false)
                    ->table(Table::make()
                        ->columns([
                            TextColumn::make('name')->label(static fn (): string => Lang::string('Name')),
                            TextColumn::fromPivotAttribute(MembershipAttribute::Role),
                        ])
                        ->recordActions([
                            EditAction::make()
                                ->allowPivotAttributes([MembershipAttribute::Role])
                                ->schema([
                                    Select::fromPivotAttribute(MembershipAttribute::Role),
                                ]),
                        ])),
            ]);

        Panel::make('app')
            ->brandName('App')
            ->brandLogo('/images/app-logo.svg')
            ->darkMode(isForced: true)
            ->sidebarFullyCollapsibleOnDesktop()
            ->userMenu(position: UserMenuPosition::Sidebar)
            ->middleware(['auth'])
            ->resources([
                $sharedTemplates
                    ->table(Table::make()
                        ->columns([TextColumn::make('name')->sortable()->searchable()])
                        ->defaultSort('name')
                        ->recordActions([$sharedTemplates->getAction('view'), $sharedTemplates->getAction('edit'), $sharedTemplates->getAction('delete')]))
                    ->pages(['index' => ManageRecords::route('/')
                        ->subheading('These templates are shared across all workspaces.')
                        ->headerActions([$sharedTemplates->getAction('create')])]),
                $organizations
                    ->modelLabel('workspace')
                    ->authorizeResourceUsing(static fn (User $user): bool => $user->is_admin)
                    ->modifyQueryUsing(static fn (Builder $query, User $user) => $query->where('user_id', $user->id))
                    ->table(Table::make()
                        ->columns([TextColumn::make('slug')->label('Workspace')->sortable()])
                        ->recordActions([$organizations->getAction('attach'), $organizations->getAction('view')])
                        ->defaultSort('slug')
                        ->recordUrl(static fn (Record $record): string => $workspace->getResource('projects')->getUrl(tenant: Organization::query()->findOrFail($record->key))))
                    ->pages([
                        'index' => ListRecords::route('/')->subheading('Select a workspace to view its projects.'),
                        'view' => ViewRecord::route('/{record}')->headerActions([$organizations->getAction('attach')]),
                    ]),
                Resource::fromSource($countries)
                    ->table(Table::make()->columns([TextColumn::make('name'), TextColumn::make('region')])->poll('10s'))
                    ->pages(['index' => ListRecords::route('/')]),
            ])
            ->pages([Page::make('dashboard'), Posts::class])
            ->register();

        $templates = Resource::make(ProjectTemplate::class)
            ->scopeToTenant(false)
            ->attributes([Attribute::make('name'), Attribute::make('created_at')])
            ->recordTitleAttribute('name')
            ->authorizeEditUsing(static fn (User $user): bool => $user->is_admin)
            ->form(Schema::make()->components([TextInput::make('name')->required()->maxLength(100)]))
            ->infolist(Schema::make()->components([
                TextEntry::make('name'),
                TextEntry::make('created_at')->label('Created')->dateTime(),
            ]))
            ->actions([ViewAction::make(), EditAction::make()]);
        // Clicking a row opens the view dialog, and Edit links admins to the full edit page.
        $templates
            ->table(Table::make()
                ->columns([TextColumn::make('name')->sortable()])
                ->recordActions([$templates->getAction('view'), $templates->getAction('edit')]))
            ->pages([
                'index' => ListRecords::route('/')->subheading('Templates are shared across all workspaces.'),
                'edit' => EditRecord::route('/{record}/edit'),
            ]);

        $tasks = Table::make()
            ->columns([TextColumn::make('position')->sortable(), TextColumn::make('name')->sortable()])
            ->filters([TextFilter::make('name')])
            ->persistFiltersInSession();

        $projectFields = static fn (): array => [
            TextInput::make('name')->label('Project name')->required()->maxLength(100),
            Section::make()->relationship('brief')->contained(false)->schema([
                TextInput::make('summary')->label('Brief summary')->required()->maxLength(255),
            ]),
        ];
        $projects = Resource::make(Project::class)
            ->authorizeCreateUsing(static fn (User $user): bool => $user->is_admin)
            ->authorizeEditUsing(static fn (User $user): bool => $user->is_admin)
            ->attributes(ProjectAttribute::class)
            ->recordTitleAttribute('name')
            ->relationships(['brief', 'tags'])
            ->relations([
                'tasks' => RelationManager::make('tasks')->table($tasks),
                'templates' => RelationManager::make('templates')->relatedResource($templates),
            ])
            ->lists(['briefed' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->whereHas('brief'))])
            ->dataSource(static fn (DataSource $source) => $source
                ->lists(['briefed'])
                ->only(['name', 'created_at', 'brief.summary']))
            ->infolist(Schema::make()->components([
                Section::make('Project details')->schema([
                    TextEntry::fromAttribute(ProjectAttribute::Name),
                    TextEntry::fromAttribute(ProjectAttribute::CreatedAt)->dateTime(),
                    SpatieTagsEntry::make('tags'),
                    SpatieTagsEntry::make('topics')->type('topic'),
                ])->columns(2),
            ]))
            ->form(Schema::make()->components([
                ...$projectFields(),
                CheckboxList::fromAttribute(ProjectAttribute::Labels)
                    ->helperText(static fn (): string => Lang::string('Urgent is set by the on-call team.'))
                    ->disableOptionWhen(static fn (string $value): bool => $value === 'urgent')
                    ->searchable()
                    ->bulkToggleable()
                    ->columns(4),
                SpatieTagsInput::make('tags'),
                SpatieTagsInput::make('topics')->type('topic'),
                CheckboxList::make('templates')
                    ->label(static fn (): string => Lang::string('Templates'))
                    ->relationship(titleAttribute: 'name')
                    // Every template is shared across workspaces.
                    ->authorizeOptionUsing(static fn (): bool => true)
                    ->columns(['md' => 3]),
            ]))
            ->actions([
                CreateAction::make()
                    ->mutateDataUsing(static fn (array $data, User $user): array => [...$data, 'owner' => (string) $user->id])
                    ->preserveFormDataWhenCreatingAnother(['brief.summary']),
                EditAction::make(),
            ]);

        // Tasks reach the workspace through their project. The project's tasks page lists them, and each task opens under its project.
        $taskResource = Resource::make(Task::class)
            ->parentResource($projects)
            ->scopeToTenant(false)
            ->recordTitleAttribute('name')
            ->form(Schema::make()->components([
                TextInput::make('name')->label('Task name')->required()->maxLength(100),
            ]))
            ->table($tasks)
            ->actions([CreateAction::make(), EditAction::make()])
            ->pages([
                'create' => CreateRecord::route('/create'),
                'edit' => EditRecord::route('/{record}/edit'),
            ]);
        // The tasks table appears on a project's pages, so each link stays under that project.
        $tasks->recordUrl(static fn (Record $record): string => $taskResource->getUrl('edit', ['record' => $record]));

        $workspace->brandName('Workspace')
            ->topNavigation()
            ->unsavedChangesAlerts()
            ->login(Login::class)
            ->multiFactorAuthentication(AppAuthentication::make()->recoverable())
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
                $projects
                    ->table(Table::make()
                        ->columns([
                            TextColumn::make('name')->sortable(),
                            SpatieTagsColumn::make('tags'),
                            SpatieTagsColumn::make('topics')->type('topic'),
                        ])
                        ->filters([
                            // Templates are shared across all workspaces, so every member may filter by any of them.
                            SelectFilter::make('templates')
                                ->relationship('templates', 'name', hasEmptyOption: true)
                                ->authorizeOptionUsing(static fn (): bool => true)
                                ->emptyRelationshipOptionLabel(static fn (): string => Lang::string('No template'))
                                ->multiple()
                                ->searchable()
                                ->preload(),
                        ])
                        ->emptyStateHeading('No projects'))
                    ->pages([
                        'index' => ListRecords::route('/list')
                            ->title('Project list')
                            ->navigationLabel('Project list')
                            ->tabs([
                                'all' => ListTab::make('All projects')->icon(Heroicon::OutlinedFolder)->badge(),
                                'briefed' => ListTab::make('With brief')->list('briefed')->icon(Heroicon::OutlinedDocumentText)->badge(),
                                'unbriefed' => ListTab::make('Without brief')->modifyQueryUsing(static fn (Builder $query) => $query->whereDoesntHave('brief'))->badge(),
                            ])
                            ->headerActions([
                                $projects->getAction('create'),
                                Action::make('openEditor')->label('Open project editor')
                                    ->color('gray')
                                    ->url(static fn (#[RouteParameter] Organization $tenant): string => route('filament.workspace.pages.projects', ['tenant' => $tenant->slug])),
                            ]),
                        'create' => CreateRecord::route('/create'),
                        'edit' => EditRecord::route('/{record}/edit')->headerActions([
                            ReplicateAction::make()->color('gray')
                                ->schema($projectFields())
                                ->mutateRecordDataUsing(static fn (array $data, Project $record): array => [...$data, 'name' => "{$record->name} (copy)"]),
                            Action::make('refresh')->label('Refresh')->color('gray')->refreshForm('edit'),
                            Action::make('summary')->label('Summary')->color('gray')
                                ->url(static fn (Project $record): string => $projects->getUrl('summary', ['record' => $record])),
                            Action::make('tasks')->label('View tasks')->color('gray')
                                ->visible(static fn (Project $record): bool => $projects->canAccessRecordPage('tasks', $record))
                                ->url(static fn (Project $record): string => $projects->getUrl('tasks', ['record' => $record])),
                        ]),
                        'view' => ViewRecord::route('/{record}')->combinedRelationManagerTabsWithContent(),
                        'tasks' => ManageRelatedRecords::route('/{record}/tasks')->relationship('tasks')->relatedResource($taskResource)->headerActions([
                            Action::make('createTask')->label('New task')
                                ->url(static fn (Project $record): string => $taskResource->getUrl('create', ['project' => $record])),
                        ]),
                        'brief' => EditRecord::route('/{record}/edit/brief')->navigationLabel('Brief')->navigationIcon(Heroicon::OutlinedDocumentText)->form([
                            Section::make()->relationship('brief')->contained(false)->schema([
                                TextInput::make('summary')->label('Brief summary')->required()->maxLength(255),
                            ]),
                        ]),
                        'summary' => RecordPage::route('/{record}/summary')
                            ->navigationIcon(Heroicon::OutlinedClipboardDocumentList)
                            ->headerActions([
                                Action::make('editBrief')->label('Edit brief')
                                    ->visible(static fn (Project $record): bool => $projects->canEdit($record))
                                    ->url(static fn (Project $record): string => $projects->getUrl('brief', ['record' => $record])),
                            ])
                            ->content([
                                Text::make(static fn (Project $record): string => $record->brief->summary ?? 'This project has no brief yet.'),
                            ]),
                    ])
                    ->recordSubNavigation(['view', 'edit', 'brief', 'summary', 'tasks'])
                    ->subNavigationPosition(SubNavigationPosition::Top),
                $taskResource,
                $templates,
            ])
            ->pages([
                app(WorkspaceProjects::class, ['templates' => $templates, 'projects' => $projects]),
                Page::make('inbox')->content([Inbox::make()->sources([FollowUpCalls::items(...)])]),
                Page::make('views')->title('Browser views')->content([app(ProjectViews::class)]),
            ])
            ->register();

        Panel::make('account')
            ->brandName('Workspace')
            ->brandLogo('/images/account-logo.svg')
            ->darkModeBrandLogo('/images/account-logo-dark.svg')
            ->favicon('/images/account-favicon.svg')
            ->login()
            ->multiFactorAuthentication(AppAuthentication::make()->recoverable())
            ->profile(isSimple: false)
            ->canAccessPanel(true)
            ->registration(Register::class)
            ->passwordReset()
            ->emailVerification(EmailVerificationPrompt::class)
            ->register();
    }

    private function countries(): DataSource
    {
        $countries = [
            'fr' => ['name' => 'France', 'region' => 'Europe'],
            'it' => ['name' => 'Italy', 'region' => 'Europe'],
            'jp' => ['name' => 'Japan', 'region' => 'Asia'],
            'kr' => ['name' => 'South Korea', 'region' => 'Asia'],
            'ca' => ['name' => 'Canada', 'region' => 'Americas'],
            'br' => ['name' => 'Brazil', 'region' => 'Americas'],
        ];

        return DataSource::make('countries')
            ->attributes(CountryAttribute::class)
            ->recordTitleAttribute('name')
            ->list(RecordList::make()
                ->filters([SelectFilter::make('region')->options(['Europe' => 'Europe', 'Asia' => 'Asia', 'Americas' => 'Americas'])])
                ->searchable(['name'])
                ->splitSearchTerms(false)
                ->defaultSort('name')
                ->paginated([5]))
            ->records(static fn (array $filters, string $sortDirection, ?string $search, ?string $listSearch, ?array $keys): array => collect($countries)
                ->filter(static fn (array $country, string $key): bool => (($filters['region'] ?? $country['region']) === $country['region'])
                    && str_contains(mb_strtolower($country['name']), mb_strtolower($listSearch ?? $search ?? ''))
                    && (($keys === null) || in_array($key, $keys, true)))
                ->sortBy('name', descending: $sortDirection === 'desc')
                ->all());
    }
}
