<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actor;
use Filament\Alignment;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\Pages\Login;
use Filament\Breakpoint;
use Filament\Collaboration\Discussion;
use Filament\Color;
use Filament\Context;
use Filament\Contracts\HasColor;
use Filament\Contracts\HasDescription;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use Filament\Contracts\Plugin;
use Filament\Expression;
use Filament\Facades\FilamentHistory;
use Filament\Facades\FilamentRealtime;
use Filament\FontFamily;
use Filament\FontWeight;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateRangePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\RichEditor\TextColor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TextInput\Mask;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Enums\DateRangePreset;
use Filament\Forms\FormState;
use Filament\Forms\Get;
use Filament\Forms\SelectOption;
use Filament\Forms\SelectOptionPage;
use Filament\Forms\Set;
use Filament\GridDirection;
use Filament\Heroicon;
use Filament\History;
use Filament\History\Change;
use Filament\History\Tracking;
use Filament\IconPosition;
use Filament\IconSize;
use Filament\Infolists\Components\ColorEntry;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\QueryBuilder\Constraints\BooleanConstraint;
use Filament\QueryBuilder\Constraints\DateConstraint;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TernaryFilter;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\Chart;
use Filament\Schemas\Components\CollaborationCenter;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Dropdown;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group as SchemaGroup;
use Filament\Schemas\Components\Icon;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Inbox;
use Filament\Schemas\Components\InboxItem;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Timeline;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\HeadingLevel;
use Filament\Schemas\Method;
use Filament\Schemas\TableColumn;
use Filament\Schemas\TimelinePage;
use Filament\SimplePage;
use Filament\Size;
use Filament\SlideOverPosition;
use Filament\Support\Exceptions\Halt;
use Filament\Support\State\LazyLoadedStateGroup;
use Filament\Tables\Actions\HeaderActionsPosition;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Components\Filters;
use Filament\Tables\Components\HeaderActions;
use Filament\Tables\Components\Heading;
use Filament\Tables\Components\Pagination;
use Filament\Tables\Components\Toolbar;
use Filament\Tables\Components\ToolbarActions;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Filament\TextSize;
use Filament\Upload;
use Filament\Width;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Validation\ValidationException;
use Opis\JsonSchema\Validator;

class ConformanceHeroBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'hero';
    }

    public static function getIcon(): string
    {
        return 'heroicon-o-photo';
    }

    public static function configureEditorAction(Action $action): Action
    {
        return $action->schema([
            TextInput::make('heading')->required(),
            TextInput::make('owner')->default('staff')->disabled()->submittedWhenDisabled(),
        ]);
    }

    public static function toPreviewHtml(array $config): string
    {
        return static::toHtml($config, []);
    }

    public static function toHtml(array $config, array $data): string
    {
        $heading = is_string($config['heading'] ?? null) ? $config['heading'] : '';

        return '<h2 class="hero">' . e($heading) . '</h2>';
    }
}

class ConformanceDividerBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'divider';
    }

    public static function configureEditorAction(Action $action): Action
    {
        return $action->requiresConfirmation();
    }
}

class ConformanceLocale
{
    use Localizable;

    public function handle(Request $request, Closure $next): mixed
    {
        return $this->withLocale($request->headers->get('X-Locale'), static fn () => $next($request));
    }
}

class ConformanceTimelineSource implements TimelineSource
{
    public function __construct(
        private readonly string $key,
    ) {}

    public function getKey(): string
    {
        return $this->key;
    }

    public function getType(): string
    {
        return 'text';
    }

    public function getMethods(): array
    {
        return ['post' => Method::write(fn (): string => $this->key)];
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        if ($this->key === 'private') {
            return null;
        }

        $older = $cursor === 'older' || $focus === '1';

        return new TimelinePage([[
            'id' => $older ? '1' : '2',
            'occurredAt' => $older ? '2026-01-01T00:00:00.000000Z' : '2026-01-02T00:00:00.000000Z',
            'data' => ['text' => $this->key],
        ]], $older ? null : 'older', ['label' => $this->key]);
    }
}

class ConformanceStatusColumn extends Column
{
    public function getType(): string
    {
        return 'status-column';
    }
}

dataset('conformance cases', static function (): iterable {
    $root = __DIR__ . '/../../../conformance/cases';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'json') {
            continue;
        }
        $name = substr($file->getPathname(), strlen($root) + 1, -5);
        yield $name => [$name];
    }
});

it('passes the shared HTTP contract', function (string $name): void {
    // The Laravel Rust and Laravel Go hosts run in debug mode, which leaves out error notifications.
    config(['auth.providers.users.model' => User::class]);
    ConformanceFixture::panel()->register();
    ConformanceFixture::navigationPanel()->register();
    Panel::make('sidebar')->brandName('Shop')->errorNotifications(false)
        ->sidebarCollapsibleOnDesktop(static fn (Context $context): bool => $context->request->query('layout') === 'icons')
        ->sidebarFullyCollapsibleOnDesktop(static fn (Context $context): bool => $context->request->query('layout') === 'full')
        ->collapsibleNavigationGroups(false)
        ->navigationGroups([
            NavigationGroup::make('Sales')->collapsible()->collapsible(null),
            NavigationGroup::make('Settings')->collapsed(),
        ])
        ->pages([
            Page::make('orders')->navigationGroup('Sales'),
            Page::make('billing')->navigationGroup('Settings'),
            SimplePage::make('welcome'),
        ])
        ->register();
    Panel::make('top')->brandName('Support')->errorNotifications(false)->topNavigation()->register();
    Panel::make('drafts')->brandName('Drafts')->errorNotifications(false)
        ->unsavedChangesAlerts(static fn (Context $context): bool => $context->request->query->has('alerts'))
        ->pages([
            Page::make('notes')->unsavedDataChangesAlert(),
            Page::make('reports')->content([
                Action::make('share')->modal(Modal::make()),
                Action::make('archive')->modal(Modal::make()->unsavedChangesAlert(false)),
            ]),
        ])
        ->register();
    Panel::make('shop')->errorNotifications(false)->pages([
        Page::make('archive')->registerNavigation(false),
        Page::make('orders')->navigationGroup('Sales')->navigationParentItem('manage')->navigationBadge(static fn (): int => 0)->navigationBadgeColor('warning')->navigationBadgeTooltip('Outstanding orders'),
        Page::make('returns')->navigationGroup('Sales')->navigationSort(4),
        Page::make('orphan')->navigationGroup('Other')->navigationParentItem('manage'),
    ])->navigationItems([
        NavigationItem::make('Help')->url('https://example.org/help', shouldOpenInNewTab: true)->icon('heroicon-o-question-mark-circle')->extraAttributes(['data-track' => 'help']),
        NavigationItem::make('Manage')->key('manage')->group('Sales')->childItems([NavigationItem::make('Export')->url('/export')->sort(2)]),
        NavigationItem::make('Support')->url('/support')->group('Sales')->sort(5)->badge('New', 'success'),
        NavigationItem::make('Hidden')->url('/hidden')->group('Empty')->hidden(),
    ])->register();
    Schema::make('directory')->inputs(['team' => ['required', 'in:north,south']])->components([
        Form::make('filters')->submitAction(false)->schema([
            TextInput::make('country'),
            Select::make('owner')
                ->searchable()
                ->options(static fn (Context $context, ?string $search): array => $search === null ? [] : ['1' => $search . ' in ' . $context->get('country')])
                ->getOptionLabelsUsing(static fn (): array => []),
        ]),
        app(ConformanceNode::class, ['type' => 'directory'])->key('summary')->methods([
            'team' => Method::make(static fn (Context $context): string => $context->request->query('team')),
            'save' => Method::write(static fn (): never => throw new LogicException('Unexpected write.')),
        ]),
    ])->register();
    Panel::make('staff')->errorNotifications(false)->brandName('Staff')->login()->canAccessPanel(true)->register();
    Panel::make('secure')->canAccessPanel(true)->multiFactorAuthentication(static fn () => AppAuthentication::make()->recoverable(), isRequired: true)->register();
    Panel::make('projects')->errorNotifications(false)->brandName('Projects')->login(ConformanceLogin::class)->canAccessPanel(true)->profile()->revealablePasswords(false)->register();
    Panel::make('plugins')->errorNotifications(false)->plugin(ConformancePlugin::make()->currency('GBP'))->pages([Page::make('overview')])->register();
    $contract = json_decode(file_get_contents(__DIR__ . '/../../../conformance/contract.schema.json'), flags: JSON_THROW_ON_ERROR);
    $validator = new Validator;

    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/cases/' . $name . '.json'), flags: JSON_THROW_ON_ERROR);

    if (array_any($case->steps, static fn (stdClass $step): bool => isset($step->request->file))) {
        Storage::fake('local');
    }

    $uploaded = null;
    $realtimeScope = null;
    $navigationScope = null;
    $editBaseline = null;
    $detailsBaseline = null;
    $comparison = null;

    if (str_starts_with($name, 'persistence/') || str_starts_with($name, 'history/')) {
        DB::statement('CREATE TABLE conformance_eloquent_posts (id INTEGER PRIMARY KEY, title TEXT, owner TEXT)');
        ConformanceEloquentPost::query()->insert(['id' => 7, 'title' => 'Original', 'owner' => 'not for the browser']);
    }

    if (str_starts_with($name, 'checkbox-list/relationship-') || ($name === 'tables/relationship-select-filters')) {
        ConformanceFixture::seedMemberRoles();
    }

    if ($name === 'tables/relationship-select-filters') {
        ConformanceFixture::seedMemberRoleFilters();
    }

    if (str_starts_with($name, 'history/')) {
        (require __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php')->up();
        FilamentHistory::observe(ConformanceEloquentPost::class, Tracking::make()->fields(['title'])->withoutValues(['owner']));
        $post = ConformanceEloquentPost::findOrFail(7);
        Change::make('import')->performedBy(Actor::process('catalog'))->reason('New brief')->group('batch-7')
            ->run(static fn () => $post->forceFill(['title' => 'Revised', 'owner' => 'private'])->save());
        DB::beginTransaction();
        $post->forceFill(['title' => 'Rolled back'])->save();
        DB::rollBack();
    }

    foreach ($case->steps as $step) {
        $request = $step->request;

        if (($request->json->editBaseline ?? null) === '$editBaseline') {
            $request->json->editBaseline = $editBaseline ?? throw new LogicException('No previous edit form.');
        }

        if (($request->json->editBaseline ?? null) === '$detailsBaseline') {
            $request->json->editBaseline = $detailsBaseline ?? throw new LogicException('No previous details form.');
        }

        if (($request->json->resolutions->headline->token ?? null) === '$comparison') {
            $request->json->resolutions->headline->token = $comparison ?? throw new LogicException('No previous comparison.');
        }

        if (($request->json->arguments->scope ?? null) === '$realtimeScope') {
            $request->json->arguments->scope = $realtimeScope ?? throw new LogicException('No real-time subscription.');
        }

        if (($request->json->arguments->scope ?? null) === '$navigationScope') {
            $request->json->arguments->scope = $navigationScope ?? throw new LogicException('No navigation subscription.');
        }

        foreach ([$request, $step->response] as $message) {
            if (($message->json->reference ?? null) === '$upload') {
                $message->json->reference = $uploaded ?? throw new LogicException('No previous upload.');
            }
        }

        if (($request->json->state->cover ?? null) === '$upload') {
            $request->json->state->cover = $uploaded ?? throw new LogicException('No previous upload.');
        }

        $files = [];

        if (isset($request->file)) {
            $file = $request->file;
            $files['file'] = UploadedFile::fake()->createWithContent($file->name, pack('C*', ...$file->bytes))->mimeType($file->type);
        }

        $headers = ['Accept' => 'application/json', 'Content-Type' => $files === [] ? 'application/json' : 'multipart/form-data', ...(array) ($request->headers ?? [])];
        $server = [];

        foreach ($headers as $header => $value) {
            $header = strtoupper(str_replace('-', '_', $header));
            $server[in_array($header, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $header : 'HTTP_' . $header] = $value;
        }
        $body = isset($request->json) ? json_encode($request->json, JSON_THROW_ON_ERROR) : ($request->body ?? '');
        $response = $this->call($request->method, $request->path, parameters: (array) ($request->fields ?? []), files: $files, server: $server, content: $body);
        $expected = $step->response;
        $response->assertStatus($expected->status);

        foreach ((array) ($expected->headers ?? []) as $header => $value) {
            $value === '$any' ? $response->assertHeader($header) : $response->assertHeader($header, $value);
        }

        if ($request->method === 'GET' && $request->path === '/admin/persistence') {
            $editBaseline = $response->json('props.page.schema.1.props.editBaseline');
            $detailsBaseline = $response->json('props.page.schema.2.props.editBaseline');
        } elseif ($request->method === 'GET' && $request->path === '/admin/manual-edit') {
            $editBaseline = $response->json('props.page.schema.0.props.editBaseline');
        } elseif (($request->json->component ?? null) === 'details') {
            $detailsBaseline = $response->json('editBaseline') ?? $detailsBaseline;
        }

        if (in_array($request->path, ['/admin/persistence', '/admin/manual-edit'], true) && $response->isOk() && $response->json('conflict.fields.0.token') !== null) {
            $comparison = $response->json('conflict.fields.0.token');
        }

        if ($request->method === 'GET' && in_array($request->path, ['/admin/record-updates', '/admin/shipment', '/admin/live-tasks', '/admin/live-list'], true)) {
            $realtimeScope = $response->json('props.page.schema.0.realtime.scope');
        }

        if ($request->method === 'GET' && $response->json('props.panel.realtimeNavigationBadges.0.scope') !== null) {
            $navigationScope = $response->json('props.panel.realtimeNavigationBadges.0.scope');
        }

        if (isset($request->file) && $response->status() === 201) {
            $uploaded = $response->json('reference');
            expect($uploaded)->toStartWith('tmp:');
        }

        if (isset($expected->json)) {
            ConformanceFixture::match($expected->json, json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR));
        }

        if ($response->isSuccessful() && ($request->method === 'POST' || str_starts_with($request->path, '/_schemas/'))) {
            $type = $request->method === 'GET' ? 'EmbeddedSchema' : (isset($server['HTTP_X_FILAMENT_UPLOAD']) ? 'UploadFile' : 'MethodResponse');
            $schema = clone $contract;
            $schema->{'$ref'} = '#/definitions/' . $type;
            expect($validator->validate(json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR), $schema)->isValid())->toBeTrue("Invalid {$type}");
        } elseif ($response->status() === 200 && ($headers['X-Inertia'] ?? null) === 'true') {
            $props = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->props;

            foreach (['Panel' => $props->panel, 'Page' => $props->page] as $type => $value) {
                $schema = clone $contract;
                $schema->{'$ref'} = '#/definitions/' . $type;
                expect($validator->validate($value, $schema)->isValid())->toBeTrue("Invalid {$type} props");
            }
        }
    }
})->with('conformance cases');

/** Adds a page that shows the panel's currency, as a billing package's plugin would. */
class ConformancePlugin implements Plugin
{
    protected string $currency = 'USD';

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(app(static::class)->getId());
    }

    public function getId(): string
    {
        return 'conformance';
    }

    public function currency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            Page::make('revenue')->content([
                Text::make(static fn (): string => 'Revenue in ' . ConformancePlugin::get()->getCurrency()),
            ]),
            Page::make('private')->authorizeAccess(Response::deny())->content([Form::make('details')->schema([TextInput::make('name')])]),
        ]);
    }

    public function boot(Panel $panel): void {}
}

class ConformanceLogin extends Login
{
    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent()->label('Work email')->helperText('Use your company address.'),
            $this->getPasswordFormComponent(),
        ]);
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            $this->getHeaderComponent()->heading('Welcome back'),
            Section::make()->schema([
                Text::make('Sign in to view your projects.'),
                $this->getFormContentComponent()
                    ->submitActionLabel('Continue')
                    ->submitAction(static fn (Action $action): Action => $action->icon(Heroicon::ArrowRight)->color('success'))
                    ->submitUsing(static function (array $data): void {
                        if ($data['email'] !== 'asha@example.com') {
                            throw ValidationException::withMessages(['email' => 'Use your company address.']);
                        }
                    }),
            ]),
        ]);
    }
}

class ConformanceFixture
{
    public static function panel(): Panel
    {
        config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        FilamentRealtime::observe(ConformanceEloquentPost::class)->scopeUsing(static fn (): string => 'reader');
        $metrics = LazyLoadedStateGroup::make('metrics')->state(static fn (): array => ['rank' => null, 'flag' => false, 'score' => 0]);
        $models = static fn (): TextInput => TextInput::make('model')->datalist(static fn (Context $context): array => match ($context->getString('manufacturer')) {
            'Ford' => ['Fiesta', 'Focus'],
            'Toyota' => ['Corolla', 'Yaris'],
            default => [],
        });
        $nested = static::recordingForm('nested', [
            TextInput::make('country'),
            Section::make('Address')->key('address')->statePath('address')->afterStateUpdated(static fn (Context $context) => $context->set('/summary', 'After ' . $context->get('/address.postcode')))->schema([
                TextInput::make('country'),
                TextInput::make('city')->required()->afterStateUpdated(static fn (Context $context) => $context->set('postcode', implode(' ', [$context->get('city'), $context->get('country'), $context->get('../country'), $context->get('/country')]))),
                TextInput::make('postcode'),
            ]),
            TextInput::make('summary'),
        ]);
        $touch = static fn (string $name): Closure => static fn (Context $context) => $context->set('touched', $name);
        $quiet = static::recordingForm('quiet', [
            TextInput::make('plain'),
            TextInput::make('locked')->disabled()->submittedWhenDisabled()->afterStateUpdated($touch('locked')),
            Section::make('Locked')->disabled()->schema([TextInput::make('inner')->submittedWhenDisabled()->afterStateUpdated($touch('inner'))]),
            TextInput::make('touched'),
        ])->fillUsing(static fn (): array => ['locked' => 'kept', 'inner' => 'kept']);

        $tool = static fn (string $key): Component => (new class extends Component
        {
            public function getType(): string
            {
                return 'tool';
            }
        })->key($key)->methods([
            'peek' => Method::make(static function (Context $context): mixed {
                $value = $context->get('name');
                $context->set('name', 'Dropped');

                return $value;
            }),
            'fill' => Method::write(static fn (Context $context) => $context->set('name', 'Filled')),
        ]);

        $lockResolution = static::recordingForm('lock_resolution', [
            TextInput::make('status')->default('draft')->disabled(static fn (Context $context): bool => $context->getString('status') === 'approved')
                ->afterStateUpdated(static fn (Context $context) => $context->set('status', 'approved')),
            TextInput::make('secret')->default('visible')->hidden(static fn (Context $context): bool => $context->getString('secret') === 'hidden'),
            TextInput::make('first')->default('off')->disabled(static fn (Context $context): bool => $context->getString('second') === 'on'),
            TextInput::make('second')->default('off')->disabled(static fn (Context $context): bool => $context->getString('first') === 'on'),
            TextInput::make('plan')->hidden(),
            TextInput::make('nickname')->disabled(static fn (Context $context): bool => $context->getString('plan') !== 'pro'),
            $tool('approver')->methods(['approve' => Method::write(static fn (Context $context) => $context->set('status', 'approved'))]),
        ])->fillUsing(static fn (): array => ['plan' => 'pro', 'nickname' => 'old']);

        $documents = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['image/png'])->maxSize(1)
            ->previewUrlUsing(static fn (): string => '')
            ->getDownloadableFileUrlUsing(static fn (): string => " \u{A0}\u{FEFF}");
        $receipts = Upload::make('receipts')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['image/png'])->maxSize(1)
            ->rateLimit(1)
            ->metadataRateLimit(2);
        $restricted = Upload::make('restricted')->scopeUsing(static fn (): null => null)->acceptedFileTypes(['image/png'])->maxSize(1);

        $countries = Resource::fromSource(DataSource::make('countries')
            ->list(RecordList::make()->searchable(['name'])->sorts(['name'])->paginated([1, 2]))
            ->records(static fn (?string $listSearch, string $sortDirection): array => collect([
                'hidden' => ['name' => 'Australia', 'region' => 'Oceania'],
                '007' => ['name' => 'Canada', 'region' => 'Americas'],
                0 => ['name' => 'Japan', 'region' => 'Asia'],
            ])
                ->filter(static fn (array $country): bool => str_contains($country['name'], $listSearch ?? ''))
                ->sortBy('name', descending: $sortDirection === 'desc')->all()))
            ->authorizeRecordUsing(static fn (Record $record): bool => $record->key !== 'hidden')
            ->attributes([Attribute::make('name')->sortable(), Attribute::make('region')])
            ->table(Table::make()->columns([TextColumn::make('name'), TextColumn::make('region')])->poll('10s'));

        return Panel::make('admin')->middleware([ConformanceLocale::class])->errorNotifications(false)->realtimeNavigationBadges(['posts'])->resources([
            $countries,
            Resource::make(ConformanceEloquentPost::class)->slug('posts')->authorizeResourceUsing(static fn (): bool => ! request()->hasHeader('X-Hide-Posts'))->attributes([
                Attribute::make('title')->readable(static fn (): bool => ! request()->hasHeader('X-Hide-Title')),
                Attribute::make('owner'),
            ]),
        ])->pages([static::primaryPage([
            Form::make('form')->schema([
                Section::make('Profile')->description('Who you are')->schema([
                    TextInput::make('name')->required()->maxLength(10)->placeholder('Your name'),
                    TextInput::make('email')->email(),
                ]),
                Select::make('country')->required()->options([
                    SelectOption::make('fr', 'France'), SelectOption::make('us', 'United States'), SelectOption::make('de', 'Germany')->disabled(),
                ]),
                Select::make('tags')->multiple()->options(['a' => 'A', 'b' => 'B']),
                Select::make('owner')->searchable()->options(static fn (Context $context, ?string $search): array => $search === null ? [] : ['1' => $search . ' in ' . ($context->get('country') ?? '-')])
                    ->getOptionLabelsUsing(static fn (array $values): array => array_map(static fn (string $value): SelectOption => SelectOption::make($value, 'User ' . $value), $values)),
                Select::make('reviewers')->multiple()->searchable()->options(static fn (?string $search): array => [])
                    ->getOptionLabelsUsing(static fn (array $values): array => array_map(static fn (string $value): SelectOption => SelectOption::make($value, 'User ' . $value), $values)),
                Select::make('secret')->hidden()->searchable()->options(static fn (?string $search): array => $search === null ? [] : ['1' => 'One'])
                    ->getOptionLabelsUsing(static fn (array $values): array => array_map(static fn (string $value): SelectOption => SelectOption::make($value, $value), $values)),
                TextInput::make('city')->live()->afterStateUpdated(static fn (Context $context) => $context->set('summary', 'Lives in ' . $context->getString('city'))),
                TextInput::make('summary'),
                Repeater::make('members')->defaultItems(0)->cloneable()->schema([TextInput::make('name')->required()]),
                Section::make('Locked')->key('locked')->disabled()->schema([Repeater::make('archived')->defaultItems(0)->schema([TextInput::make('name')])]),
            ]),
            $nested, $quiet,
            Form::make('rejecting')->schema([TextInput::make('name')])->submitUsing(static fn (): never => throw ValidationException::withMessages(['name' => 'The name is taken.'])),
            Form::make('lifecycle')->fillUsing(static fn (): array => ['name' => '  Harbor  '])->schema([
                TextInput::make('name')->default('unused')->disabled()->submittedWhenDisabled()
                    ->fillUsing(static fn (string $state): string => 'filled:' . strtolower(trim($state)))
                    ->submitUsing(static fn (string $state): string => 'sent:' . $state),
                TextInput::make('fallback')->default('  Default  ')->disabled()->submittedWhenDisabled()
                    ->fillUsing(static fn (string $state): string => 'filled:' . strtolower(trim($state)))
                    ->submitUsing(static fn (string $state): string => 'sent:' . $state),
                TextInput::make('editable')->default('  Editable  ')
                    ->fillUsing(static fn (string $state): string => 'filled:' . strtolower(trim($state)))
                    ->afterStateUpdated(static function (Context $context): void {
                        $context->set('trace', 'old=' . $context->old() . ',value=' . $context->getString('editable'));
                    })
                    ->submitUsing(static fn (string $state): string => 'sent:' . $state),
                TextInput::make('trace')->default('  Trace  ')
                    ->fillUsing(static fn (string $state): string => 'filled:' . strtolower(trim($state)))
                    ->submitUsing(static fn (string $state): string => 'sent:' . $state),
            ])->submitUsing(static fn (array $data): never => throw ValidationException::withMessages($data)),
            Form::make('partial')->schema([
                TextInput::make('country')->live()->partiallyRenderComponentsAfterStateUpdated(['city']),
                TextInput::make('region')->live()->partiallyRenderAfterStateUpdated(),
                TextInput::make('city'),
                TextInput::make('name')->live(),
            ]),
            Form::make('custom')->schema([TextInput::make('name'), $tool('tool'), $tool('locked_tool')->disabled(), $tool('hidden_tool')->hidden()]),
            Form::make('amounts')->schema([
                TextInput::make('amount'),
                Text::make(Expression::when(Expression::state('amount')->isGreaterThan(10000), then: 'over', otherwise: 'not over'))->key('over'),
                Text::make(Expression::when(Expression::state('amount')->isLessThan(-10000), then: 'under', otherwise: 'not under'))->key('under'),
            ]),
            static::recordingForm('teams', [Repeater::make('teams')->defaultItems(0)->cloneable()->schema([
                TextInput::make('name')->required()->helperText(static fn (Context $context): string => 'Team ' . $context->getString('name')),
                Repeater::make('members')->defaultItems(0)->schema([
                    TextInput::make('who')->required()->helperText(static fn (Context $context): string => 'Member ' . $context->getString('who'))
                        ->afterStateUpdated(static fn (Context $context) => $context->set('copy', $context->getString('who') . '@' . $context->getString('../../name'))),
                    TextInput::make('copy'),
                ]),
            ])])->fillUsing(static fn (): array => ['teams' => [
                ['name' => 'A', 'members' => [['who' => 'ada', 'copy' => ''], ['who' => 'bob', 'copy' => '']]],
                ['name' => 'B', 'members' => []],
            ]]),
            Form::make('limits')->maxItemsForProcessing(4)->schema([
                Repeater::make('members')->defaultItems(0)->cloneable()->maxItemsForProcessing(2)->schema([TextInput::make('name')]),
                Repeater::make('notes')->defaultItems(0)->schema([TextInput::make('text')]),
            ]),
        ]), static::combinationsPage(),
            Page::make('checkout')->registerNavigation(false)
                ->title('Checkout')
                ->breadcrumbs(['/admin/orders' => 'Orders', 'Checkout'])
                ->heading(Schema::start(['Order', Text::make('Draft')->badge()]))
                ->subheading(['Shipping details', Text::make('Tomorrow')->key('delivery')->lazyLoaded()])
                ->headerActions(Schema::end([Action::make('save')->submit('address')]))
                ->content([
                    Form::make('payment')->schema([TextInput::make('name')]),
                    static::recordingForm('address', [
                        TextInput::make('name')->required()->afterStateUpdated(static fn (Context $context) => $context->set('copy', $context->getString('name'))),
                        TextInput::make('copy'),
                    ], ['name' => '', 'copy' => '']),
                ])
                ->footer(Schema::center([Action::make('help')->action(static fn (): string => 'Help')])->rootHeadingLevel(3)),
            Page::make('hidden-fields')->content([static::recordingForm('form', [
                Hidden::make('source')->default('  web  ')->required()->rules(['min:3'])
                    ->fillUsing(static fn (string $state): string => strtoupper(trim($state)))
                    ->submitUsing(static fn (string $state): string => strtolower($state))
                    ->live()->afterStateUpdated(static fn (Context $context) => $context->set('seen', $context->old() . ':' . $context->getString('source'))),
                Hidden::make('seen')->default(''),
                TextInput::make('private')->hidden()->default('server-only'),
                Section::make('Metadata')->statePath('meta')->schema([Hidden::make('code')->default('draft')->required()]),
                Repeater::make('rows')->defaultItems(0)->schema([
                    Hidden::make('code')->default('fallback')->required()
                        ->fillUsing(static fn (string $state): string => strtoupper(trim($state)))
                        ->submitUsing(static fn (string $state): string => strtolower($state)),
                ]),
            ])->fillUsing(static fn (): array => ['rows' => [['code' => '  row  ']]])]),
            Page::make('charts')->registerNavigation(false)->content([
                Chart::make('bar')->heading('Orders')->description('This quarter')->collapsible()
                    ->data(['labels' => ['Jan', 'Feb'], 'datasets' => [['label' => 'Paid', 'data' => [0, 17]], ['label' => 'Pending', 'data' => [3, null], 'backgroundColor' => 'blue']]])
                    ->options(['plugins' => ['legend' => ['display' => false]], 'scales' => ['y' => ['min' => 0]]])
                    ->maxHeight('18rem')->color('info')->lazyLoaded(false)->poll(null),
                Chart::make('pie'),
                Form::make('editor')->schema([
                    TextInput::make('period')->default('month'),
                    Chart::make('line')->heading('Net sales')->lazyLoaded()->poll('10s')
                        ->data(static fn (Context $context): array => $context->getString('period') === 'year' ? ['labels' => ['Jan', 'Feb'], 'datasets' => [['data' => [3, 9]]]] : [])
                        ->chartAssistiveContent(static fn (array $data): string => 'Sales rose to ' . $data['datasets'][0]['data'][1])
                        ->emptyState(EmptyState::make('No sales')->footer([Action::make('import')->action(static fn (): string => 'Imported')])),
                ]),
            ]),
            Page::make('page-filters')->registerNavigation(false)
                ->filtersForm([
                    Select::make('region')->options(['north' => 'North', 'south' => 'South'])->default('north')->required(),
                    TextInput::make('minimum')->integer()->minValue(0),
                ])
                ->content([
                    Stat::make('Region', static fn (Context $context): string => $context->getPageFilters()['region'] ?? 'all'),
                    Chart::make('bar')->heading('Orders')
                        ->filters(['week' => 'Last week', 'month' => 'Last month'])->filter('week')
                        ->data(static fn (?string $filter): array => ['datasets' => [['label' => $filter, 'data' => [1]]]]),
                    Stat::make('South only', 1)->key('south')
                        ->visible(static fn (Context $context): bool => ($context->getPageFilters()['region'] ?? null) === 'south'),
                ]),
            Page::make('stats')->registerNavigation(false)->content([
                Section::make('Analytics')->description('This month')->contained(false)->columns(3)->schema([
                    Stat::make('Revenue', 0)->money('usd')->icon('heroicon-o-banknotes')
                        ->description('32k increase')->descriptionIcon('heroicon-m-arrow-trending-up', IconPosition::Before)
                        ->color('success')->chart([7, 2, 10])->extraAttributes(['data-stat' => 'revenue']),
                    Stat::make('Bounce rate', 21)->suffix('%')->chart(['Mon' => 3, 'Tue' => null, 'Wed' => 1])->chartColor('danger')->url('/admin/reports', shouldOpenInNewTab: true),
                    Stat::make('Visits', value: null),
                    Stat::make('Orders', static fn (): int => 5)->numeric()->placeholder('None')->lazyLoaded()->poll('10s'),
                ]),
            ]),
            Page::make('section-save')->registerNavigation(false)->content([
                static::recordingForm('order', [
                    Section::make('Delivery')->key('delivery')->schema([
                        TextInput::make('city')->required()->same('destination')->submitUsing(static fn (string $state): string => strtoupper($state)),
                        TextInput::make('check')->required()->submitted(false),
                        TextInput::make('locked')->disabled(),
                    ])->footer(Action::make('save')->saveFormComponentOnly('delivery')),
                    TextInput::make('destination'),
                    TextInput::make('note')->required(),
                    Action::make('saveNote')->before(static fn (Context $context) => $context->validateSchema('order.destination'))->saveFormComponentOnly('note'),
                    Action::make('denied')->saveFormComponentOnly('note')->authorize(false),
                ]),
            ]),
            Page::make('wizard')->registerNavigation(false)->content([
                Form::make('editor')->schema([
                    Wizard::make([
                        Step::make('Project')->key('project')->description('Name your project')->icon('folder')->completedIcon('check')->columns(2)
                            ->schema(static fn (Context $context): array => [
                                TextInput::make('name')->required(),
                                ...($context->get('mode') === '7' ? [
                                    TextInput::make('code')->required(),
                                    TextInput::make('region')->required()->default('West'),
                                ] : []),
                            ])
                            ->beforeValidation(static function (Context $context): void {
                                if ($context->get('mode') === 'paused') {
                                    throw new Halt;
                                }

                                if ($context->get('mode') === 'verify') {
                                    $context->set('mode', 7);
                                }
                            })
                            ->afterValidation(static function (Context $context): void {
                                if ($context->get('name') === 'Reserved') {
                                    throw new Halt;
                                }

                                $context->set('mode', 'checked');
                            }),
                        Step::make('Access')->key('access')->schema(Schema::make()->lazyLoaded()->components([
                            TextInput::make('owner')->required(),
                        ])),
                    ])->key('setup')->startOnStep(2)->persistStepInQueryString('stage')
                        ->skippable(static fn (Context $context): bool => $context->get('mode') === 'draft')
                        ->nextAction(static fn (Action $action): Action => $action->label('Continue')),
                    TextInput::make('mode')->required(),
                ]),
                Action::make('invite')->steps([
                    Step::make('Contact')->key('contact')->schema([TextInput::make('email')->required()]),
                    Step::make('Access')->key('access')->schema([TextInput::make('role')->required()]),
                ])->action(static fn (): string => 'Invited'),
            ]),
            Page::make('lazy-entries')->registerNavigation(false)->content([
                TextEntry::make('health')->lazyLoadedState(group: $metrics, key: 'score')->badge(),
                TextEntry::make('flag')->lazyLoadedState(group: $metrics),
                TextEntry::make('rank')->lazyLoadedState(group: $metrics)->placeholder('Unranked'),
                TextEntry::make('summary')->state('Ready')->lazyLoadedState()->lazyLoadedState(false),
                Form::make('editor')->schema([
                    TextInput::make('period')->default('month'),
                    TextEntry::make('report')->state(static fn (Context $context): string => $context->getString('period'))
                        ->lazyLoadedState(static fn (Context $context): bool => $context->getString('period') !== 'none'),
                ]),
            ]),
            Page::make('lazy-loading')->content([
                Text::make('Revenue')->key('total')->lazyLoaded()->poll('10s'),
                Text::make('Static')->key('static')->lazyLoaded()->lazyLoaded(false),
                static::recordingForm('editor', [
                    TextInput::make('period')->default('month')
                        ->afterStateUpdated(static fn (Context $context) => $context->set('period', 'hook-ran')),
                    Section::make('Details')->key('details')->schema(Schema::make()->lazyLoaded()->components([
                        TextInput::make('name')->default('Draft')->required(),
                        Text::make(static fn (Context $context): string => $context->getString('period')),
                        Text::make('Nested')->key('nested')->lazyLoaded(),
                    ])),
                ]),
            ]),
            Page::make('polling')->content([
                Text::make('Revenue')->key('total')->poll('10s'),
                Text::make('Static')->key('static')->poll('1m')->poll(null),
                static::recordingForm('filters', [
                    TextInput::make('period')->default('month')
                        ->afterStateUpdated(static fn (Context $context) => $context->set('period', 'hook-ran')),
                    Text::make(static fn (Context $context): string => $context->getString('period'))->key('amount')
                        ->poll(static fn (Context $context): ?string => match ($context->getString('period')) {
                            'stopped' => null,
                            'year' => '30s',
                            default => '5s',
                        })
                        ->hidden(static fn (Context $context): bool => $context->getString('period') === 'denied'),
                    Section::make()->hidden(Expression::state('period')->is('month'))->schema(static fn (Context $context): array => [
                        Text::make('Conditional')->key('conditional')->poll('1s'),
                    ]),
                ]),
                app(ConformanceNode::class, ['type' => 'polling-card'])->key('custom')->poll('250ms')->schema(['Service ready']),
                Action::make('open')->modal(Modal::make()->schema([
                    Text::make('Modal total')->key('modalTotal')->poll('1s'),
                    Form::make('filters')->schema([
                        TextInput::make('period'),
                        Text::make(static fn (Context $context): string => $context->getString('period'))->key('amount')->poll('1s'),
                    ]),
                ])),
            ]),
            Page::make('record-updates')->content([
                Section::make('Summary')->key('summary')
                    ->subject(static fn (): ConformanceEloquentPost => (new ConformanceEloquentPost)->newFromBuilder(['id' => 7]))
                    ->realtime(static fn (ConformanceEloquentPost $subject): bool => $subject->getKey() === 7)
                    ->schema([Text::make('Published')]),
                Text::make('Static')->key('static')->realtime()->realtime(false)
                    ->methods(['refreshSubject' => Method::make(static fn (): string => 'custom')]),
            ]),
            Page::make('shipment')->content([
                Text::make(static fn (array $subject): string => $subject['status'])
                    ->key('status')
                    ->subject(['id' => 7, 'status' => 'In transit'])
                    ->subjectKey(static fn (array $subject): string => "shipments.{$subject['id']}")
                    ->realtime(),
            ]),
            Page::make('live-list')->content([Text::make('Open posts')->key('open')->realtimeList('posts')]),
            Page::make('live-tasks')->content([
                Table::make()->key('tasks')->subjectKey('tasks.7')->realtime()
                    ->columns([TextColumn::make('name')])
                    ->paginated([1])
                    ->records(static fn (int $page): LengthAwarePaginator => new LengthAwarePaginator(
                        $page === 1 ? ['a' => ['name' => 'Review']] : [],
                        1,
                        1,
                        $page,
                    )),
            ]),
            Page::make('timeline')->content([
                Timeline::make()->sources([new ConformanceTimelineSource('updates'), new ConformanceTimelineSource('private'), new ConformanceTimelineSource('notes')]),
            ]),
            Page::make('discussions')->content([
                Timeline::make()->sources([Discussion::forPage()->authorizeUsing(static fn (): bool => true)]),
                CollaborationCenter::make(),
            ]),
            Page::make('history')->content([
                Timeline::make()->subject(static fn (): ConformanceEloquentPost => ConformanceEloquentPost::findOrFail(7))
                    ->sources([History::record('posts')->realtime()->authorizeUsing(static fn (): bool => ! request()->hasHeader('X-Hide-History'))]),
            ]),
            Page::make('enum-presentation')->content([
                Table::make()->key('orders')
                    ->list(RecordList::make()->groups([Group::make('status')->collapsible()]))
                    ->collapsedGroupsByDefault()
                    ->columns([TextColumn::make('status')->badge()->toggleable()->sortable(), TextColumn::make('history'), TextColumn::make('reference')->state('A42')->toggleable(isToggledHiddenByDefault: true)])
                    ->reorderableColumns()
                    ->filters([SelectFilter::make('status')->options(ShippingStatus::class)])
                    ->records(static function (array $filters, ?string $grouping, string $groupingDirection): array {
                        $orders = array_filter([
                            'first' => ['status' => ShippingStatus::AwaitingPickup, 'history' => [ShippingStatus::AwaitingPickup]],
                            'second' => ['status' => ShippingStatus::Shipped, 'history' => ShippingStatus::cases()],
                        ], static fn (array $order): bool => ! isset($filters['status']) || $order['status']->value === $filters['status']);

                        return $grouping === 'status' && $groupingDirection === 'desc' ? array_reverse($orders, true) : $orders;
                    }),
                TextEntry::make('status')->state(ShippingStatus::Shipped)->badge(),
                TextEntry::make('history')->state(ShippingStatus::cases()),
                Form::make('edit')->schema([
                    Radio::make('delivery')->options(ShippingStatus::class),
                    Select::make('status')->options(ShippingStatus::class),
                ]),
            ]),
            Page::make('source-table')->content([$countries->getTable()]),
            Page::make('table-header')->content([
                Table::make()->key('tasks')
                    ->heading('Open tasks')->headingLevel(HeadingLevel::H3)
                    ->description(static fn (): string => 'Tasks awaiting review.')
                    ->columns([TextColumn::make('name'), TextColumn::make('status')])
                    ->records(static fn (): array => ['t7' => ['name' => 'Oak', 'status' => 'open']])
                    ->filters([SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])])
                    ->headerActions([
                        Action::make('create')->schema([TextInput::make('name')->required()])
                            ->action(static fn (array $data, ?array $tableFilters = null): string => $tableFilters === null ? $data['name'] : 'Unexpected filters'),
                    ], position: HeaderActionsPosition::Bottom)
                    ->toolbarActions(ActionGroup::make('tools')->actions([
                        Action::make('refresh')->accessTableFilters()
                            ->action(static fn (array $tableFilters): string => $tableFilters['status'] ?? 'all'),
                    ]))
                    ->header(static fn (): array => [
                        Toolbar::make([Heading::make(), HeaderActions::make()])->alignBetween(),
                        Text::make('Review queue'),
                    ])
                    ->footer([Toolbar::make([ToolbarActions::make(), Pagination::make()])]),
            ]),
            Page::make('record-actions')->content([
                Table::make()->key('projects')
                    ->columns([TextColumn::make('name')])
                    ->records(static fn (): array => ['p.7' => ['name' => 'Oak'], 'p2' => ['name' => 'Ash']])
                    ->recordActions([
                        Action::make('edit')
                            ->disabled(static fn (Record $record): bool => $record->key === 'p2')
                            ->schema([TextInput::make('name')->required()])
                            ->fillForm(static fn (Record $record): array => $record->attributes)
                            ->action(static fn (Record $record, array $data): string => $record->key . ':' . $data['name']),
                        ActionGroup::make('more')->actions([
                            Action::make('archive')
                                ->hidden(static fn (Record $record): bool => $record->key === 'p2')
                                ->requiresConfirmation()
                                ->action(static fn (Record $record): string => $record->attributes['name']),
                        ]),
                    ], position: 'before_columns')
                    ->recordAction('edit'),
            ]),
            Page::make('cell-targets')->content([
                Table::make()->key('orders')
                    ->columns([
                        TextColumn::make('number'),
                        TextColumn::make('customer')
                            ->url(static fn (Record $record): ?string => $record->attributes['customer'] === null ? null : '/customers/' . $record->attributes['customer'])
                            ->openUrlInNewTab(),
                        TextColumn::make('status')
                            ->hidden(static fn (?Record $record): bool => $record?->key === 'o2')
                            ->action(Action::make('changeStatus')
                                ->requiresConfirmation()
                                ->action(static fn (Record $record): string => 'Changed ' . $record->attributes['number'])),
                        TextColumn::make('notes')->url('/notes')->disabledClick(),
                        TextColumn::make('secret')->url('/secret')->toggleable(isToggledHiddenByDefault: true),
                    ])
                    ->records(static fn (): array => [
                        'o1' => ['number' => '1001', 'customer' => 'Ada', 'status' => 'Open', 'notes' => 'Rush', 'secret' => 'x'],
                        'o2' => ['number' => '1002', 'customer' => null, 'status' => 'Paid', 'notes' => 'None', 'secret' => 'y'],
                    ])
                    ->recordUrl(static fn (Record $record): string => '/orders/' . $record->key),
            ]),
            static::approvalPage(), static::ticketDeskPage(),
            Page::make('table-layout')->content([
                Table::make()->key('projects')->columnManager()->columns([
                    Layout\Split::make([
                        Layout\Stack::make([
                            TextColumn::make('name')->sortable(),
                            TextColumn::make('owner')->visibleFrom('sm')->toggleable(isToggledHiddenByDefault: true),
                        ])->space(1)->alignEnd(),
                        TextColumn::make('status')->grow(false),
                    ])->from(Breakpoint::Md),
                    Layout\Panel::make([
                        Layout\Grid::make(['md' => 3])->schema([
                            TextColumn::make('notes')->columnSpan(['md' => 2]),
                            TextColumn::make('tasks'),
                        ])->hiddenFrom('xl'),
                    ])->collapsed(static fn (Record $record): bool => $record->key === 'p7')
                        ->hidden(static fn (?Record $record): bool => $record?->key === 'p9'),
                    Layout\Stack::make([TextColumn::make('secret')->sortable()->searchable(isIndividual: true)])->hidden(),
                ])->records(static fn (): array => [
                    'p7' => ['name' => 'Oak', 'owner' => 'Ada', 'status' => 'Open', 'notes' => 'Call', 'tasks' => 3],
                    'p8' => ['name' => 'Pine', 'owner' => 'Grace', 'status' => 'Open', 'notes' => 'Email', 'tasks' => 2],
                    'p9' => ['name' => 'Yew', 'owner' => 'Lin', 'status' => 'Closed', 'notes' => 'Private', 'tasks' => 1],
                ])->recordUrl(static fn (Record $record): string => '/projects/' . $record->key),
                Table::make()->key('mobile')->stackedOnMobile()->columns([
                    TextColumn::make('name')->hiddenFrom('lg'),
                    TextColumn::make('owner')->visibleFrom(static fn (?Record $record): ?string => $record?->key === 'p7' ? null : 'md'),
                ])->records(static fn (): array => ['p7' => ['name' => 'Oak', 'owner' => 'Ada']]),
            ]),
            Page::make('record-styles')->content([
                Table::make()->key('tasks')
                    ->columns([TextColumn::make('name')])
                    ->records(static fn (): array => [
                        't1' => ['name' => 'Oak', 'status' => 'overdue', 'archived' => true],
                        't2' => ['name' => 'Ash', 'status' => 'open', 'archived' => false],
                    ])
                    ->recordColor(static fn (Record $record): ?Color => $record->attributes['status'] === 'overdue' ? Color::Danger : null)
                    ->recordDescription(static fn (Record $record): ?string => $record->attributes['status'] === 'overdue' ? 'Overdue' : null)
                    ->recordClasses(static fn (Record $record): array => ['task-row', 'task-archived' => $record->attributes['archived']])
                    ->extraRecordAttributes(['data-replaced' => 'true'])
                    ->extraRecordAttributes(static fn (Record $record): array => ['class' => 'row-' . $record->attributes['status'], 'data-status' => $record->attributes['status']])
                    ->extraRecordAttributes(['title' => 'Task'], merge: true)
                    ->striped(),
            ]),
            Page::make('tables')->content([
                Table::make()->key('recent')
                    ->columns([
                        TextColumn::make('name')->label('Project'),
                        ConformanceStatusColumn::make('status')->label(''),
                        TextColumn::make('owner.name')->state('Ada'),
                        TextColumn::make('tasks_count')->state(2),
                    ])
                    ->records(static fn (): array => ['p7' => ['name' => 'Oak', 'status' => 'open']])
                    ->recordUrl(static fn (Record $record): string => '/projects/' . $record->key),
            ]),
            Page::make('table-filters')->content([
                Table::make()->key('orders')
                    ->columns([TextColumn::make('status'), TextColumn::make('channel')])
                    ->filters([
                        SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])->default('open'),
                        SelectFilter::make('channel')->label('Sales channel')->options(['online' => 'Online', 'store' => 'Store']),
                    ], layout: FiltersLayout::AboveContent)
                    ->filtersFormColumns(['md' => 2, 'xl' => 3])
                    ->filtersTriggerAction(static fn (Action $action): Action => $action->button()->label('Refine')->modal(Modal::make()->slideOver()))
                    ->header([
                        Filters::make(['status']),
                        Toolbar::make([
                            Filters::make()->modal()->columns(2)->triggerAction(static fn (Action $action): Action => $action->label('Channels')),
                        ]),
                    ])
                    ->deferFilters(false)
                    ->hiddenFilterIndicators()
                    ->records(static fn (array $filters): array => array_filter(
                        ['a' => ['status' => 'closed', 'channel' => 'store'], 'b' => ['status' => 'open', 'channel' => 'online']],
                        static fn (array $order): bool => array_diff_assoc($filters, $order) === [],
                    )),
            ]),
            Page::make('table-select-filters')->content([
                Table::make()->key('orders')
                    ->columns([TextColumn::make('status')])
                    ->filters([SelectFilter::make('status')->multiple()->options(['open' => 'Open', 'closed' => 'Closed', 'draft' => 'Draft'])])
                    ->records(static fn (array $filters): array => array_filter(
                        ['a' => ['status' => 'open'], 'b' => ['status' => 'closed'], 'c' => ['status' => 'draft']],
                        static fn (array $order): bool => in_array($order['status'], $filters['status'] ?? [$order['status']], true),
                    )),
            ]),
            Page::make('table-dates')->content([
                Table::make()->key('orders')
                    ->columns([TextColumn::make('placed_on'), TextColumn::make('placed_at')])
                    ->filters([QueryBuilder::make()->constraints([
                        DateConstraint::make('placed_on')->nullable(),
                        DateConstraint::make('placed_at')->time()->timezone('Europe/Chisinau'),
                    ])])
                    // Each record key describes one rule, including those in a nested group, as the records callback receives it.
                    ->records(static fn (array $filters): array => collect($filters['queryBuilder']['rules'] ?? [])
                        ->flatMap(static fn (array $rule): array => $rule['rules'] ?? [$rule])
                        ->mapWithKeys(static fn (array $rule): array => [(isset($rule['month']) ? "month|{$rule['month']}" : "range|{$rule['range']['from']}|{$rule['range']['until']}") => []])
                        ->all()),
            ]),
            Page::make('table-booleans')->content([
                Table::make()->key('projects')
                    ->columns([TextColumn::make('is_archived'), TextColumn::make('is_featured')])
                    ->filters([QueryBuilder::make()->constraints([
                        BooleanConstraint::make('is_archived')->label('Archived'),
                        BooleanConstraint::make('is_featured')->label('Featured')->nullable(),
                    ])])
                    // Each record key describes one rule, including those in a nested group, as the records callback receives it.
                    ->records(static fn (array $filters): array => collect($filters['queryBuilder']['rules'] ?? [])
                        ->flatMap(static fn (array $rule): array => $rule['rules'] ?? [$rule])
                        ->mapWithKeys(static fn (array $rule): array => ["{$rule['attribute']}|{$rule['operator']}|" . (array_key_exists('value', $rule) ? json_encode($rule['value']) : '') => []])
                        ->all()),
            ]),
            Page::make('table-numbers')->content([
                Table::make()->key('orders')
                    ->columns([TextColumn::make('total'), TextColumn::make('items')])
                    ->filters([QueryBuilder::make()->constraints([
                        NumberConstraint::make('total')->nullable(),
                        NumberConstraint::make('items')->integer(),
                    ])])
                    // Each record key describes one rule's validated numbers, including those in a nested group, as the records callback receives them.
                    ->records(static fn (array $filters): array => collect($filters['queryBuilder']['rules'] ?? [])
                        ->flatMap(static fn (array $rule): array => $rule['rules'] ?? [$rule])
                        ->mapWithKeys(static fn (array $rule): array => [$rule['operator'] . '|' . implode('|', array_map(json_encode(...), $rule['settings'] ?? [])) => []])
                        ->all()),
            ]),
            Page::make('table-ternary')->content([
                Table::make()->key('users')
                    ->columns([TextColumn::make('is_featured'), TextColumn::make('email_verified_at')])
                    ->filters([
                        TernaryFilter::make('is_featured')->label('Featured'),
                        TernaryFilter::make('email_verified_at')->nullable()
                            ->label('Email verification')->placeholder('All users')->trueLabel('Verified users')->falseLabel('Not verified users'),
                    ])
                    // The record key lists each filter value as the records callback receives it.
                    ->records(static fn (array $filters): array => [collect($filters)->sortKeys()->map(static fn (bool $value, string $name): string => $name . '=' . ($value ? 'true' : 'false'))->implode('&') ?: 'none' => []]),
            ]),
            Page::make('numbers')->title('Numbers')->content([static::recordingForm('numbers', [
                TextInput::make('quantity')->integer()->minValue(1)->maxValue(100),
                TextInput::make('price')->numeric()->minValue(0)->step(0.01),
                TextInput::make('weight')->numeric(),
            ])->fillUsing(static fn (): array => ['quantity' => '3', 'price' => '19.90', 'weight' => 2])]),
            Page::make('radio')->content([Form::make('settings')->schema([
                Radio::make('status')->options(['draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived'])
                    ->descriptions(['draft' => 'Not visible'])
                    ->disableOptionWhen(static fn (string $value): bool => $value === 'archived')
                    ->cards()->required(),
                Radio::make('notify')->boolean()->inline(),
            ])]),
            static::typedRadiosPage(), static::checkboxListPage(), static::memberRolesPage(), static::memberRoleFiltersPage(), static::toggleButtonsPage(), static::colorPickerPage(),
            static::checkboxesPage(), static::togglesPage(), static::selectsPage(), static::selectActionsPage(), static::selectLabelsPage(), static::selectGroupsPage(), static::selectSiblingsPage(), static::selectCountsPage(), static::repeaterCountsPage(), static::selectDefaultsPage(), static::typedChoicesPage(), static::optionPredicatesPage(), static::fillCallbacksPage(),
            Page::make('file-upload')->content([Form::make('files')->schema([
                FileUpload::make('cover')->upload($documents)->required(),
                FileUpload::make('photos')->upload($documents)->multiple()->withFileNames()->reorderable()->panelLayout('grid')
                    ->maxFiles(2)->maxParallelUploads(1)->imageEditor()->imageAspectRatio('1:1'),
            ])]),
            Page::make('upload-access')->content([
                Form::make('files')->schema([
                    FileUpload::make('documents')->upload($documents),
                    FileUpload::make('receipts')->upload($receipts),
                    FileUpload::make('restricted')->upload($restricted),
                    FileUpload::make('hidden')->upload($documents)->hidden(),
                    FileUpload::make('disabled')->upload($documents)->disabled(),
                    TextInput::make('ordinary'),
                    FileUpload::make('sibling')->upload($documents),
                    FileUpload::make('photo')->key('archive.photo')->upload($documents),
                    Repeater::make('rows')->defaultItems(0)->key('archive.rows'),
                ]),
                Form::make('files.archive')->schema([
                    FileUpload::make('documents')->upload($documents),
                ]),
            ]),
            Page::make('fill-callback-errors')->content([Form::make('failing')->schema([
                Repeater::make('rows')->defaultItems(0)->fillUsing(static fn (): never => throw new RuntimeException('cannot fill items')),
            ])]),
            static::subjectPage(), static::persistencePage(), static::manualEditPage(), static::sectionsPage(), static::sectionCollapsePage(), static::unorderedListPage(), static::textPresentationPage(),
            static::calloutsPage(),
            static::emptyStatesPage(),
            Page::make('inbox')->content([
                Inbox::make()->sources([
                    static fn (): array => [
                        InboxItem::make('call-42')->title('Call Acme')->assignedToGroup('7', 'Sales', true)->actions([
                            Action::make('complete')->action(static fn (): int => 42),
                        ]),
                    ],
                    static fn (): array => [
                        InboxItem::make('visit-3')->title('Visit North')->assignedTo('7', 'Sam', false),
                        InboxItem::make('visit-4')->title('Visit South'),
                    ],
                ]),
            ]),
            static::iconsPage(),
            static::schemaImagesPage(),
            Page::make('lock-resolution')->content([$lockResolution]),
            Page::make('derived')->content([static::recordingForm('form', [
                TextInput::make('title')->live()->afterStateUpdated(static fn (Context $context) => $context->set('slug', 'hook')),
                TextInput::make('slug')->disabled()->submittedWhenDisabled()->required()
                    ->deriveUsing(static fn (Context $context): string => strtolower($context->getString('title'))),
            ], ['title' => 'First', 'slug' => 'stored'])]),
            Page::make('protected-defaults')->content([static::recordingForm('form', [
                Repeater::make('items')->defaultItems(0)->schema([
                    TextInput::make('kind')->disabled()->default('K')->submittedWhenDisabled(),
                    TextInput::make('code')->disabled()->default(static fn (Context $context): string => 'from-' . $context->getString('kind'))->submittedWhenDisabled(),
                ]),
                TextInput::make('plan')->disabled()->default('free')->submittedWhenDisabled(),
                TextInput::make('limit')->disabled()->default(static fn (Context $context): string => 'limit-' . $context->getString('plan'))->submittedWhenDisabled(),
            ]), Form::make('hooks')->schema([
                TextInput::make('category')->afterStateUpdated(static fn (Context $context) => $context->set('category', 'hooked')),
                Repeater::make('items')->defaultItems(0)->schema([
                    TextInput::make('code')->disabled()->default(static fn (Context $context): string => 'from-' . $context->getString('/category')),
                ]),
            ]), static::recordingForm('editable', [
                TextInput::make('plan')->disabled()->default('free'),
                TextInput::make('tier')->hidden()->default('gold'),
                TextInput::make('summary')->default(static fn (Context $context): string => 'summary-' . $context->getString('plan')),
                TextInput::make('badge')->default(static fn (Context $context): string => 'badge-' . $context->getString('tier')),
            ]), static::settledDefaultsForm('settled-sibling', hiddenSibling: true), static::settledDefaultsForm('settled-alone', hiddenSibling: false), static::settledDefaultsForm('settled-helper', hiddenSibling: false, viaHelper: true),
                static::recordingForm('settled-label', [
                    TextInput::make('plan')->hidden()->submittedWhenHidden(),
                    Repeater::make('items')->defaultItems(0)->schema([
                        TextInput::make('label')->default(static fn (Context $context): string => 'label-' . $context->getString('../../plan')),
                        TextInput::make('code')->disabled()->submittedWhenDisabled()->default(static fn (Context $context): string => 'code-' . $context->getString('label')),
                    ]),
                    TextInput::make('trigger')->afterStateUpdated(static fn (Context $context) => $context->set('seen', $context->getString('items.n1.code'))),
                    TextInput::make('seen'),
                ])->fillUsing(static fn (): array => ['plan' => 'real']),
                static::recordingForm('new-defaults', [
                    TextInput::make('source')
                        ->disabled(static fn (Context $context): bool => $context->getString('phase') === 'review')
                        ->submittedWhenDisabled(),
                    TextInput::make('secondary_source')
                        ->disabled(static fn (Context $context): bool => $context->getString('choice') === 'b')
                        ->submittedWhenDisabled(),
                    TextInput::make('phase')->submitted(false)->afterStateUpdated(static function (Context $context): void {
                        if ($context->getString('phase') === 'clear') {
                            $context->set('choice', null);
                        } elseif ($context->getString('phase') === 'assign') {
                            $context->set('choice', 'a');
                            $context->set('pick', 7);
                        }

                        $context->set('phase', 'review');
                    }),
                    Section::make('Details')->schema(static fn (Context $context): array => $context->getString('phase') !== 'review' ? [] : [
                        TextInput::make('secondary_choice')->default(static fn (Context $context): mixed => $context->get('secondary_source')),
                        Section::make('Choice')->schema(static fn (Context $context): array => $context->get('secondary_choice') === null ? [] : [
                            TextInput::make('choice')->default(static fn (Context $context): mixed => $context->get('source')),
                        ]),
                        Select::make('pick')->multiple(static fn (Context $context): bool => $context->get('secondary_choice') === 'c')->options([7 => 'Seven']),
                    ]),
                ])->fillUsing(static fn (): array => ['source' => 'b', 'secondary_source' => 'd', 'phase' => 'draft']),
                static::recordingForm('converted-defaults', [
                    TextInput::make('mode'),
                    TextInput::make('source')->disabled(static fn (Context $context): bool => $context->get('mode') === '7')->submittedWhenDisabled(),
                    TextInput::make('phase')->submitted(false)->afterStateUpdated(static function (Context $context): void {
                        if (in_array($context->get('phase'), ['assign', 'invalid'], true)) {
                            $context->set('pick', 7);
                            $context->set('cleared', null);
                            $context->set('switching', [7, 8]);
                            $context->set('rows', [['name' => 'written', 'clear' => null]]);
                        }

                        if ($context->get('phase') === 'invalid') {
                            $context->set('confirmation', null);
                        }
                        $context->set('mode', 7);
                        $context->set('phase', 'review');
                    }),
                    Section::make('Details')->schema(static fn (Context $context): array => $context->get('phase') !== 'review' ? [] : [
                        TextInput::make('choice')->default(static fn (Context $context): mixed => $context->get('source')),
                        Select::make('switching')->multiple(static fn (Context $context): bool => $context->get('choice') === 'b')->options([7 => 'Seven', 8 => 'Eight']),
                        Section::make('Converted')->schema(static fn (Context $context): array => $context->get('mode') !== '7' ? [] : [
                            TextInput::make('after_conversion')->required()->default(static fn (Context $context): mixed => $context->get('source')),
                            Select::make('pick')->options([7 => 'Seven'])->default('7'),
                            ConformanceEmptyList::make('cleared')->default(['fallback']),
                            TextInput::make('confirmation')->required()->default('confirmed'),
                            Repeater::make('rows')->defaultItems(0)->schema([
                                TextInput::make('name')->default('fallback')->fillUsing(static fn (mixed $state): string => 'filled:' . $state),
                                TextInput::make('clear')->default('fallback'),
                                TextInput::make('derived')->default(static fn (Context $context): mixed => $context->get('../../source')),
                            ]),
                        ]),
                    ]),
                ])->fillUsing(static fn (): array => ['mode' => 'draft', 'source' => 'b', 'phase' => 'draft']),
                static::recordingForm('protected-numbers', [
                    TextInput::make('mode')->submitted(false),
                    TextInput::make('phase')->submitted(false)->afterStateUpdated(static fn (Context $context) => $context->set('mode', 'review')),
                    TextInput::make('source')
                        ->type(static fn (Context $context): string => $context->get('mode') === 'review' && $context->get('trigger') === 7 ? 'integer' : 'text')
                        ->disabled(static fn (Context $context): bool => $context->get('mode') === 'review')
                        ->submittedWhenDisabled()
                        ->fillUsing(static fn (mixed $state): int => ((int) $state) + 1),
                    Select::make('choices')->options([7 => 'Seven', 8 => 'Eight'])
                        ->multiple(static fn (Context $context): bool => $context->get('mode') !== 'review' || $context->get('trigger') === 7)
                        ->disabled(static fn (Context $context): bool => $context->get('mode') === 'review')
                        ->submittedWhenDisabled(),
                    TextInput::make('trigger')
                        ->type(static fn (Context $context): string => $context->get('mode') === 'review' ? 'integer' : 'text')
                        ->disabled(static fn (Context $context): bool => $context->get('mode') === 'review')
                        ->submitted(false),
                    TextInput::make('reverse')
                        ->type(static fn (Context $context): string => $context->get('mode') === 'review' ? 'text' : 'integer')
                        ->hidden(static fn (Context $context): bool => $context->get('mode') === 'review')
                        ->submittedWhenHidden(),
                    Repeater::make('rows')->defaultItems(0)
                        ->disabled(static fn (Context $context): bool => $context->get('mode') === 'review')
                        ->submittedWhenDisabled()
                        ->schema([
                            TextInput::make('quantity')
                                ->type(static fn (Context $context): string => $context->get('../../mode') === 'review' ? 'integer' : 'text'),
                        ]),
                    Section::make('Details')->schema(static fn (Context $context): array => $context->get('mode') !== 'review' ? [] : [
                        TextInput::make('derived')->default(static fn (Context $context): string => ($context->get('source') === 7 && $context->get('reverse') === '23' && $context->get('rows.0.quantity') === 11) ? 'converted' : 'stale'),
                        TextInput::make('protected_derived')->disabled()->submittedWhenDisabled()
                            ->default(static fn (Context $context): string => $context->get('source') === 7 ? 'converted' : 'stale'),
                        TextInput::make('confirmation')->required(),
                    ]),
                ])->fillUsing(static fn (): array => ['mode' => 'draft', 'source' => '6', 'choices' => [7, 8], 'trigger' => '7', 'reverse' => 23, 'rows' => [['quantity' => '11']]])]),
            Page::make('expression-basics')->content([static::recordingForm('form', [
                TextInput::make('mode'),
                TextInput::make('secret')->default('server-only')->hidden(),
                TextInput::make('token')->required()->hidden(Expression::state('secret')->isFilled()),
                Section::make('Details')->key('details')->statePath('details')
                    ->visible(Expression::state('mode')->is('on'))
                    ->schema([TextInput::make('email')->email()->required()]),
            ])]),
            Page::make('expression-reads')->content([Form::make('form')->schema([
                Section::make('Vault')->statePath('vault')->hidden()->schema([TextInput::make('pin')->default('4321')]),
                TextInput::make('email')->email()->required()->hidden(Expression::state('vault')->is(['pin' => '4321'])),
                Text::make(Expression::when(Expression::state('vault')->is(['pin' => '4321']), then: 'exposed', otherwise: 'withheld'))->key('audit'),
                Section::make('Address')->statePath('address')->schema([TextInput::make('city')->default('Paris')]),
                Text::make(Expression::when(Expression::state('address')->isFilled(), then: 'container', otherwise: 'not a field'))->key('container'),
                Text::make(Expression::when(Expression::state('address.city')->is('Paris'), then: 'Paris', otherwise: 'other'))->key('city-report'),
            ])]),
            Page::make('item-defaults')->content([Form::make('form')
                ->maxItemsForProcessing(4)
                ->fillUsing(static fn (): array => ['empty' => [], 'cleared' => null])
                ->schema([
                    Repeater::make('empty'),
                    Repeater::make('cleared'),
                    Repeater::make('teams')->default(static fn (): array => [['name' => 'A'], ['name' => 'B', 'members' => []]])->schema([
                        TextInput::make('name'),
                        Repeater::make('members')->defaultItems(static fn (): int => 2)
                            ->table([TableColumn::make('Role')])->compact()
                            ->schema([TextInput::make('role')->default('member')->fillUsing(static fn (string $state): string => $state . '!')]),
                    ]),
                ])]),
            Page::make('record-items')->content([static::recordingForm('form', [
                Repeater::make('notes')->defaultItems(0)->recordIdentity()->cloneable(Expression::state('body')->isNot('locked'))
                    ->afterStateUpdated(static function (Context $context): void {
                        if ($context->request->header('X-Record-Items-Replace') === 'true') {
                            $context->set('notes', [['_record' => 13, 'body' => 'First', 'parts' => [['_record' => 22, 'body' => 'Nested']]]]);
                        }
                    })->disabled(static fn (Context $context): bool => $context->request->header('X-Record-Items-Locked') === 'true')
                    ->submittedWhenDisabled()->schema([
                        TextInput::make('body')->required()
                            ->disabled(static fn (Context $context): bool => $context->request->header('X-Record-Items-Protected') === 'true')->submittedWhenDisabled(),
                        Repeater::make('parts')->defaultItems(0)->recordIdentity()
                            ->disabled(static fn (Context $context): bool => $context->request->header('X-Record-Parts-Protected') === 'true')
                            ->submittedWhenDisabled()->schema([
                                TextInput::make('body')->disabled(static fn (Context $context): bool => $context->request->header('X-Record-Items-Protected') === 'true')->submittedWhenDisabled(),
                            ]),
                        TextEntry::make('status')->state(Expression::when(Expression::state('_record')->isFilled(), then: 'Existing', otherwise: 'New')),
                    ]),
            ])->fillUsing(static fn (): array => ['notes' => [
                ['_record' => 7, 'body' => 'First', 'parts' => [['_record' => 21, 'body' => 'Nested']]],
                ['_record' => 13, 'body' => 'Second', 'parts' => []],
            ]])]),
            static::regressionsPage(), static::validationPage(), static::validationShortcutsPage(),
            Page::make('text-inputs')->content([
                Form::make('clipboard')->schema([
                    TextInput::make('mode')->live(),
                    TextInput::make('defaults'),
                    TextInput::make('fixed')->copyable(copyMessage: 'Reference copied'),
                    TextInput::make('callback')->copyable(
                        static fn (Get $get): bool => $get('mode') === 'enabled',
                        copyMessage: static fn (Get $get): string => $get('mode') === 'enabled' ? 'Ready' : 'Waiting',
                    ),
                    TextInput::make('expression')->copyable(
                        Expression::state('mode')->is('enabled'),
                        copyMessage: Expression::when(Expression::state('mode')->is('enabled'), then: 'Ready', otherwise: 'Waiting'),
                    ),
                    TextInput::make('reset')->copyable(
                        static fn (): never => throw new LogicException('Replaced clipboard callback ran.'),
                        copyMessage: static fn (): never => throw new LogicException('Replaced message callback ran.'),
                    )->copyable(),
                    TextInput::make('disabled')->copyable()->copyable(false, copyMessage: 'Kept')->disabled(),
                ]),
                Form::make('affixes')->schema([
                    TextInput::make('mode')->live(),
                    TextInput::make('fixed')->prefix('https://')->suffix('.com', isInline: true)->prefixIcon(Heroicon::GlobeAlt)->prefixIconColor(Color::Success),
                    TextInput::make('callback')->suffixIcon(static fn (Get $get): ?string => $get('mode') === 'on' ? 'heroicon-check-circle' : null, isInline: true),
                    TextInput::make('expression')->prefix(Expression::when(Expression::state('mode')->is('on'), then: '€', otherwise: ''))->inlinePrefix(Expression::state('mode')->is('on')),
                ]),
                static::recordingForm('settings', [
                    TextInput::make('mode')->live(),
                    TextInput::make('code')->length(4)->inputMode('numeric')->autocomplete('one-time-code')->autocapitalize(false)->readOnly(),
                    TextInput::make('name')->minLength(2)->maxLength(5)->trim(),
                    TextInput::make('phone')->tel()->telRegex('/^[0-9]+$/D'),
                    TextInput::make('contact')->email(Expression::state('mode')->is('on')),
                    TextInput::make('amount')->numeric(static fn (Get $get): bool => $get('mode') === 'on'),
                    TextInput::make('plain')->email()->email(false),
                    TextInput::make('pin')->numeric()->maxLength(3),
                ]),
                static::recordingForm('cleanup', [
                    TextInput::make('symbol')->length(1)->validationMessages(['size' => 'Use one character.']),
                    TextInput::make('amount')->numeric()->stripCharacters(['$', ','])->trim()->length(4),
                    TextInput::make('phone')->tel()->stripCharacters('-')
                        ->telRegex(static fn (Get $get): string => $get('symbol') === '🙂' ? '/^[0-9]{4}$/D' : '/^[0-9]{3}$/D')
                        ->validationMessages(['regex' => 'Check the phone number.']),
                    TextInput::make('password')->password(),
                    TextInput::make('note')->stripCharacters('USD')->trim(),
                    Repeater::make('groups')->defaultItems(0)->schema([
                        Repeater::make('members')->defaultItems(0)->schema([
                            ConformanceBag::make('code')->stripCharacters(static fn (Get $get): array => $get('separator') === '#' ? ['#'] : ['-'])
                                ->trim()->distinct()->validationMessages(['distinct' => 'Use a different code.']),
                            TextInput::make('separator'),
                            Select::make('roles')->multiple()->options(['a' => 'A', 'b' => 'B', 'c' => 'C'])->distinct(),
                        ]),
                    ]),
                ]),
                static::recordingForm('masks', [
                    TextInput::make('country')->live(),
                    TextInput::make('phone')->tel()->mask('(999) 999-9999')->stripCharacters(['(', ')', ' ', '-'])->length(10),
                    TextInput::make('amount')->numeric()->mask(Mask::money())->stripCharacters(',')->minValue(0),
                    TextInput::make('minutes')->integer()->mask('99')->suffix('min')->minValue(0)->maxValue(59),
                    TextInput::make('card')->mask(Mask::make('cardNumber')->arguments(['issuer' => 'any'])),
                    TextInput::make('postcode')->mask(Expression::when(Expression::state('country')->is('GB'), then: 'aa9 9aa', otherwise: '99999')),
                    TextInput::make('total')->mask(static fn (Get $get): ?Mask => $get('country') === 'GB' ? Mask::money(',', precision: 0) : null),
                ]),
                static::recordingForm('suggestions', [
                    TextInput::make('manufacturer')->datalist(['BMW', 'Ford', 'Toyota'])->live(),
                    $models(),
                    TextInput::make('notes'),
                ]),
                Form::make('vehicles')->schema([
                    Repeater::make('cars')->defaultItems(0)->schema([
                        TextInput::make('manufacturer')->live(),
                        $models(),
                    ]),
                ]),
                static::recordingForm('textarea', [
                    Textarea::make('description')->rows(3)->cols(60)->autosize()->disableGrammarly()->autocomplete(false)
                        ->extraInputAttributes(['spellcheck' => 'false'])->autofocus()->live()->stripCharacters('#')->trim()->minLength(2)->maxLength(4),
                    Textarea::make('reference')->readOnly()->length(2)->validationMessages(['size' => 'Use two characters.'])
                        ->placeholder(static fn (Get $get): ?string => $get('description'))
                        ->autosize(Expression::state('description')->is('short')),
                    Repeater::make('notes')->defaultItems(0)->schema([
                        Textarea::make('body')->trim()->maxLength(3),
                    ]),
                ]),
            ]),
            Page::make('rich-editor')->content([
                static::recordingForm('post', [
                    RichEditor::make('body')->richContent(RichContent::make()->json())->json(false)->required()->maxLength(12)->placeholder('Write a post…')
                        ->afterStateUpdated(static fn (Context $context) => $context->set('summary', $context->old())),
                    RichEditor::make('summary')->default('<p>Draft</p>')->richContent(RichContent::make()->json()->linkProtocols(['https']))->minLength(2),
                ], []),
            ]),
            static::richEditorFormattingPage(),
            static::richEditorAttachmentsPage(),
            static::richEditorBlocksPage(),
            static::richEditorMentionsPage(),
            static::repeaterOperationsPage(),
            static::schemaLayoutPage(),
            static::gridPage(),
            static::flexLayoutPage(),
            Page::make('repeater-simple-invalid')->content([
                Form::make('form')->schema([
                    Section::make('Dynamic')->schema(static fn (): array => [
                        Repeater::make('items')->defaultItems(0)->simple(TextInput::make('value'))->recordIdentity(),
                    ]),
                ]),
            ]),
            static::dynamicItemsPage(),
            static::repeaterSimplePage(),
            static::sectionSlotsPage(),
            static::fieldSlotsPage(),
            Page::make('section-labels')->content([static::recordingForm('labels', [
                TextInput::make('mode'),
                Section::make('Absent')->key('absent')
                    ->afterLabel(TextInput::make('missing')->required())
                    ->beforeLabel(TextInput::make('kept')->default('Server')->submittedWhenHidden()),
                Section::make('Blank')->key('blank')->label(" \u{00A0} ")
                    ->beforeLabel(TextInput::make('blank')->required())
                    ->aboveContent(TextInput::make('other')->required()),
                Section::make('Callback')->key('callback')->statePath('details')
                    ->beforeLabel(TextInput::make('name')->required())
                    ->label(static fn (Context $context): ?string => $context->get('mode') === 'show' ? 'Name' : null),
                Section::make('Expression')->key('expression')->statePath('shipping')
                    ->label(Expression::when(Expression::state('mode')->is('show'), 'Address', ' '))
                    ->afterLabel(TextInput::make('street')->required()),
                Section::make('Visible')->key('visible')->label('0')
                    ->afterLabel(TextInput::make('code')->required()),
            ])]),
            static::actionsPage(),
            Page::make('notification-buttons')
                ->headerActions([
                    Action::make('unship')
                        ->action(static fn (): string => 'Unshipped')
                        ->successNotificationTitle('Order unshipped')
                        ->successRedirectUrl('/admin/orders/5'),
                    Action::make('cancel')
                        ->requiresConfirmation()
                        ->action(static fn (): null => null),
                    Action::make('restricted')
                        ->hidden()
                        ->action(static fn (): null => null),
                ])
                ->content([
                    Action::make('archive')
                        ->hiddenTrigger()
                        ->action(static fn (): string => 'Archived'),
                    Form::make('order')->schema([
                        Action::make('refund')->action(static fn (): string => 'Refunded'),
                    ]),
                    Action::make('ship')->action(static function (): void {
                        Notification::make()
                            ->title('Order shipped')
                            ->actions([
                                Action::make('view')
                                    ->label('View order')
                                    ->button()
                                    ->url('/admin/orders/5', shouldOpenInNewTab: true)
                                    ->markAsRead(),
                                Action::make('unship')
                                    ->color('gray')
                                    ->page('/admin/notification-buttons')
                                    ->close(),
                                Action::make('track')
                                    ->dispatch('trackOrder', ['order' => 5])
                                    ->close(),
                                Action::make('audit')
                                    ->url('/admin/audit')
                                    ->hidden(),
                            ])
                            ->send();
                    }),
                ]),
            Page::make('notifications')->content([
                Action::make('publish')
                    ->successNotificationTitle('Old')
                    ->successNotification(Notification::make('post')->title('Published')->body(new HtmlString('<strong>Ready</strong>'))->info()->persistent())
                    ->failureNotification(Notification::make()->title('Old'))
                    ->failureNotificationTitle('Failed')
                    ->action(static function (): bool {
                        Notification::make('first')->title('Saved')->success()->send();
                        Notification::make('second')->title('Check')->warning()->icon('heroicon-bell')->iconColor('primary')->color('info')->send();

                        return true;
                    }),
            ]),
            Page::make('outcomes')->content([
                Action::make('checkout')
                    ->action(static fn (): int => 42)
                    ->after(static function (Action $action): void {
                        $action->partialSuccess('Order saved. Receipt not sent.');
                    }),
                Action::make('deliver')
                    ->action(static function (Action $action): int {
                        $action->partialSuccess('Order saved. Receipt not sent.');

                        return 42;
                    })
                    ->after(static function (Action $action): void {
                        $action->success();
                    }),
                Action::make('refuse')->action(static function (Action $action): void {
                    $action->failure('Order not saved.');
                }),
                Action::make('send')->schema([TextInput::make('email')])->action(static function (Action $action, array $data): void {
                    if ($data['email'] === 'invalid') {
                        throw ValidationException::withMessages(['email' => 'Choose a recipient.']);
                    }

                    $action->unknown('Order saved. Receipt delivery unknown.');
                }),
                Form::make('order')->schema([
                    TextInput::make('email'),
                    Action::make('check')->action(static function (): never {
                        throw ValidationException::withMessages([
                            'email' => 'Choose a recipient.',
                            'delivery' => 'Check delivery.',
                            'order' => 'Review the order.',
                        ]);
                    }),
                ]),
            ]),
            Page::make('text-colors')->content([static::textColors()]),
            static::customColors(),
            static::entriesPage(),
            static::textEntriesPage(),
            static::textColumnsPage(),
            static::columnLayoutPage(),
            static::iconColumnsPage(),
            static::colorColumnsPage(),
            static::imageColumnsPage(),
            Page::make('date-entries')->content(Schema::make()->subject(['at' => '2026-03-01T01:30:45Z'])->components([
                TextEntry::make('at')->key('date')->timezone('America/New_York')->date()->dateTimeTooltip('F Y H:i'),
                TextEntry::make('at')->key('time')->timezone('America/New_York')->time()->dateTooltip('l j F Y'),
                TextEntry::make('at')->key('combined')->timezone('America/New_York')->dateTime('j F Y H:i')->timeTooltip('H:i'),
                TextEntry::make('earlier')->state(static fn () => now()->subHours(49))->since()->sinceTooltip(),
            ])),
            static::iconEntriesPage(),
            static::colorEntriesPage(),
            static::imageEntriesPage(),
            static::repeatableEntriesPage(),
            static::keyValueEntriesPage(),
            static::keyValuePage(),
            static::tagsInputPage(),
            Page::make('builder')->content([
                static::recordingForm('article', [
                    Builder::make('body')->blocks([
                        'Content' => [
                            Block::make('heading')->icon('heroicon-o-h1')->maxItems(1)->preview('heading')
                                ->schema([TextInput::make('title')->required()]),
                            Block::make('paragraph')->schema([TextInput::make('text')->required()]),
                        ],
                        Block::make('draft')->hidden(),
                        Block::make('private')->authorize(false),
                    ])->collapsible()->cloneable()->searchable()->blockIcons()->blockPickerColumns(['md' => 2])
                        ->moveDownAction(static fn (Action $action): Action => $action->label('Later'))
                        ->minItems(1)->maxItems(3)->maxItemsForProcessing(4),
                ], ['body' => [['type' => 'heading', 'data' => ['title' => 'Welcome']]]]),
                Form::make('preview')->schema([
                    Builder::make('body')->blockPreviews(areInteractive: true)->blocks([
                        Block::make('heading')->preview('heading')->schema([TextInput::make('title')->required()]),
                    ]),
                ]),
            ]),
            Page::make('date-time-picker')->content([static::recordingForm('pickers', [
                DatePicker::make('day')->minDate('2026-03-01T00:30:00+09:00')->maxDate('2026-03-31')->default('2026-03-01'),
                TimePicker::make('alarm')->seconds(false)->minDate('09:05')->minutesStep(15)->default('09:20'),
                DateTimePicker::make('start')->native(false)->seconds(false)->minutesStep(15)
                    ->timezone('America/New_York')->date(static fn (Get $get): bool => $get('day') !== '2026-03-30')
                    ->minDate('2026-03-05T09:00')->maxDate('2026-11-01T05:30:00Z')
                    ->displayFormat('Y-m-d H:i')->default('2026-03-05 18:30'),
                DateRangePicker::make('period')->format('d/m/Y')->displayFormat('d.m.Y')
                    ->minDate('2026-03-01')->maxDate('2026-03-31')->disabledDates(['2026-03-12'])
                    ->minDays(2)->maxDays(5)
                    ->presets([DateRangePreset::Today, 'Sale' => ['2026-03-02', '2026-03-05'], DateRangePreset::MonthToDate])
                    ->default(['start' => '01/03/2026', 'end' => '02/03/2026']),
            ]), static::recordingForm('bounds', [
                DateTimePicker::make('window')->timezone('America/New_York')
                    ->minDate('2026-11-01T05:15:00Z')->maxDate('2026-11-01T06:05:00Z')->minutesStep(10),
                DateTimePicker::make('gap')->timezone('America/New_York')->maxDate('2026-03-08T02:30'),
            ])]),
            Page::make('form-settings')->content([
                Form::make('draft')->key('shown')->extraAttributes(['class' => 'compact', 'data-step' => 'one'])->schema([TextInput::make('name')]),
                Form::make('concealed')->hidden()->submitUsing(static fn (): null => null)->schema([TextInput::make('name')]),
                Form::make('absent')->visible(false)->submitUsing(static fn (): null => null)->schema([TextInput::make('name')]),
                Form::make('locked')->disabled()->submitUsing(static fn (): null => null)->schema([TextInput::make('name')]),
            ]),
            static::fieldBasesPage(),
            static::fieldsetsPage(),
            static::tabsPage(),
            static::fieldWrapperPage(),
            static::entryWrapperPage(),
        ]);
    }

    protected static function ticketDeskPage(): Page
    {
        $tickets = new ArrayObject([
            't1' => ['subject' => 'Refund', 'status' => 'open', 'agent' => '1'],
            't2' => ['subject' => 'Login', 'status' => 'closed', 'agent' => null],
        ]);
        $agents = ['1' => 'Ada', '2' => 'Grace', '3' => 'Linus'];

        return Page::make('ticket-desk')->content([
            Table::make()->key('tickets')
                ->columns([
                    TextColumn::make('subject'),
                    SelectColumn::make('status')
                        ->options(['open' => 'Open', 'pending' => 'Pending', 'closed' => 'Closed'])
                        ->disableOptionWhen(static fn (string $value): bool => $value === 'closed')
                        ->selectablePlaceholder(false)
                        ->disabled(static fn (Record $record): bool => $record->attributes['status'] === 'closed')
                        ->updateStateUsing(static function (Record $record, string $state) use ($tickets): void {
                            $tickets[$record->key]['status'] = $state;
                        }),
                    SelectColumn::make('agent')
                        ->searchableOptions()
                        ->options(static fn (?string $search): array => array_filter($agents, static fn (string $name): bool => $search === null || stripos($name, $search) !== false))
                        ->getOptionLabelsUsing(static fn (array $values): array => array_intersect_key($agents, array_flip($values)))
                        ->updateStateUsing(static function (Record $record, ?string $state) use ($tickets): void {
                            $tickets[$record->key]['agent'] = $state;
                        }),
                ])
                ->records(static fn (): array => $tickets->getArrayCopy()),
        ]);
    }

    protected static function approvalPage(): Page
    {
        $reports = new ArrayObject([
            'r7' => ['name' => 'Travel', 'approved' => false],
            'r9' => ['name' => 'Supplies', 'approved' => true],
        ]);

        return Page::make('approvals')->content([
            Table::make()->key('reports')
                ->columns([
                    TextColumn::make('name'),
                    CheckboxColumn::make('approved')
                        ->disabled(static fn (bool $state): bool => $state)
                        ->rules(['accepted'])
                        ->beforeStateUpdated(static function (Record $record) use ($reports): void {
                            $reports[$record->key]['name'] .= ' reviewed';
                        })
                        ->updateStateUsing(static function (Record $record, bool $state) use ($reports): void {
                            $reports[$record->key]['approved'] = $state;
                        })
                        ->afterStateUpdated(static function (Record $record) use ($reports): void {
                            $reports[$record->key]['name'] .= ' and saved';
                        }),
                ])
                ->records(static fn (): array => $reports->getArrayCopy()),
        ]);
    }

    protected static function richEditorFormattingPage(): Page
    {
        $content = RichContent::make()->textColors(['brand' => TextColor::make('Brand', '#123456', '#abcdef')])->customTextColors();

        return Page::make('rich-editor-formatting')->content([
            Form::make('post')->schema([
                RichEditor::make('body')->richContent($content)
                    ->toolbarButtons(static fn (): array => [
                        [ToolbarButtonGroup::make('Style', ['paragraph', 'h2', 'h3'])->textualButtons()],
                        ['bold', 'textColor', 'grid'],
                    ])->disableToolbarButtons(['h3', 'bold'])->enableToolbarButtons(['citation'])
                    ->tools([RichEditorTool::make('citation')->label('Cite')->toggle()->activeKey('blockquote')])
                    ->floatingToolbars(['paragraph' => ['bold', 'link']])
                    ->minHeight('12rem')->maxHeight('28rem')->stickyToolbar(),
            ]),
            TextEntry::make('preview')->richContent($content)
                ->state('<p style="text-align: end"><span class="color" data-color="brand" style="display:none">News</span></p>'),
        ]);
    }

    protected static function richEditorAttachmentsPage(): Page
    {
        $content = RichContent::make()->upload(Upload::make('photos')
            ->scopeUsing(static fn (): string => 'member')
            ->acceptedFileTypes(['image/png'])->maxSize(1)
            ->resolveExistingUsing(static fn (): null => null)
            ->previewUrlUsing(static fn (): string => '/preview'));

        return Page::make('rich-editor-attachments')->content([
            Form::make('post')->schema([
                RichEditor::make('body')->richContent($content)->resizableImages()
                    ->saveUploadedFileAttachmentUsing(static fn (): string => '7'),
            ])->submitUsing(static fn (): null => null),
            TextEntry::make('preview')->richContent($content)->state('<img data-id="7" src="/fake" alt="Forest">'),
        ]);
    }

    protected static function richEditorBlocksPage(): Page
    {
        $content = RichContent::make()->json()->customBlocks(['Layout' => [ConformanceHeroBlock::class, ConformanceDividerBlock::class]]);

        return Page::make('rich-editor-blocks')->content([
            static::recordingForm('post', [
                RichEditor::make('body')->richContent($content)->customBlocksGrid()->searchableCustomBlocks()->activePanel('customBlocks'),
            ], []),
            TextEntry::make('preview')->richContent($content)->state('<div data-type="customBlock" data-id="hero" data-config="{&quot;heading&quot;:&quot;Sale&quot;}">Forged</div>'),
        ]);
    }

    protected static function richEditorMentionsPage(): Page
    {
        $people = ['01' => 'Ada', '0' => 'Lin'];
        $content = RichContent::make()->json()
            ->mergeTags(['name' => static fn (): string => 'A & B'])
            ->mergeTagLabels(['name' => 'Customer'])
            ->mentions([
                MentionProvider::make('@')
                    ->getSearchResultsUsing(static fn (string $search): array => array_filter($people, static fn (string $name): bool => str_contains($name, $search)))
                    ->getLabelsUsing(static fn (array $ids): array => array_intersect_key($people, array_flip($ids)))
                    ->url(static fn (string $id): string => "/people/{$id}"),
                MentionProvider::make('#')->items(['0' => 'News']),
            ]);

        return Page::make('rich-editor-mentions')->content([
            static::recordingForm('post', [RichEditor::make('body')->richContent($content)->activePanel('mergeTags')], []),
            TextEntry::make('preview')->richContent($content)->state('<p><span data-type="mergeTag" data-id="name">Fake</span> <a data-type="mention" data-id="01" data-char="@" href="/fake">Fake</a></p>'),
        ]);
    }

    protected static function entryWrapperPage(): Page
    {
        return Page::make('entry-wrapper')->content(Schema::make()->subject(['name' => 'Ada', 'teams' => [['name' => 'Design']]])->components([
            TextEntry::make('name')
                ->hint('Public')
                ->hintIcon(Heroicon::OutlinedInformationCircle, 'Shown to customers')
                ->hintColor('success')
                ->hintAction(Action::make('copy')->action(static fn (): string => 'Copied'))
                ->afterLabel(Action::make('details'))
                ->suffixAction(Action::make('inspect')->icon(Heroicon::MagnifyingGlass))
                ->prefixActions(static fn (): array => [Action::make('first')->button()])
                ->suffixAction(Action::make('open')->button())
                ->prefixAction(Action::make('second')->trigger(Button::make()->size(Size::Large)))
                ->helperText(static fn (string $state): string => 'Length: ' . strlen($state))
                ->action(Action::make('edit')->action(static fn (): string => 'Edited'))
                ->extraAttributes(['data-value' => 'name'])
                ->extraEntryWrapperAttributes(['data-entry' => 'name', 'class' => 'one'])
                ->extraEntryWrapperAttributes(['class' => 'two'], merge: true),
            TextEntry::make('nickname')->placeholder('None')->tooltip('Hidden')->emptyTooltip('No nickname yet'),
            RepeatableEntry::make('teams')->hint('Teams')->helperText('Every team')->schema([TextEntry::make('name')]),
        ]));
    }

    protected static function fieldWrapperPage(): Page
    {
        return Page::make('field-wrapper')->content([
            Form::make('wrapper')->schema(Schema::make()->inlineLabel()->components([
                TextInput::make('name')
                    ->id(static fn (Get $get): string => 'name-' . $get('status'))
                    ->extraInputAttributes(['id' => 'replaced', 'aria-describedby' => 'note'])
                    ->hint('Max 20')
                    ->hintIcon(Heroicon::OutlinedInformationCircle, 'Shown publicly')
                    ->hintColor('danger')
                    ->hintAction(Action::make('fill')->button())
                    ->hintAction(static fn (): Action => Action::make('clear'))
                    ->hiddenLabel()
                    ->autofocus()
                    ->required()
                    ->markAsRequired(false)
                    ->extraAttributes(['data-replaced' => 'yes'])
                    ->extraAttributes(['class' => 'one'])
                    ->extraAttributes(['class' => 'two', 'data-on' => true], merge: true)
                    ->extraFieldWrapperAttributes(['data-wrapper' => 'name'])
                    ->aboveLabel('Above')
                    ->belowContent(Schema::between([Text::make('Below'), 'More', Action::make('suggest')]))
                    ->afterLabel('Removed')
                    ->afterLabel(null)
                    ->belowErrorMessage(static fn (Get $get): string => 'Status: ' . $get('status')),
                TextInput::make('status')->default('draft')->inlineLabel(false)
                    ->prefixAction(Action::make('inspect')->icon(Heroicon::OutlinedInformationCircle))
                    ->prefixActions([static fn (Get $get): Action => Action::make('check')->label('Check ' . $get('status'))->icon(Heroicon::CheckCircle)], isInline: true)
                    ->suffixAction(Action::make('reset')->icon(Heroicon::ArrowPath)->action(static fn (): string => 'Reset')),
                Select::make('category')->id('choice')
                    ->suffixActions([Action::make('add')->icon(Heroicon::Plus)])
                    ->suffixAction(ActionGroup::make('options')->actions([Action::make('manage')])),
            ])),
            Section::make('Details')->id('details')->extraAttributes(['data-section' => 'details'])
                ->aboveContent([Action::make('expand'), ActionGroup::make('tools')->button()->actions([Action::make('export')])])
                ->footer([Action::make('save')])->schema([
                    Text::make('Note')->id('note')->extraAttributes(['data-text' => 'note']),
                    UnorderedList::make()->id('removed')->id(null)->extraAttributes(['data-list' => 'terms'])->schema([Text::make('Terms')]),
                ]),
        ]);
    }

    protected static function tabsPage(): Page
    {
        return Page::make('tabs')->content([
            Form::make('edit')->schema([
                Tabs::make('Settings')->id('account-settings')->persistTab()->persistTabInQueryString('settings')
                    ->activeTab(2)->vertical()->scrollable(false)->contained(false)->activateTabOnFocus()
                    ->tabs([
                        Tab::make('Profile')->columns(2)->icon('heroicon-o-user')->iconPosition('after')->badge(0)
                            ->id('profile-panel')->extraAttributes(['id' => 'profile-header'])
                            ->schema([TextInput::make('name')->default('Ada')]),
                        Tab::make('Billing')->key('billing')
                            ->badge(static fn (Context $context): string => $context->getString('name'))
                            ->badgeColor(static fn (string $badge): string => $badge === 'Grace' ? 'success' : 'warning')
                            ->badgeIcon('heroicon-o-check')->badgeIconPosition('after')
                            ->badgeTooltip(Expression::when(Expression::state('name')->is('Grace'), 'Account owner', 'Member'))
                            ->lazyLoadedBadge()
                            ->schema(Schema::make()->components([TextInput::make('email')->required()])->lazyLoaded()),
                        Tab::make('Stats')->key('project.stats')->lazyLoaded(),
                        Tab::make('Secret')->hidden()->badge('Private')->lazyLoadedBadge(),
                    ]),
            ]),
        ]);
    }

    protected static function fieldsetsPage(): Page
    {
        return Page::make('fieldsets')->content([static::recordingForm('fieldsets', [
            TextInput::make('mode')->default('edit')->live(),
            Fieldset::make('Replaced')
                ->label(static fn (Context $context): HtmlString => new HtmlString($context->getString('/mode') === 'edit' ? '<strong>Contact</strong>' : '<em>Updated contact</em>'))
                ->contained(static fn (Context $context): bool => $context->getString('/mode') === 'edit')
                ->hiddenLabel(static fn (Context $context): bool => $context->getString('/mode') === 'view')
                ->markAsRequired(static fn (Context $context): bool => $context->getString('/mode') === 'edit')
                ->key('contact')->statePath('contact')
                ->columns(['default' => 1, 'md' => 3])
                ->disabled(Expression::state('/mode')->is('locked'))
                ->hidden(Expression::state('/mode')->is('hidden'))
                ->schema([
                    TextInput::make('name')->required()->default('Ada'),
                    TextEntry::make('plan')->state('Team'),
                    Fieldset::make(Expression::when(Expression::state('/mode')->is('edit'), then: 'Address', otherwise: 'Location'))
                        ->key('address')->statePath('address')->contained(false)->columns(1)
                        ->hiddenLabel(Expression::state('/mode')->is('view'))
                        ->markAsRequired(Expression::state('/mode')->is('edit'))
                        ->schema([TextInput::make('city')->required()->default('Paris')]),
                ]),
            Fieldset::make(new HtmlString('<strong>Defaults</strong>'))->key('defaults')
                ->hiddenLabel(Expression::state('/mode')->is('view'))->hiddenLabel(false)
                ->markAsRequired(Expression::state('/mode')->is('edit'))->markAsRequired(null)
                ->schema([
                    Text::make('Default columns'),
                    Fieldset::make('')->key('empty'),
                ]),
            Fieldset::make('Server hidden')->key('secret')->statePath('secret')->hidden()
                ->schema([TextInput::make('token')->default('server')]),
        ])]);
    }

    protected static function fieldBasesPage(): Page
    {
        return Page::make('field-bases')->content([static::recordingForm('bases', [
            TextInput::make('title')
                ->live()
                ->extraInputAttributes(['data-kind' => 'title', 'class' => 'one'])
                ->extraInputAttributes(['class' => 'two', 'spellcheck' => 'false'], merge: true)
                ->afterStateUpdated(static fn (Set $set, ?string $state) => $set('first', "first:{$state}"))
                ->afterStateUpdated(static fn (Set $set, ?string $state) => $set('second', "second:{$state}")),
            TextInput::make('first'),
            TextInput::make('second'),
            TextInput::make('code')
                ->extraInputAttributes(['data-replaced' => 'yes'])
                ->extraInputAttributes(['inputmode' => 'numeric'])
                ->rules(['min:3'])
                ->rules(['max:5']),
        ])]);
    }

    protected static function repeatableEntriesPage(): Page
    {
        $schema = Schema::make()->subject(['account' => ['teams' => [
            ['name' => 'Design', 'private' => 'secret', 'members' => [['name' => 'Ada'], ['name' => 'Grace']]],
            ['name' => 'Sales', 'members' => []],
        ]]]);

        return Page::make('repeatable-entries')->content($schema->components([
            RepeatableEntry::make('account.teams')->grid(2)->columns(2)->aboveLabel(Text::make('Our teams'))->schema([
                TextEntry::make('name'),
                RepeatableEntry::make('members')->contained(false)->placeholder('Nobody')->schema([TextEntry::make('name')]),
            ]),
            Form::make('edit')->fillUsing(static fn (): array => ['teams' => [['name' => 'Marketing']]])
                ->schema(Schema::make()->fromState()->components([
                    Repeater::make('teams')->defaultItems(0)->label(Expression::when(Expression::state('teams')->isFilled(), then: 'Teams', otherwise: 'Groups'))
                        ->partiallyRenderAfterStateUpdated()->table([TableColumn::make('Team')->markAsRequired()])->schema([TextInput::make('name')->required()]),
                    RepeatableEntry::make('teams')->table([TableColumn::make('Team')])->placeholder('Empty')->schema([TextEntry::make('name')]),
                ])),
            Form::make('conditional')->schema(Schema::make()->fromState()->components([
                Repeater::make('teams')->defaultItems(0)->schema([TextInput::make('name')]),
                Section::make('Directory')->schema(static fn (Get $get): array => $get('teams')
                    ? [RepeatableEntry::make('teams')->schema([TextEntry::make('name')])]
                    : [Text::make('Empty')]),
            ])),
            Form::make('mixed')->schema([
                TextInput::make('owner')->disabled()->label(static fn (): string => 'Owner'),
                Repeater::make('contacts')->defaultItems(0)->schema([TextInput::make('name')->default('New')]),
                Repeater::make('codes')->defaultItems(0)->schema([TextInput::make('code')->default(static fn (): string => 'Generated')]),
                Repeater::make('records')->defaultItems(0)->recordIdentity(),
                Repeater::make('approvals')->defaultItems(0)->deletable(static fn (): bool => true),
                Repeater::make('steps')->defaultItems(0)->reorderable(static fn (): bool => true),
            ]),
            Form::make('pinned')->fillUsing(static fn (): array => ['contacts' => [['name' => 'Ada']]])
                ->schema(Schema::make()->fromState()->components([
                    Repeater::make('contacts')->defaultItems(0)->schema([TextInput::make('name')]),
                    Repeater::make('teams')->defaultItems(0)->schema([TextInput::make('title')]),
                    RepeatableEntry::make('teams')->schema([TextEntry::make('/contacts.0.name')]),
                ])),
        ]));
    }

    protected static function tagsInputPage(): Page
    {
        return Page::make('tags-input')->content([
            static::recordingForm('tags', [
                TextInput::make('mode')->live(),
                TagsInput::make('keywords')->separator(',')->stripCharacters('#')->trim()
                    ->nestedRecursiveRules(['min:3', 'max:8'])
                    ->nestedRecursiveRule('alpha', static fn (Get $get): bool => $get('mode') === 'strict'),
                TagsInput::make('labels')->required()->stripCharacters('#')->suggestions(['bug', 'feature', 'docs'])->splitKeys([',', 'Tab'])
                    ->tagPrefix('#')->tagSuffix('!')->color(Color::Success)->reorderable()->placeholder('Add a label'),
                TagsInput::make('dynamic')
                    ->suggestions(static fn (Get $get): array => $get('mode') === 'on' ? ['first', 'second'] : [])
                    ->color(Expression::when(Expression::state('mode')->is('on'), then: 'danger', otherwise: 'gray'))
                    ->reorderable(Expression::state('mode')->is('on'))
                    ->tagPrefix(static fn (Get $get): ?string => $get('mode') === 'on' ? '@' : null),
                TagsInput::make('locked')->readOnly(),
                TagsInput::make('off')->disabled()->submittedWhenDisabled(),
            ], ['mode' => null, 'keywords' => 'red, #blue,, green', 'labels' => ['bug'], 'dynamic' => null, 'locked' => ['kept'], 'off' => ['set']]),
        ]);
    }

    protected static function keyValuePage(): Page
    {
        return Page::make('key-value')->content([
            static::recordingForm('defaults', [KeyValue::make('meta')]),
            static::recordingForm('rules', [KeyValue::make('meta')->rules(['required']), TextInput::make('note')->requiredWith('meta')]),
            static::recordingForm('disabled-rules', [KeyValue::make('meta')->disabled(), TextInput::make('note')->requiredWith('meta')]),
            static::recordingForm('filled', [
                KeyValue::make('map'),
                KeyValue::make('rows')->required(),
            ])->fillUsing(static fn (): array => [
                'map' => ['count' => 5, 'active' => true, 'stock' => 0, 'sold' => false, 'note' => null],
                'rows' => [['key' => 'b', 'value' => 'B'], ['key' => 'a', 'value' => 'A']],
            ]),
            static::recordingForm('custom', [
                TextInput::make('mode'),
                KeyValue::make('meta')
                    ->keyLabel('Property')
                    ->valueLabel(Expression::when(Expression::state('mode')->is('price'), then: 'Price', otherwise: ' '))
                    ->keyPlaceholder('Name')
                    ->valuePlaceholder(static fn (Context $context): string => 'Mode ' . $context->getString('mode'))
                    ->addActionLabel('Add property')
                    ->deleteActionLabel('Remove property')
                    ->reorderActionLabel('Move property')
                    ->reorderable()
                    ->editableKeys(false)
                    ->editableValues(Expression::state('mode')->isNot('locked')),
            ])->fillUsing(static fn (): array => ['mode' => 'price', 'meta' => ['cost' => 5]]),
            static::recordingForm('fixed', [KeyValue::make('meta')->addable(false)->deletable(false)])
                ->fillUsing(static fn (): array => ['meta' => ['a' => 'A', 'b' => 'B']]),
            static::recordingForm('products', [
                Repeater::make('products')->defaultItems(0)->schema([KeyValue::make('meta')->reorderable()]),
            ]),
            Form::make('rejected')->schema([
                Repeater::make('products')->defaultItems(0)->schema([
                    KeyValue::make('meta')->submitUsing(static fn (array $state): array => array_reverse($state, preserve_keys: true)),
                ]),
            ])->submitUsing(static fn (): never => throw ValidationException::withMessages([
                'products.0.meta.b' => 'Reserved.',
                'products.0.meta.og.title' => 'Too long.',
                'products.0.meta.1' => 'Unknown key.',
            ])),
            static::recordingForm('list', [KeyValue::make('meta')->submitAsList()]),
            Form::make('rejected-list')->schema([KeyValue::make('meta')->submitAsList()])
                ->submitUsing(static fn (): never => throw ValidationException::withMessages([
                    'meta.1.key' => 'Reserved.',
                    'meta.2.key' => 'Unknown row.',
                ])),
            static::recordingForm('nested', [
                Repeater::make('products')->schema([
                    TextInput::make('mode'),
                    KeyValue::make('details.meta')
                        ->valuePlaceholder(static fn (Context $context): string => 'Mode ' . $context->getString('mode'))
                        ->editableValues(Expression::state('mode')->isNot('locked')),
                ]),
            ])->fillUsing(static fn (): array => ['products' => [['mode' => 'locked', 'details' => ['meta' => ['a' => 'A']]]]]),
            static::recordingForm('hooks', [
                Section::make('Keys')->schema(static fn (Context $context): array => [
                    Text::make(implode(', ', array_map(strval(...), array_keys($context->get('meta'))))),
                ]),
                TextInput::make('source')->afterStateUpdated(static fn (Context $context) => $context->set('meta', match ($context->get('source')) {
                    'append' => $context->get('meta') + ['count' => count($context->get('meta'))],
                    'same' => $context->get('meta'),
                    'texts' => ['A', 'B'],
                    'row' => ['first' => $context->get('meta.x.key')],
                    'map' => ['01' => null, '7' => 5, 'og.title' => 'Title'],
                    'rows' => [['key' => 'b', 'value' => 'B'], ['key' => 'a', 'value' => 'A']],
                    'list' => [true, 'B'],
                    default => [],
                })),
                KeyValue::make('meta'),
                KeyValue::make('list')->submitAsList()->afterStateUpdated(static fn (Context $context, array $state) => $context->set('meta', $state)),
                Repeater::make('products')->defaultItems(0)->schema([
                    TextInput::make('source')->afterStateUpdated(static fn (Context $context) => $context->set('meta', $context->get('meta') + ['z' => 'Z'])),
                    KeyValue::make('meta'),
                ]),
            ]),
        ]);
    }

    protected static function iconEntriesPage(): Page
    {
        $tracked = Expression::state('tracking')->isFilled();
        $unused = static fn (): never => throw new RuntimeException('Unexpected empty entry callback');

        return Page::make('icon-entries')->content(Schema::make()->subject(['approved' => false])->components([
            IconEntry::make('approved')->boolean()->default(true),
            IconEntry::make('archived')->boolean($unused)->placeholder('Unknown')->emptyTooltip('Not checked')->url('/check')
                ->icon($unused)->color($unused)->size($unused)->tooltip($unused),
            IconEntry::make('published')->state([null, ' '])->default(false)->falseIcon(Heroicon::Clock)->falseColor('warning'),
            IconEntry::make('status')->state(ShippingStatus::Shipped)->size(IconSize::ExtraLarge),
            IconEntry::make('stages')->state(['sent', 'pending'])
                ->icon(static fn (string $state): Heroicon => $state === 'sent' ? Heroicon::Truck : Heroicon::Clock)
                ->color(static fn (string $state): string => $state === 'sent' ? 'success' : 'warning')
                ->size(static fn (string $state): IconSize => $state === 'sent' ? IconSize::Large : IconSize::Small)
                ->tooltip(static fn (string $state): string => ucfirst($state))
                ->url(static fn (string $state): string => '/orders/' . $state),
            Form::make('preview')->schema(Schema::make()->fromState()->components([
                TextInput::make('tracking'),
                IconEntry::make('tracking')->trueIcon(Expression::when($tracked, then: Heroicon::Truck, otherwise: Heroicon::Clock))
                    ->falseIcon(false)->trueColor('info')->falseColor('warning')->boolean($tracked)
                    ->size(Expression::when($tracked, then: IconSize::ExtraSmall, otherwise: IconSize::TwoExtraLarge)),
                IconEntry::make('checks')->state(Expression::when($tracked, then: 'sent', otherwise: ''))->default([true, null, false])
                    ->trueIcon(Heroicon::CheckBadge)->trueColor('info')->falseIcon(false)->wrap(false)->listWithLineBreaks(),
            ])),
        ]));
    }

    protected static function colorEntriesPage(): Page
    {
        $unused = static fn (): never => throw new RuntimeException('Unexpected empty entry callback');
        $copyColor = static fn (string $state): string => "Color: {$state}";

        return Page::make('color-entries')->content(Schema::make()->subject(['brand_color' => '#123abc'])->components([
            ColorEntry::make('brand_color')->copyable()->copyMessage(' '),
            ColorEntry::make('background')->placeholder('Not set')->emptyTooltip('No theme')->tooltip($unused)->copyable($unused),
            ColorEntry::make('overlay')->state([])->separator(',')->default('rgba(10, 20, 30, 0.5)')->alignEnd(),
            ColorEntry::make('gaps')->state([null, ' '])->copyable()->copyableState($copyColor),
            ColorEntry::make('palette')->state('#fff||hsl(210 50% 40%)')->separator('|')->wrap(false)->url('/theme')
                ->tooltip(static fn (string $state): string => match ($state) {
                    '#fff' => 'Light',
                    '' => 'Unset',
                    default => 'Dark',
                })
                ->copyable(static fn (string $state): bool => str_starts_with($state, 'hsl('))
                ->copyableState($copyColor)
                ->copyMessage('Accent copied'),
            Form::make('preview')->schema(Schema::make()->fromState()->components([
                TextInput::make('accent'),
                ColorEntry::make('accent')->default('rgb(4, 5, 6)')->copyable(Expression::state('accent')->isFilled())
                    ->copyableState($unused)->copyableState(null),
                ColorEntry::make('accent')->default('#abc')->copyable()->copyableState($copyColor),
                ColorEntry::make('accent')->placeholder('Not set')->copyable()->copyableState($copyColor),
                ColorEntry::make('accent')->default('#123')->tooltip($copyColor),
                ColorEntry::make('accent')->default('#456')->copyable(static fn (string $state): bool => $state === '#456'),
            ])),
        ]));
    }

    protected static function imageEntriesPage(): Page
    {
        $team = array_map(static fn (string $name): string => "https://example.com/{$name}.jpg", ['ada', 'ben', 'cy', 'di']);
        $unused = static fn (): never => throw new RuntimeException('Unexpected default image callback');

        return Page::make('image-entries')->content(Schema::make()->subject(['photo' => 'https://example.com/office.jpg', 'team' => $team, 'logo' => null])->components([
            ImageEntry::make('photo')->alt('Our office')->imageHeight(64)->square()->tooltip('London')->url('/offices/london')->openUrlInNewTab(),
            ImageEntry::make('team')
                ->circular()
                ->stacked()
                ->limit(2)
                ->limitedRemainingText()
                ->limitedRemainingTextTooltip(static fn (array $state): string => count($state) . ' people')
                ->alt(static fn (string $state): string => basename($state, '.jpg'))
                ->extraImgAttributes(['loading' => 'lazy'])
                ->extraImgAttributes(static fn (string $state): array => ['data-person' => basename($state, '.jpg')], merge: true)
                ->defaultImageUrl($unused),
            ImageEntry::make('logo')->defaultImageUrl('/images/default-logo.svg')->alt('Default logo')->imageWidth('6rem'),
            ImageEntry::make('banner')->placeholder('No banner')->emptyTooltip('Upload a banner')->url('/banners')->wrap(false),
        ]));
    }

    protected static function keyValueEntriesPage(): Page
    {
        $schema = Schema::make()->subject([
            'meta' => [1 => 'one', 'archived' => false, 'nested' => ['mode' => 'dark/light', 'sizes' => [1.0, 2.5]], 'notes' => null, 'zero' => 0],
            'settings' => [['key' => '2', 'value' => 'two'], ['key' => 1, 'value' => 'one']],
            'empty' => [],
        ]);

        return Page::make('key-value-entries')->content($schema->components([
            KeyValueEntry::make('meta'),
            KeyValueEntry::make('settings')->keyLabel('Property')->valueLabel(static fn (array $state): string => count($state) . ' settings')
                ->inlineLabel()->url('/settings')->tooltip('All settings'),
            KeyValueEntry::make('missing')->default(['fallback' => 'yes']),
            KeyValueEntry::make('empty')->placeholder('Nothing')->emptyTooltip('None yet'),
            KeyValueEntry::make('meta')->key('override')->state(static fn (): array => ['a' => 'A', 'b' => 'B'])->alignEnd(),
        ]));
    }

    protected static function textColumnsPage(): Page
    {
        return Page::make('text-columns')->content([
            Table::make()->key('invoices')
                ->columns([
                    TextColumn::make('number')->copyable()->copyMessage('Number copied')->fontFamily(FontFamily::Mono)->weight(FontWeight::Medium),
                    TextColumn::make('customer')->description(static fn (Record $record): string => $record->attributes['email'])->placeholder('Guest'),
                    TextColumn::make('total')->money('eur', divideBy: 100),
                    TextColumn::make('due_at')->date()->dateTimeTooltip('Y-m-d H:i', 'America/New_York'),
                    TextColumn::make('notes')->limit(10)->wrap()->lineClamp(2)->placeholder('No notes'),
                    TextColumn::make('tags')->separator()->badge()->listWithLineBreaks()->limitList(1)->expandableLimitedList()
                        ->color(static fn (string $state): string => $state === 'urgent' ? 'danger' : 'gray'),
                    TextColumn::make('lines')->bulleted()->limitList(1),
                    TextColumn::make('status')->formatStateUsing(static fn (string $state): string => ucfirst($state))
                        ->copyable()->copyableState(static fn (string $state): string => "#{$state}"),
                    TextColumn::make('summary')->markdown(),
                    TextColumn::make('reference')->state('A42')->icon('heroicon-o-check')->iconColor('success')->iconPosition(IconPosition::After)
                        ->size(TextSize::Large)->tooltip('Reference')->description('Draft', position: 'above')->description('Internal', position: 'above')->description('Reviewed'),
                ])
                ->records(static fn (): array => [
                    'inv-1' => [
                        'number' => 'INV-1', 'customer' => 'Northwind', 'email' => 'billing@northwind.test', 'total' => 123456,
                        'due_at' => '2026-03-04 05:06:07', 'notes' => 'The quick brown fox jumps', 'tags' => 'urgent,net30',
                        'lines' => ['Design', 'Hosting'], 'status' => 'draft', 'summary' => '**Bold**',
                    ],
                    'inv-2' => [
                        'number' => 'INV-2', 'customer' => null, 'email' => 'guest@example.test', 'total' => 0, 'due_at' => null,
                        'notes' => '   ', 'tags' => null, 'lines' => [], 'status' => 'paid', 'summary' => null,
                    ],
                ]),
        ]);
    }

    protected static function columnLayoutPage(): Page
    {
        return Page::make('column-layout')->content([
            Table::make()->key('invoices')
                ->columns([
                    TextColumn::make('number')->width(120)->wrapHeader(),
                    TextColumn::make('status')->width('1%')->verticallyAlignStart(),
                    ColumnGroup::make('Amounts', [
                        TextColumn::make('subtotal')->alignEnd(),
                        TextColumn::make('tax')->alignEnd()->toggleable(isToggledHiddenByDefault: true),
                        TextColumn::make('total')->alignEnd()->grow(),
                    ])->alignCenter()->wrapHeader(),
                    TextColumn::make('risk')->alignCenter()->headerTooltip('Score from 0 to 100'),
                    ColumnGroup::make('Internal', [TextColumn::make('margin')->hidden()]),
                ])
                ->reorderableColumns()
                ->records(static fn (): array => [
                    'inv-1' => ['number' => 'INV-1', 'status' => 'paid', 'subtotal' => 100, 'tax' => 20, 'total' => 120, 'risk' => 7, 'margin' => 30],
                ]),
        ]);
    }

    protected static function iconColumnsPage(): Page
    {
        return Page::make('icon-columns')->content([
            Table::make()->key('tasks')
                ->columns([
                    IconColumn::make('is_done'),
                    IconColumn::make('is_paid')->boolean()->trueIcon(false)->false(Heroicon::Clock, 'warning'),
                    IconColumn::make('priority')
                        ->icon(static fn (string $state): Heroicon => $state === 'high' ? Heroicon::Fire : Heroicon::Minus)
                        ->color(static fn (string $state): ?string => $state === 'high' ? 'danger' : null)
                        ->size(static fn (string $state): IconSize => $state === 'high' ? IconSize::ExtraLarge : IconSize::Large)
                        ->tooltip(static fn (string $state): string => ucfirst($state))
                        ->placeholder('No priority'),
                    IconColumn::make('checks')->wrap()->listWithLineBreaks(),
                    IconColumn::make('is_archived')->boolean(false)->placeholder('Never'),
                ])
                ->records(static fn (): array => [
                    't-1' => ['is_done' => true, 'is_paid' => 1, 'priority' => 'high', 'checks' => [true, false, null], 'is_archived' => false],
                    't-2' => ['is_done' => false, 'is_paid' => '0', 'priority' => 'low', 'checks' => [], 'is_archived' => true],
                    't-3' => ['is_done' => null, 'is_paid' => null, 'priority' => null, 'checks' => null, 'is_archived' => null],
                ]),
        ]);
    }

    protected static function colorColumnsPage(): Page
    {
        return Page::make('color-columns')->content([
            Table::make()->key('labels')
                ->columns([
                    ColorColumn::make('color')->copyable()->copyMessage('Color copied')->copyableState(static fn (string $state): string => strtoupper($state)),
                    ColorColumn::make('palette')->separator()->wrap()->tooltip(static fn (string $state): string => "Swatch {$state}")
                        ->copyable(static fn (string $state): bool => str_starts_with($state, '#')),
                    ColorColumn::make('accent')->placeholder('No accent')->emptyTooltip('Pick an accent'),
                ])
                ->records(static fn (): array => [
                    'bug' => ['color' => ' #ef4444 ', 'palette' => '#ef4444,rgb(0 0 0),,hsl(0 0% 100%)', 'accent' => null],
                    'feature' => ['color' => 'not a color', 'palette' => null, 'accent' => 'oklch(70% 0.1 200)'],
                    'chore' => ['color' => ' ', 'palette' => ' , ', 'accent' => false],
                ]),
        ]);
    }

    protected static function imageColumnsPage(): Page
    {
        $team = array_map(static fn (string $name): string => "https://example.com/{$name}.jpg", ['ada', 'ben', 'cy', 'di']);

        return Page::make('image-columns')->content([
            Table::make()->key('people')
                ->columns([
                    ImageColumn::make('avatar')
                        ->circular()
                        ->alt(static fn (Record $record): string => "Photo of {$record->attributes['name']}")
                        ->tooltip('Profile photo'),
                    ImageColumn::make('team')
                        ->circular()
                        ->stacked()
                        ->imageSize(32)
                        ->limit(2)
                        ->limitedRemainingText()
                        ->limitedRemainingTextTooltip(static fn (array $state): string => count($state) . ' people')
                        ->alt(static fn (string $state): string => basename($state, '.jpg'))
                        ->extraImgAttributes(['loading' => 'eager']),
                    ImageColumn::make('logo')->square()->wrap()->defaultImageUrl('/images/default-logo.svg')->alt('Default logo'),
                    ImageColumn::make('banner')->imageHeight('3rem')->placeholder('No banner')->emptyTooltip('Upload a banner'),
                ])
                ->records(static fn (): array => [
                    'p-1' => ['name' => 'Ada', 'avatar' => 'https://example.com/ada.jpg', 'team' => $team, 'logo' => null, 'banner' => null],
                    'p-2' => ['name' => 'Ben', 'avatar' => 'data:image/png;base64,AA==', 'team' => [], 'logo' => 'https://example.com/logo.png', 'banner' => ['https://example.com/a.jpg', '']],
                ]),
        ]);
    }

    protected static function textEntriesPage(): Page
    {
        $schema = Schema::make()->subject([
            'published_at' => '2026-03-04 05:06:07', 'price' => 123456, 'total' => 1234.5, 'status' => 'draft',
            'bio' => 'The quick brown fox jumps over the lazy dog', 'tags' => 'red,green', 'notes' => '**Bold**',
            'authors' => ['Ada', 'Grace', 'Hedy', 'Joan'],
            'orders' => [['total' => 0], ['total' => -2], ['total' => '12.50'], ['total' => null]],
            'returns' => [],
        ]);

        return Page::make('text-entries')->content($schema->components([
            TextEntry::make('published_at')->key('date')->date(),
            TextEntry::make('published_at')->key('dateTime')->dateTime('Y-m-d H:i', 'America/New_York'),
            TextEntry::make('total')->numeric(decimalPlaces: 2)->color('success')->url('/totals'),
            TextEntry::make('total')->key('separators')->numeric(2, ',', '.'),
            TextEntry::make('price')->money('eur', divideBy: 100),
            TextEntry::make('bio')->limit(10)->prefix('By ')->suffix('!'),
            TextEntry::make('bio')->key('words')->words(3, end: ' (more)'),
            TextEntry::make('status')->formatStateUsing(static fn (string $state): string => ucfirst($state))
                ->copyable()->copyableState(static fn (string $state): string => "#{$state}"),
            TextEntry::make('tags')->separator()->badge()
                ->color(static fn (string $state): string => $state === 'red' ? 'danger' : 'gray'),
            TextEntry::make('authors')->listWithLineBreaks()->limitList(2)
                ->url(static fn (string $state): string => '/authors/' . strtolower($state)),
            TextEntry::make('authors')->key('expandable')->bulleted()->limitList(3)->expandableLimitedList(),
            TextEntry::make('authors')->key('inline'),
            TextEntry::make('notes')->markdown(),
            TextEntry::make('status')->key('styled')->color('primary')->icon('heroicon-o-check')->iconColor('success')
                ->iconPosition(IconPosition::After)->size(TextSize::Large)->weight(FontWeight::Bold)->fontFamily(FontFamily::Mono)->lineClamp(2)->wrap(false)
                ->copyable()->copyMessage('Done'),
            TextEntry::make('none')->state([])->placeholder('None'),
            TextEntry::make('orders_count')->counts('orders'),
            TextEntry::make('subtotal')->sum('orders', 'total')->money('USD'),
            TextEntry::make('average')->avg('orders', 'total'),
            TextEntry::make('lowest')->min('orders', 'total'),
            TextEntry::make('highest')->max('orders', 'total'),
            TextEntry::make('returns_count')->counts('returns')->default(42),
            TextEntry::make('refunds')->sum('returns', 'total')->placeholder('None'),
            TextEntry::make('invoices_count')->counts('invoices')->placeholder('Not loaded'),
            TextEntry::make('status')->key('rich')->limit(1)->copyable()
                ->formatStateUsing(static fn (string $state): HtmlString => new HtmlString('<strong>' . e($state) . '</strong>')),
            TextEntry::make('published_at')->key('zoned')->timezone('America/New_York')->time('H:i')->dateTimeTooltip('Y-m-d H:i'),
        ]));
    }

    protected static function entriesPage(): Page
    {
        $schema = Schema::make()->subject([
            'customer' => ['contacts' => [['display_name' => 'Ada']], 'secret' => 'Private'],
            'plan' => 'Private',
            'account' => ['contacts' => [['name' => 'Ada', 'region' => '  ', 'secret' => 'Private']]],
            'name' => 'Root', 'secret' => 'Private',
        ]);

        return Page::make('entries')->content($schema->components([
            TextEntry::make('customer.contacts.0.display_name')->key('customer')
                ->default(static fn (): never => throw new RuntimeException('Unexpected entry default'))
                ->inlineLabel()->alignment(Alignment::End)
                ->tooltip(static fn (string $state): string => 'Customer: ' . $state)
                ->url('/customers/42')->openUrlInNewTab()
                ->belowLabel('Primary contact'),
            TextEntry::make('count')->state(0)->default(9)->placeholder('Unknown')->hiddenLabel(),
            TextEntry::make('enabled')->state(false)->default(true),
            TextEntry::make('plan')->state(null)->default('Standard')
                ->tooltip(static fn (string $state): string => 'Plan: ' . $state),
            TextEntry::make('missing')->placeholder('Not provided'),
            TextEntry::make('secret')->key('secret')->hidden()
                ->state(static fn (): never => throw new RuntimeException('Hidden entry evaluated'))
                ->slot('afterContent', static fn (): never => throw new RuntimeException('Hidden slot evaluated')),
            ConformanceScore::make('rating')->state(4)->maximum(5),
            TextEntry::make('boundary')->state(9007199254740991),
            TextEntry::make('identifier')->state(9007199254740993),
            TextEntry::make('negative')->default(-9007199254740993),
            static::recordingForm('edit', [
                TextInput::make('city'),
                TextEntry::make('summary')->state(static fn (Context $context): string => 'City: ' . $context->getString('city'))
                    ->label(Expression::when(Expression::state('city')->is('York'), then: 'Office', otherwise: 'Location')),
                TextEntry::make('authors')->state(['Ada', 'Grace'])->bulleted(Expression::state('city')->is('York'))->limitList(1)->expandableLimitedList(),
                Section::make('Preview')->schema(Schema::make()->fromState()->components([
                    TextEntry::make('city'),
                    TextEntry::make('city')->default('Unknown'),
                    TextEntry::make('city')->state('Original'),
                    TextEntry::make('summary')->placeholder('Missing'),
                    TextEntry::make('delivery')
                        ->state(Expression::when(Expression::state('city')->is('York'), then: 'Local', otherwise: ''))
                        ->default(Expression::when(Expression::state('city')->is('Bath'), then: 'Courier', otherwise: 'Standard')),
                ])),
            ], initial: ['city' => 'Bath']),
            Section::make('Account')->key('account')->statePath('account')->schema(Schema::make()->inlineLabel()->components([
                Section::make('Contacts')->statePath('contacts.0')->schema(Schema::make()->columns(['md' => 2])->dense()->components([
                    TextEntry::make('name')->columnSpanFull(),
                    TextEntry::make('region')->default('Local')->tooltip(static fn (string $state): string => 'Region: ' . $state),
                    TextEntry::make('name')->state('Override')->inlineLabel(false),
                    TextEntry::make('name')->state('   ')->placeholder('Unknown'),
                    ConformanceScore::make('rating')->state(4)->maximum(5),
                    TextEntry::make('secret')->hidden(static fn (): bool => true)
                        ->state(static fn (): never => throw new RuntimeException('Hidden entry evaluated')),
                ])),
            ])),
            TextEntry::make('name'),
            TextEntry::make('account.contacts.00.name'),
            TextEntry::make('missing')->state('')->default('  ')->placeholder('Unknown'),
            TextEntry::make('code')->state('0')->default('other'),
            Section::make('Breakdown')->statePath('summary')->schema(Schema::make()->subject(['total' => 42])->components([
                TextEntry::make('total')->tooltip(static fn (array $subject, array $parentSubject): string => $parentSubject['name'] . ': ' . $subject['total']),
            ])),
        ]));
    }

    public static function navigationPanel(): Panel
    {
        return Panel::make('navigation')->errorNotifications(false)->brandName('Acme')->navigationGroups([
            NavigationGroup::make('Settings')->icon(Heroicon::OutlinedCog6Tooth),
            NavigationGroup::make('Content'),
        ])->pages([
            Page::make('site-settings')->navigationGroup('Settings')->navigationIcon('heroicon-o-cog-6-tooth')->activeNavigationIcon('heroicon-s-cog-6-tooth'),
            Page::make('billing')->navigationGroup('Settings')->navigationSort(-2),
            Page::make('reports')->navigationLabel('All reports')->navigationIcon(Heroicon::ChartBar)->navigationSort(2),
            Page::make('audit')->registerNavigation(false),
            Page::make('join')->registerNavigation(false)->content([
                Form::make('invitation')->submitDirectly()->schema([TextInput::make('code')->required()->minLength(5)])
                    ->submitUsing(static function (array $data): void {
                        if ($data['code'] === 'expired') {
                            throw ValidationException::withMessages(['code' => 'Invitation expired.']);
                        }
                    }),
                Form::make('contact')
                    ->header(static fn (): Schema => Schema::center(TextInput::make('note')->default('Header')->required()))
                    ->footer(Schema::end([TextInput::make('note')->default('Footer'), Action::make('cancel')->url('/navigation')]))
                    ->successNotificationTitle(static fn (Get $get): string => 'Sent ' . $get('header.note'))
                    ->failureNotificationTitle('Could not send.')
                    ->submitAction(static fn (Action $action): Action => $action->disabled(Expression::state('code')->isBlank()))
                    ->submitActionLabel('Send')
                    ->schema([TextInput::make('code')->required()]),
                Form::make('other')->submitDirectly()->submitAction(false)->schema([TextInput::make('code')->required()])
                    ->header(Schema::end(Action::make('send')->submit('other')))
                    ->footer('Removed')->footer(null),
            ]),
            SimplePage::make('welcome')->content([
                Center::make()->maxWidth(Width::Large)->schema([
                    Form::make('project')->schema([
                        TextInput::make('name')->required(),
                        Repeater::make('tasks')->defaultItems(0)->schema([
                            Center::make()->maxWidth(Expression::when(Expression::state('title')->isFilled(), Width::Medium, Width::Small))
                                ->schema([TextInput::make('title')]),
                        ]),
                    ]),
                ]),
            ]),
            Page::make('overview')->title('Overview')->heading('Welcome back')->subheading('Here is what changed.')->navigationSort(1),
            Page::make('help')->subheading('')->navigationIcon(''),
            Page::make('archive')->navigationGroup('Archive')->navigationSort(-5),
            Page::make('posts')->navigationGroup('Content'),
        ]);
    }

    protected static function customColors(): Page
    {
        return Page::make('custom-colors')
            ->content([Form::make('styling')->schema([
                TextInput::make('mode'),
                Text::make('Fixed')->color('navy')->size('lg')->weight('bold')->badge(),
                Text::make('Callback')->color(static fn (Context $context): string | Color => $context->getString('mode') === 'brand' ? 'brand' : Color::Indigo),
                Text::make('Expression')->color(Expression::when(Expression::state('mode')->is('brand'), then: 'brand', otherwise: 'navy')),
                Text::make('Reset')->color(static fn (): never => throw new RuntimeException('Replaced color callback ran'))->color(null)->badge()->badge(false),
            ])]);
    }

    protected static function textColors(): Form
    {
        return Form::make('styling')->schema([
            TextInput::make('status'),
            Section::make('Publication')->key('article')->statePath('article')->schema([
                TextInput::make('status'),
                Text::make('Default'),
                Text::make('Published')->color('success')->size('lg')->weight('bold')->badge(),
                Text::make(Expression::when(Expression::state('status')->is('published'), then: 'Published', otherwise: 'Draft'))
                    ->color(Expression::when(Expression::state('status')->is('published'), then: 'success', otherwise: 'warning'))
                    ->size(Expression::when(Expression::state('status')->is('published'), then: 'xl', otherwise: 'xs'))
                    ->weight(Expression::when(Expression::state('status')->is('published'), then: 'semibold', otherwise: 'medium'))
                    ->badge(Expression::state('status')->is('published'))
                    ->hidden(Expression::state('status')->is('hidden')),
                Text::make('Server color')
                    ->color(static fn (Context $context): string => $context->getString('status') === 'published' ? 'success' : 'danger'),
                Text::make('Secret')->color('danger')->hidden(),
                Text::make('Server typography')
                    ->size(static fn (Context $context): string => $context->getString('status') === 'published' ? 'md' : 'lg')
                    ->weight(static fn (Context $context): string => $context->getString('status') === 'published' ? 'bold' : 'normal')
                    ->badge(static fn (Context $context): bool => $context->getString('status') === 'published'),
                Text::make('Reset')
                    ->color(static fn (): never => throw new RuntimeException('Replaced color evaluated'))->color('gray')
                    ->size(static fn (): never => throw new RuntimeException('Replaced size evaluated'))->size('sm')
                    ->weight(static fn (): never => throw new RuntimeException('Replaced weight evaluated'))->weight('normal')
                    ->badge(static fn (): never => throw new RuntimeException('Replaced badge evaluated'))->badge(false),
            ]),
        ]);
    }

    protected static function validationPage(): Page
    {
        return Page::make('validation')->content([static::recordingForm('validation', [
            TextInput::make('username')->required()->maxLength(20)->rules(['alpha_dash'])
                ->validationMessages(['alpha_dash' => 'Use letters, numbers, dashes or underscores.'])
                ->validationAttribute('login name'),
            TextInput::make('nickname')->required()->validationAttribute('handle')
                ->validationMessages(['required' => 'We need your :attribute.']),
            TextInput::make('plan'),
            TextInput::make('seats')->rules(static fn (Get $get): array => $get('plan') === 'team' ? ['required'] : []),
            Repeater::make('members')->defaultItems(0)->schema([
                TextInput::make('email'),
                TextInput::make('confirm_email')->rules(['same:email'])->validationMessages(['same' => 'The emails must match.']),
            ]),
            TextInput::make('code')->label('Code')->rules([
                static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value === 'admin') {
                        $fail(":attribute can't be admin.");
                    }
                },
            ]),
            TextInput::make('token')->submitted(false)->validated(false)->rules(['min:10']),
            TextInput::make('pin')->submitted(false)->rules(['min:4']),
            TextInput::make('lead')->rules(['same:members.k1.email'])->validationMessages(['same' => 'The lead must match the first member.']),
            TextInput::make('slug')->rules(['alpha_dash', 'min:5'])->showAllValidationMessages()->allowHtmlValidationMessages()
                ->validationMessages(['alpha_dash' => 'Use <em>letters</em>, numbers, dashes or underscores.', 'min' => 'Use at least 5 characters.']),
        ])]);
    }

    protected static function validationShortcutsPage(): Page
    {
        return Page::make('validation-shortcuts')->content([static::recordingForm('shortcuts', [
            TextInput::make('type'),
            TextInput::make('email'),
            Section::make('Billing')->statePath('billing')->schema([
                TextInput::make('company')->requiredIf('../type', 'business'),
                TextInput::make('contact_email')->different('/email'),
                TextInput::make('confirmation')->same('email', isStatePathAbsolute: true),
            ]),
            TextInput::make('username')->alphaDash()->startsWith(['user_'])->validationMessages(['starts_with' => 'Start with user_.']),
            TextInput::make('status')->in(['draft', 'published']),
            TextInput::make('code')->regex('/^[A-Z]{3}$/'),
            TextInput::make('slug')->notIn(['admin']),
            TextInput::make('min_price')->numeric(),
            TextInput::make('max_price')->numeric()->gt('min_price'),
            Select::make('kinds')->multiple()->options(['' => 'None', 'a' => 'A'])->in(['a']),
            Repeater::make('teams')->schema([
                Select::make('codes')->multiple()->options(['1' => 'One', '01' => 'Zero one'])->distinct(),
            ]),
        ])]);
    }

    protected static function selectDefaultsPage(): Page
    {
        $options = ['a' => 'A', 'b' => 'B'];
        $form = static::recordingForm('form', [
            Select::make('fixed')->multiple()->options($options)
                ->default(static fn (): never => throw new RuntimeException('Replaced default ran'))
                ->default(['b', 'a', 'b'])
                ->fillUsing(static function (mixed $state): mixed {
                    if ($state !== ['b', 'a', 'b']) {
                        throw new RuntimeException('Expected raw default choices');
                    }

                    return $state;
                }),
            Select::make('single')->options($options)->default(['b', 'a']),
            Select::make('derived')->multiple()->default(['b'])
                ->default(static fn (Context $context): array => ['a', $context->getString('single')])
                ->searchable()->options(static fn (?string $search): array => [])->getOptionLabelsUsing(static fn (): array => $options),
        ]);

        $fillEmptyList = static fn (mixed $state): mixed => $state === [] ? ['b'] : $state;
        $fill = Form::make('fill')->fillUsing(static fn (): array => [
            'null' => null, 'empty' => [], 'filled' => ['a'],
            'rows' => [['tags' => null], [], ['tags' => []]],
        ])->schema([
            Select::make('implicit')->multiple()->fillUsing($fillEmptyList),
            Select::make('null')->multiple()->default(['b'])->fillUsing($fillEmptyList),
            Select::make('empty')->multiple()->default(['b']),
            Select::make('filled')->multiple()->default(['b']),
            Select::make('blank')->default(['', 'b']),
            Select::make('scalar')->multiple()->default('b'),
            Repeater::make('rows')->defaultItems(0)->schema([
                TextInput::make('name')->default('b'),
                Select::make('tags')->multiple()->options($options)
                    ->default(static fn (Context $context): array => [$context->getString('name'), 'a']),
            ]),
        ]);

        $multiple = Expression::state('mode')->is('multiple');
        $reactive = Form::make('reactive')->schema([
            TextInput::make('mode')->default('multiple')->live(),
            Select::make('first')->options($options)->default(Expression::when($multiple, then: 'b', otherwise: 'a')),
            Select::make('choice')->options($options)->multiple(Expression::state('mode')->isNot('single'))
                ->default(Expression::when($multiple, then: ['b', 'a'], otherwise: ['b'])),
            Section::make('Extra')->key('extra')->schema(static fn (Context $context): array => $context->getString('mode') === 'extra'
                ? [Select::make('introduced')->multiple()->options($options)
                    ->default(static fn (Context $context): array => [$context->getString('first'), 'b'])]
                : []),
        ]);

        return Page::make('select-defaults')->content([
            $form, $fill, $reactive,
            Form::make('invalid')->schema([
                Select::make('disabled')->multiple()->default(['blocked'])->options([SelectOption::make('blocked', 'Blocked')->disabled()]),
                Select::make('unknown')->multiple()->default(static fn (): array => ['missing'])->options($options),
                Select::make('remote')->multiple()->default(['missing'])->searchable()->options(static fn (?string $search): array => [])->getOptionLabelsUsing(static fn (): array => []),
            ]),
        ]);
    }

    protected static function regressionsPage(): Page
    {
        $saved = false;
        $options = [SelectOption::make('0', 'Zero'), SelectOption::make('00', 'Double zero'), SelectOption::make('01', 'Leading one'), SelectOption::make('1', 'One')];
        $resolve = static fn (): array => $options;
        $owners = static function (string $key, array $order): Form {
            $schema = [TextInput::make('mode')->default('a')->live(), TextInput::make('shared_extra')->default('prefix')];

            foreach ($order as $owner) {
                $schema[] = Section::make($owner)->key($owner)->statePath('shared')
                    ->visible(static fn (Context $context): bool => $context->getString('/mode') === $owner)
                    ->schema([
                        TextInput::make('value'),
                        Repeater::make('groups')->defaultItems(0)->schema([Repeater::make('members')->defaultItems(0)->schema([TextInput::make('value')])]),
                    ]);
            }

            return static::recordingForm($key, $schema)->fillUsing(static fn (): array => [
                'mode' => 'a', 'shared_extra' => 'prefix', 'shared' => ['value' => 'server', 'groups' => [['members' => [['value' => 'nested-server']]]]],
            ]);
        };
        $submissionOwners = static function (string $key, array $order): Form {
            $schema = [TextInput::make('groups_extra')->default('prefix')];

            foreach ($order as $owner) {
                $name = $owner === 'kept' ? 'value' : 'excluded_value';
                $schema[] = Repeater::make('groups')->defaultItems(0)->key($owner)->submitted($owner === 'kept')->schema([
                    TextInput::make($name)->rules(['min:3']),
                    Repeater::make('members')->defaultItems(0)->schema([TextInput::make($name)->rules(['min:3'])]),
                ]);
            }

            return static::recordingForm($key, $schema);
        };

        return Page::make('regressions')->content([
            Form::make('partial')->schema([
                TextInput::make('mode')->default('on')->live()->partiallyRenderComponentsAfterStateUpdated(['vault.secret', 'vault.rows', 'control'])
                    ->afterStateUpdated(static function (Context $context): void {
                        $context->set('secret', 'changed-secret');
                        $context->set('rows.0.secret', 'changed-row');
                        $context->set('control', 'checked');
                    }),
                Section::make('Vault')->key('vault')->hidden(static fn (Context $context): bool => $context->getString('mode') !== 'on')->schema([
                    TextInput::make('secret')->default('server-secret'),
                    Repeater::make('rows')->defaultItems(0)->schema([TextInput::make('secret')]),
                ]),
                TextInput::make('control')->default('control'),
            ])->fillUsing(static fn (): array => ['rows' => [['secret' => 'server-row']]]),
            $owners('owners', ['a', 'b']),
            $owners('reversed', ['b', 'a']),
            static::recordingForm('identities', [
                Select::make('single')->options($options)->live(),
                Select::make('multiple')->multiple()->options($options),
                Select::make('remote')->searchable()->options(static fn (?string $search): array => $search === null ? [] : $options)->getOptionLabelsUsing($resolve),
                Select::make('remotes')->multiple()->searchable()->options(static fn (?string $search): array => $search === null ? [] : $options)->getOptionLabelsUsing($resolve),
            ])->fillUsing(static fn (): array => ['single' => '0', 'multiple' => ['0', '00', '01', '1'], 'remote' => '00', 'remotes' => ['0', '00', '01', '1']]),
            $submissionOwners('excluded', ['omitted', 'kept']),
            $submissionOwners('excluded_reversed', ['kept', 'omitted']),
            Form::make('reject_rows')->schema([
                Repeater::make('teams')->defaultItems(0)->schema([
                    Repeater::make('members')->defaultItems(0)->schema([TextInput::make('email')]),
                ]),
            ])->submitUsing(static fn (): never => throw ValidationException::withMessages([
                'teams.0.members.1.email' => 'Already taken.',
                'teams.4.members.0.email' => 'Unknown team.',
            ])),
            Form::make('reload_failure')->fillUsing(static function () use (&$saved): array {
                return $saved ? throw new RuntimeException('Reload failed.') : [];
            })->submitUsing(static function () use (&$saved): void {
                $saved = true;
            }),
            Form::make('account'),
            Form::make('account.profile')->schema([
                TextInput::make('name')->default('Ada'),
            ]),
            Form::make('writer')->schema([
                TextInput::make('trigger')->afterStateUpdated(static fn (Context $context) => $context->set('mode', $context->get('trigger'))),
                TextInput::make('mode'),
                TextInput::make('marker'),
                Section::make('Tools')->schema(static function (Context $context): array {
                    $mode = $context->getString('mode');
                    $tool = new ConformanceNode('tool')->key('tool')->disabled($mode === 'disabled');

                    $method = match ($mode) {
                        'missing' => null,
                        'read' => Method::make(static fn (): string => 'read'),
                        default => Method::write(static function (Context $context) use ($mode): string {
                            $context->set('marker', $mode);

                            return $mode;
                        }),
                    };

                    return [$tool->methods($method === null ? [] : ['run' => $method])];
                }),
            ]),
        ]);
    }

    /** @param list<Form> $forms */
    protected static function primaryPage(array $forms): Page
    {
        $forms = array_column(array_map(static fn (Form $form): array => [$form->getKey(), $form], $forms), 1, 0);
        $submitted = [];
        $forms['form']->fillUsing(static function () use (&$submitted): array {
            return $submitted;
        })->submitUsing(static function (array $data) use (&$submitted): void {
            $submitted = $data;
        });
        $forms['edges'] = Form::make('edges')->schema([
            Repeater::make('bare')->defaultItems(0)->addActionLabel(''),
            Repeater::make('members')->defaultItems(0)->schema([TextInput::make('name')]),
            TextInput::make('trigger')->afterStateUpdated(static function (Context $context): void {
                $context->set('members', ['a', 'b']);
                $context->set('members.a.name', 'Ada');
            }),
            TextInput::make('watch')->afterStateUpdated(static fn (Context $context) => $context->set('seen', is_string($context->old()) ? 'text' : 'not text')),
            TextInput::make('seen'),
        ]);
        $forms['expressions'] = Form::make('expressions')->schema([
            Select::make('contact_by')->options(['email' => 'Email', 'phone' => 'Phone']),
            TextInput::make('contact')->label(Expression::when(Expression::state('contact_by')->is('phone'), then: 'Phone number', otherwise: 'Email address'))
                ->type(Expression::switch(Expression::state('contact_by'), otherwise: 'email', cases: [['phone', 'tel']]))
                ->required(Expression::state('contact_by')->isFilled()),
            TextInput::make('company'),
            Section::make('Company')->key('company_details')->visible(Expression::state('company')->isFilled())->schema([TextInput::make('vat')->required()]),
            TextInput::make('age'),
            TextInput::make('guardian')->hidden(Expression::state('age')->isGreaterThan(17))->required(),
            Repeater::make('rows')->defaultItems(0)->schema([
                TextInput::make('qty'), TextInput::make('note')->visible(Expression::state('qty')->isGreaterThan(0))->required(),
            ]),
            TextInput::make('lock'),
            Section::make('Locks')->key('locks')->disabled(Expression::state('lock')->is('yes'))->schema([TextInput::make('locked_name')->required()]),
            TextInput::make('probe'),
            Text::make(Expression::when(Expression::state('probe')->isIn(['a', 'b']), then: 'in', otherwise: 'out')),
            Text::make(Expression::when(Expression::state('probe')->is(1), then: 'one', otherwise: 'not one')),
            Text::make(Expression::when(Expression::any(Expression::state('probe')->isLessThan(-1.5), Expression::all(
                Expression::state('probe')->isFilled(),
                Expression::state('probe')->is(Expression::state('company')),
            )), then: 'yes', otherwise: 'no')),
            Text::make(Expression::when(Expression::state('rows')->isIn(['k1']), then: 'has k1', otherwise: 'no k1')),
            Text::make(Expression::when(Expression::state('probe')->isFilled(), then: 'filled', otherwise: 'blank')),
        ]);
        $forms['dynamic'] = static::recordingForm('dynamic', [
            Select::make('type')->options(['person' => 'Person', 'company' => 'Company'])->live(),
            Section::make('Details')->key('details')->schema([TextInput::make('duplicate'), TextInput::make('duplicate')])
                ->schema(static fn (Context $context): array => $context->getString('type') === 'company'
                    ? [TextInput::make('company_name')->required(), TextInput::make('vat')->default('GB')]
                    : [TextInput::make('first_name')->required()]),
        ]);
        $forms['submission'] = static::recordingForm('submission', [
            TextInput::make('password')->required()->submitted(false),
            TextInput::make('token')->hidden(Expression::value(true)->isTrue())->submittedWhenHidden(),
            TextInput::make('pin')->hidden()->submittedWhenHidden(),
            TextInput::make('plan')->disabled()->submittedWhenDisabled(),
            TextInput::make('email')->submitUsing(static fn (mixed $state): mixed => is_string($state) ? strtolower($state) : $state),
        ])->fillUsing(static fn (): array => ['plan' => 'free', 'pin' => '1234']);
        $forms['converted'] = Form::make('converted')->fillUsing(static fn (): array => [
            'count' => 3, 'ids' => [1, 2], 'members' => [['name' => 'Ada'], ['name' => 'Grace']],
        ])->schema([
            Select::make('count')->options(['3' => 'Three']), Select::make('ids')->multiple()->options(['1' => 'One', '2' => 'Two']),
            Repeater::make('members')->defaultItems(0)->schema([TextInput::make('name')]),
        ]);
        $forms['strict'] = Form::make('strict')->schema([TextInput::make('name'), TextInput::make('secret')->hidden()])
            ->submitUsing(static function (array $data): void {
                // An application explicitly constructs its typed input from the submitted data.
                new ConformanceStrictData(...$data);
            });

        foreach ([
            'guarded_fixed' => static fn (TextInput $field): Component => $field->hidden(),
            'guarded_closure' => static fn (TextInput $field): Component => $field->hidden(static fn (): bool => true),
            'guarded_section' => static fn (TextInput $field): Component => Section::make('Approval')->hidden()->schema([$field]),
            'guarded_expression' => static fn (TextInput $field): Component => $field->hidden(Expression::value(true)->isTrue()),
        ] as $key => $place) {
            $forms[$key] = static::recordingForm($key, [
                $place(TextInput::make('approved')->submittedWhenHidden()),
                TextInput::make('payout')->disabled(Expression::state('approved')->isBlank())->submittedWhenDisabled(),
            ])->fillUsing(static fn (): array => ['approved' => '', 'payout' => 'safe']);
        }
        $forms['plans'] = Form::make('plans')->schema([
            TextInput::make('plan'),
            Repeater::make('seats')->defaultItems(0)->maxItemsForProcessing(static fn (Context $context): int => $context->getString('plan') === 'pro' ? 10 : 2)->schema([TextInput::make('email')]),
        ]);
        $forms['concealed'] = static::recordingForm('concealed', [
            TextInput::make('name')->afterStateUpdated(static function (Context $context): void {
                foreach (['fixed', 'closure', 'inner', 'shown', 'locked'] as $name) {
                    $context->set($name, 'hooked');
                }
            }),
            TextInput::make('fixed')->hidden(), TextInput::make('closure')->hidden(static fn (): bool => true),
            Section::make('Hidden')->hidden()->schema([TextInput::make('inner')]),
            TextInput::make('shown')->hidden(Expression::value(true)->isTrue()), TextInput::make('locked')->disabled(),
        ])->fillUsing(static fn (): array => ['fixed' => 'f', 'closure' => 'c', 'inner' => 'i', 'shown' => 's', 'locked' => 'l']);
        $forms['crowded'] = Form::make('crowded')->maxItemsForProcessing(3)->schema([Repeater::make('members')->defaultItems(0)->cloneable()->schema([TextInput::make('name')])]);
        $runs = 0;
        $forms['busy'] = Form::make('busy')->schema([
            Repeater::make('entries')->defaultItems(0)->maxItemsForProcessing(200)->schema([TextInput::make('text')->afterStateUpdated(static function () use (&$runs): void {
                $runs++;
            })]),
            Text::make(static function () use (&$runs): string {
                return $runs . ' hooks ran';
            })->key('runs'),
        ]);
        $forms['secrets'] = static::recordingForm('secrets', [
            TextInput::make('secret')->hidden(), TextInput::make('code')->required()->hidden(Expression::state('secret')->isFilled()),
        ])->fillUsing(static fn (): array => ['secret' => 'x']);
        $received = 'Nothing received';
        $forms['addresses'] = Form::make('addresses')->fillUsing(static fn (): array => [
            'address' => ['city' => 'York', 'lines' => [['line' => '1 Main St']]],
            'members' => [['name' => 'Ada', 'meta' => ['role' => 'admin']]],
        ])->submitUsing(static function (array $data) use (&$received): void {
            $received = json_encode($data, JSON_THROW_ON_ERROR);
        })->schema([
            Section::make('Address')->statePath('address')->schema([TextInput::make('city'), Repeater::make('lines')->defaultItems(0)->schema([TextInput::make('line')])]),
            Repeater::make('members')->defaultItems(0)->schema([TextInput::make('name'), Section::make('Meta')->statePath('meta')->schema([TextInput::make('role')->required()])]),
            Text::make(static function () use (&$received): string {
                return $received;
            })->key('received'),
        ]);

        return Page::make('conformance')->title('Conformance')->content([
            Text::make('Fill in the form.'),
            ...array_map(static fn (string $key): Form => $forms[$key], [
                'form', 'edges', 'expressions', 'partial', 'dynamic', 'nested', 'submission', 'limits', 'custom', 'rejecting', 'converted', 'strict', 'quiet',
                'guarded_fixed', 'guarded_closure', 'guarded_section', 'guarded_expression', 'plans', 'amounts', 'concealed', 'crowded', 'busy', 'secrets', 'teams', 'addresses', 'lifecycle',
            ]),
        ]);
    }

    protected static function selectLabelsPage(): Page
    {
        $label = new HtmlString('<strong>Ada &amp; Eve</strong><br>Owner');

        return Page::make('select-labels')->content([Form::make('form')->schema([
            Select::make('local')->default('7')->options(['7' => $label, '8' => '<b>Literal</b>'])
                ->disableOptionWhen(static fn (string $label): bool => $label === 'Ada & Eve Owner'),
            Select::make('remote')->multiple()->default(['7', '9'])
                ->searchable()->options(static fn (?string $search): array => $search === null ? [] : [SelectOption::make('7', $label)])
                ->getOptionLabelsUsing(static fn (array $values): array => Arr::only(['7' => $label], $values)),
        ])->submitUsing(static fn (): null => null)]);
    }

    protected static function selectActionsPage(): Page
    {
        $people = ['0' => 'Ada', '1' => 'Grace', '2' => 'Alan', '3' => 'Lin'];
        $form = [TextInput::make('name')->required()];

        return Page::make('select-actions')->content([Form::make('form')->schema([
            Select::make('owner')
                ->disabled(Expression::state('title')->is('locked'))
                ->searchable()->options(static fn (?string $search): array => $search === null ? [] : $people)
                ->getOptionLabelsUsing(static function (array $values) use (&$people): array {
                    return Arr::only($people, $values);
                })
                ->disableOptionWhen(static fn (string $value): bool => $value === '2')
                ->manageOptionForm($form)
                ->editOptionAction(static fn (Action $action, string $value): Action => $action->authorize($value !== '3'))
                ->fillEditOptionActionFormUsing(static fn (string $value): array => ['name' => $people[$value]])
                ->createOptionUsing(static function (array $data) use (&$people): int {
                    $people[4] = $data['name'];

                    return 4;
                })
                ->updateOptionUsing(static function (string $value, array $data) use (&$people): void {
                    $people[$value] = $data['name'];
                }),
            Select::make('members')->multiple()->options($people)->maxItems(2)
                ->manageOptionForm($form)->createOptionUsing(static fn (): string => '1'),
            TextInput::make('title'),
        ]), Form::make('locked')->disabled()->schema([
            Select::make('owner')->default('0')->options($people)->editOptionForm($form),
        ])]);
    }

    protected static function checkboxesPage(): Page
    {
        $strict = Expression::state('strict')->isTrue();

        return Page::make('checkboxes')->content([static::recordingForm('checkboxes', [
            Checkbox::make('terms')->in(['1'])->same('locked')->accepted()->showAllValidationMessages()
                ->validationMessages(['accepted' => 'Accept the :attribute to continue.']),
            Checkbox::make('newsletter')->accepted()->accepted(false),
            Checkbox::make('minor')->declined()->declined(static fn (Get $get): bool => $get('strict') === true)
                ->showAllValidationMessages(),
            Checkbox::make('confirmed')->required()->showAllValidationMessages(),
            Checkbox::make('stacked')->inline($strict)->inline(false),
            Checkbox::make('strict'),
            Checkbox::make('consent')->accepted()->same('strict')->accepted($strict)->inline($strict),
            Checkbox::make('locked')->default(Expression::value(true)->isTrue())->disabled()
                ->inlineLabel(static fn (): bool => true)
                ->inline(static fn (): never => throw new LogicException('An inline label overrides the checkbox layout.')),
            Repeater::make('members')->defaultItems(0)->schema([
                Checkbox::make('lead')->fixIndistinctState(false)->declined(Expression::state('active')->is(false))->fixIndistinctState()
                    ->afterStateUpdated(static function (Context $context): void {
                        $context->set('/strict', $context->get('/members.a.lead') === false);
                    }),
                Checkbox::make('active')->fixIndistinctState()->fixIndistinctState(false),
            ]),
        ], ['terms' => 'true', 'newsletter' => 1, 'minor' => '0', 'confirmed' => null, 'stacked' => '1', 'strict' => 'false'])]);
    }

    protected static function togglesPage(): Page
    {
        return Page::make('toggles')->content([static::recordingForm('toggles', [
            Toggle::make('admin'),
            Toggle::make('alerts')->onIcon('heroicon-m-bell')->offIcon('heroicon-m-bell-slash')
                ->onColor('success')->offColor('danger')->inline(false),
            Toggle::make('beta')->onIcon(static fn (): string => 'heroicon-m-beaker')
                ->onColor(Expression::when(Expression::state('admin')->isTrue(), then: 'warning', otherwise: 'primary'))->offColor('gray'),
            Toggle::make('terms')->accepted(),
            Toggle::make('minor')->declined(),
            Toggle::make('owner')->inlineLabel(),
            Toggle::make('consent')->accepted(Expression::state('admin')->isTrue()),
            Toggle::make('confirmed')->required(),
            Toggle::make('locked')->default(true)->disabled(),
            Repeater::make('members')->defaultItems(0)->schema([
                Toggle::make('lead')->fixIndistinctState(),
            ]),
        ], ['admin' => '1', 'beta' => 0])]);
    }

    protected static function selectsPage(): Page
    {
        $portuguese = Expression::state('mode')->is('pt');

        return Page::make('selects')->content([Form::make('messages')->schema([
            TextInput::make('mode'),
            Select::make('plain')->options(['a' => 'A']),
            Select::make('worded')->selectablePlaceholder(false)
                ->native(false)->loadingPlaceholder('Loading statuses…')
                ->noOptionsMessage('No statuses yet.')
                ->noSearchResultsMessage('No matching statuses.')
                ->searchPrompt('Type a status.')
                ->searchingMessage('Looking for statuses…'),
            Select::make('computed')
                ->selectablePlaceholder(static fn (Context $context): bool => $context->getString('mode') !== 'pt')
                ->noOptionsMessage(static fn (Context $context): string => $context->getString('mode') === 'pt' ? 'Sem opções.' : 'No options.'),
            Select::make('following')->selectablePlaceholder($portuguese)
                ->noSearchResultsMessage(Expression::when($portuguese, then: 'Nenhuma opção.', otherwise: '')),
        ]), Form::make('tuning')->fillUsing(static fn (): array => ['initial' => '7', 'limited' => 'b'])->schema([
            Select::make('initial')
                ->optionsLimit(Expression::when(Expression::state('limited')->is('b'), then: 5, otherwise: 2))
                ->searchDebounce(static function (Context $context): int {
                    $context->set('limited', 'debounce');

                    return 500;
                })
                ->searchable()
                ->options(static function (Context $context, ?string $search): array {
                    $context->set('limited', 'options');

                    return $search === null ? ['1' => 'Ada', '2' => 'Grace'] : ['3' => 'Match ' . $search];
                })
                ->selectablePlaceholder(static fn (Context $context): bool => $context->getString('limited') === 'b')
                ->getOptionLabelsUsing(static fn (array $values): array => array_map(static fn (string $value): SelectOption => SelectOption::make($value, 'User ' . $value), $values)),
            Select::make('limited')->searchable()->optionsLimit(1)->searchValues(Expression::state('initial')->is('7'))->options(['a' => 'Alpha', 'b' => 'Beta']),
            Select::make('projects')->multiple()->searchable()->optionsLimit(2)
                ->options(static function (?string $search, int $page, int $perPage): SelectOptionPage {
                    $search ??= 'Browse';
                    $projects = ['1' => $search, '2' => $search, '3' => $search . ' South'];

                    return SelectOptionPage::make(['Projects' => array_slice($projects, ($page - 1) * $perPage, $perPage, true)], hasMore: $page * $perPage < count($projects));
                })
                ->disableOptionWhen(static fn (string $value): bool => $value === '3')
                ->getOptionLabelsUsing(static fn (array $values): array => array_intersect_key(['1' => 'Oak', '2' => 'Oak', '3' => 'Oak South', '4' => 'Elm'], array_flip($values))),
        ])]);
    }

    protected static function selectGroupsPage(): Page
    {
        return Page::make('select-groups')->content([Form::make('groups')->submitUsing(static fn (): null => null)->schema([
            Select::make('nested')
                ->options(['top' => 'Top', 'In process' => ['draft' => 'Draft', 'review' => 'Review']])
                ->disableOptionWhen(static fn (string $value): bool => $value === 'review'),
            Select::make('grouped')->multiple()
                ->options([SelectOption::group('Reviewed', [SelectOption::make('published', 'Published'), SelectOption::make('rejected', 'Rejected')->disabled()])]),
            Select::make('remote')
                ->searchable()->options(static fn (?string $search): array => $search === null ? [] : [SelectOption::group('People', [SelectOption::make('1', 'Ada ' . $search)])])
                ->getOptionLabelsUsing(static fn (array $values): array => [SelectOption::group('People', [SelectOption::make('1', 'Ada')])]),
        ])]);
    }

    protected static function selectSiblingsPage(): Page
    {
        $options = ['1' => 'One', '2' => 'Two', '3' => 'Three'];

        return Page::make('select-siblings')->content([Form::make('siblings')->schema([
            Repeater::make('members')->schema([
                Select::make('role')->options($options)->fixIndistinctState(),
                Select::make('topics')->multiple()->options($options)->fixIndistinctState(),
            ]),
            Repeater::make('teams')->schema([
                Select::make('lead')->multiple()->options($options)->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                Select::make('team')->options($options)->fixIndistinctState(static fn (): bool => false),
            ]),
        ])]);
    }

    protected static function selectCountsPage(): Page
    {
        $options = [SelectOption::make('a', 'A'), SelectOption::make('b', 'B'), SelectOption::make('c', 'C'), SelectOption::make('d', 'D'), SelectOption::make('x', 'X')->disabled()];
        $strict = Expression::state('mode')->is('strict');

        return Page::make('select-counts')->content([Form::make('counts')->schema([
            TextInput::make('mode'),
            Select::make('tags')->multiple()->options($options)->minItems(1)->maxItems(3),
            Select::make('worded')->multiple()->searchable()->options($options)
                ->minItems(2)
                ->maxItems(2)
                ->maxItemsMessage('Only :count fit.')
                ->validationMessages(['min' => 'Pick at least :min.', 'max' => 'Pick at most :max.']),
            Select::make('following')->multiple()->options($options)
                ->minItems(static fn (Context $context): ?int => $context->getString('mode') === 'strict' ? 1 : null)
                ->maxItems(Expression::when($strict, then: 1, otherwise: 3))
                ->maxItemsMessage(Expression::when($strict, then: 'Strict mode allows one.', otherwise: '')),
            Select::make('single')->options($options)->minItems(2),
            Select::make('remote')->multiple()
                ->maxItems(200)
                ->validationMessages(['max' => 'Remote allows :max.'])
                ->searchable()->options(static fn (?string $search): array => [])
                ->getOptionLabelsUsing(static fn (array $values): array => array_combine($values, $values)),
        ])]);
    }

    protected static function repeaterCountsPage(): Page
    {
        $item = static fn (): array => [TextInput::make('name')];

        return Page::make('repeater-counts')->content([Form::make('counts')->schema([
            TextInput::make('mode'),
            Repeater::make('members')->defaultItems(0)->cloneable()->minItems(1)->maxItems(3)->schema($item()),
            Repeater::make('worded')->defaultItems(0)->minItems(2)->maxItems(2)
                ->validationMessages(['min' => 'Add at least :min.', 'max' => 'Keep at most :max.'])
                ->schema($item()),
            Repeater::make('following')->defaultItems(0)
                ->minItems(static fn (Context $context): ?int => $context->getString('mode') === 'strict' ? 1 : null)
                ->maxItems(Expression::when(Expression::state('mode')->is('strict'), then: 1, otherwise: 3))
                ->schema($item()),
            Repeater::make('needed')->defaultItems(0)->required()->minItems(2)->schema($item()),
            Repeater::make('locked')->defaultItems(0)->disabled()->minItems(2)->schema($item()),
            Repeater::make('concealed')->defaultItems(0)->hidden()->minItems(2)->schema($item()),
            Repeater::make('teams')->defaultItems(0)->schema([
                Repeater::make('members')->defaultItems(0)->minItems(1)->schema($item()),
            ]),
            Repeater::make('capped')->defaultItems(0)->maxItems(1)->maxItemsForProcessing(2)->schema($item()),
        ])]);
    }

    protected static function typedRadiosPage(): Page
    {
        return Page::make('typed-radios')->content([static::recordingForm('choices', [
            Radio::make('status')->options(OrderStatus::class),
            Radio::make('priority')->options(static fn (): array => [SelectOption::make(0, 'Normal'), SelectOption::make(1, 'High')->disabled()]),
            Radio::make('public')->options([SelectOption::make(false, 'Private'), SelectOption::make(true, 'Public')]),
            Radio::make('notify')->boolean(),
            Radio::make('stage')->options([SelectOption::make(2, 'Archived')->disabled()])->disabled()->submittedWhenDisabled(),
        ], ['status' => OrderStatus::Shipped, 'priority' => 0, 'public' => false, 'notify' => false, 'stage' => 2])]);
    }

    protected static function checkboxListPage(): Page
    {
        return Page::make('checkbox-list')->content([static::recordingForm('choices', [
            CheckboxList::make('technologies')
                ->options(['tailwind' => 'Tailwind CSS', 'alpine' => 'Alpine.js', 'laravel' => 'Laravel', 'livewire' => 'Livewire'])
                ->descriptions(['tailwind' => 'A utility-first CSS framework.'])
                ->disableOptionWhen(static fn (string $value): bool => $value === 'livewire')
                ->columns(['md' => 2])
                ->gridDirection(GridDirection::Row)
                ->searchable()
                ->searchPrompt('Search technologies')
                ->bulkToggleable()
                ->minItems(1)
                ->maxItems(2),
            CheckboxList::make('statuses')->options(OrderStatus::class)->bulkToggleable()
                ->selectAllAction(static fn (Action $action): Action => $action->label('Select every status')),
            CheckboxList::make('priorities')->options([SelectOption::make(1, 'Low'), SelectOption::make(2, 'High')]),
            CheckboxList::make('plain')->options(['a' => 'A', 'b' => 'B'])->required(),
        ], ['technologies' => ['tailwind'], 'statuses' => [OrderStatus::Shipped], 'priorities' => [2], 'plain' => null])]);
    }

    /** Seeded by `seedMemberRoles()`. */
    protected static function memberRolesPage(): Page
    {
        $department = static fn (): Select => Select::make('department')->options(['support' => 'Support', 'sales' => 'Sales'])->live();
        $roles = static fn (): CheckboxList => CheckboxList::make('roles')
            ->relationship(titleAttribute: 'name', modifyQueryUsing: static fn (EloquentBuilder $query, Context $context): EloquentBuilder => $query
                ->where('active', true)
                ->when($context->get('department'), static fn (EloquentBuilder $query, string $department): EloquentBuilder => $query->where('department', $department))
                ->orderBy('id'))
            ->authorizeOptionUsing(static fn (ConformanceRole $record): bool => (bool) $record->allowed)
            ->getOptionDescriptionFromRecordUsing(static fn (ConformanceRole $record): ?string => $record->description)
            ->pivotData(['source' => 'form']);
        $links = static fn (): Text => Text::make(static fn (): string => DB::table('conformance_member_role')->orderBy('member_id')->orderBy('role_id')->get()
            ->map(static fn (object $link): string => "{$link->member_id}/{$link->role_id}: {$link->source}")->implode(', ') ?: 'No links')->key('links');
        $persistence = static fn (): ModelPersistence => ModelPersistence::make()->authorizeUsing(static fn (): bool => true);

        return Page::make('member-roles')->content([
            Form::make('create')->subject(ConformanceMember::class)->persistence($persistence())->schema([TextInput::make('name'), $department(), $roles(), $links()]),
            Form::make('edit')->subject(static fn (): ConformanceMember => ConformanceMember::findOrFail(1))->persistence($persistence())->schema([TextInput::make('name'), $department(), $roles(), $links()]),
            static::recordingForm('preview', [$department(), $roles()], ['department' => 'support'])->subject(static fn (): ConformanceMember => ConformanceMember::findOrFail(1)),
        ]);
    }

    /** Seeded by `seedMemberRoles()` and `seedMemberRoleFilters()`. */
    protected static function memberRoleFiltersPage(): Page
    {
        return Page::make('member-role-filters')->content([
            Table::make()->key('members')->query(ConformanceMember::query())
                ->columns([TextColumn::make('name')])
                ->filters([
                    SelectFilter::make('roles')
                        ->relationship('roles', 'name', modifyQueryUsing: static fn (EloquentBuilder $query): EloquentBuilder => $query->where('active', true)->where('department', 'support')->orderBy('id'), hasEmptyOption: true)
                        ->authorizeOptionUsing(static fn (ConformanceRole $record): bool => (bool) $record->allowed)
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->optionsLimit(2)
                        ->native(false),
                ]),
        ]);
    }

    /** Member 2, `Second`, linked to role 2, and member 3, `Third`, without roles. */
    public static function seedMemberRoleFilters(): void
    {
        DB::table('conformance_members')->insert([['id' => 2, 'name' => 'Second', 'department' => 'support'], ['id' => 3, 'name' => 'Third', 'department' => 'support']]);
        DB::table('conformance_member_role')->insert(['member_id' => 2, 'role_id' => 2, 'source' => 'import']);
    }

    /** Roles 1 to 5 of `relationship-checkbox-list.json` in support, 98 authorized active roles in sales, and member 1 in support with the support roles 1, 4 and 5. */
    public static function seedMemberRoles(): void
    {
        DB::statement('CREATE TABLE conformance_members (id INTEGER PRIMARY KEY, name TEXT, department TEXT)');
        DB::statement('CREATE TABLE conformance_roles (id INTEGER PRIMARY KEY, name TEXT, description TEXT, department TEXT, allowed BOOLEAN, active BOOLEAN)');
        DB::statement('CREATE TABLE conformance_member_role (member_id INTEGER, role_id INTEGER, source TEXT, PRIMARY KEY (member_id, role_id))');
        $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/relationship-checkbox-list.json'), true, flags: JSON_THROW_ON_ERROR);
        DB::table('conformance_roles')->insert(array_map(static fn (array $role): array => [...$role, 'department' => 'support'], $case['roles']));
        DB::table('conformance_roles')->insert(array_map(static fn (int $id): array => ['id' => $id, 'name' => "Role {$id}", 'department' => 'sales', 'allowed' => true, 'active' => true], range(6, 103)));
        DB::table('conformance_members')->insert(['id' => 1, 'name' => 'Original', 'department' => 'support']);
        DB::table('conformance_member_role')->insert(array_map(static fn (int $role): array => ['member_id' => 1, 'role_id' => $role, 'source' => 'import'], [1, 4, 5]));
    }

    protected static function colorPickerPage(): Page
    {
        return Page::make('color-picker')->content([static::recordingForm('colors', [
            ColorPicker::make('brand')
                ->presetColors(['#ef4444' => 'Red', '#3b82f6' => 'Blue', '#111827'])
                ->eyeDropper()
                ->copyable(copyMessage: 'Copied!')
                ->regex('/^#([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$/')
                ->required(),
            ColorPicker::make('accent')->hsl()->placeholder('hsl(210, 80%, 50%)'),
            ColorPicker::make('overlay')
                ->rgba()
                ->regex('/^rgba\\((\\d{1,3}),\\s*(\\d{1,3}),\\s*(\\d{1,3}),\\s*(\\d*(?:\\.\\d+)?)\\)$/'),
            ColorPicker::make('border')->rgb()->readOnly(),
            Repeater::make('palette')->simple(ColorPicker::make('color')->hexColor()),
        ], ['brand' => '#3b82f6', 'accent' => null, 'overlay' => 'rgba(0, 0, 0, 0.5)', 'border' => 'rgb(229, 231, 235)', 'palette' => ['#ffffff']])]);
    }

    protected static function toggleButtonsPage(): Page
    {
        return Page::make('toggle-buttons')->content([static::recordingForm('choices', [
            ToggleButtons::make('shipping')
                ->options(ShippingStatus::class)
                ->colors(['pending' => 'warning'])
                ->tooltips(['sent' => 'Already with the carrier.'])
                ->disableOptionWhen(static fn (string $value): bool => $value === 'sent')
                ->required(),
            ToggleButtons::make('liked')->boolean()->grouped(),
            ToggleButtons::make('priority')
                ->options([SelectOption::make(0, 'Normal'), SelectOption::make(1, 'High')])
                ->icons([0 => 'heroicon-o-minus', 1 => 'heroicon-o-arrow-up'])
                ->hiddenButtonLabels()
                ->inline()
                ->size(Size::Small),
            ToggleButtons::make('technologies')
                ->multiple()
                ->options(['tailwind' => 'Tailwind CSS', 'alpine' => 'Alpine.js', 'laravel' => 'Laravel'])
                ->columns(['md' => 2])
                ->gridDirection(GridDirection::Row)
                ->fullWidth()
                ->required(),
        ], ['shipping' => ShippingStatus::Shipped, 'liked' => false, 'priority' => 0, 'technologies' => ['laravel']])]);
    }

    protected static function typedChoicesPage(): Page
    {
        return Page::make('typed-choices')->content([static::recordingForm('choices', [
            Select::make('status')->options(OrderStatus::class),
            Select::make('priority')->options([SelectOption::make(1, 'Low'), SelectOption::make(2, 'High')]),
            Select::make('public')->boolean('Public', 'Private'),
            Select::make('statuses')->multiple()->options([OrderStatus::Pending, OrderStatus::Shipped]),
            Select::make('stage')->options([SelectOption::make(1, 'Archived')->disabled(), SelectOption::make(2, 'Active')])->disabled()->submittedWhenDisabled(),
            Select::make('owner')
                ->searchable()->options(static fn (?string $search): array => [])
                ->getOptionLabelsUsing(static fn (): array => [SelectOption::make(7, 'Ada')]),
        ], ['status' => OrderStatus::Shipped, 'priority' => 2, 'public' => false, 'statuses' => [OrderStatus::Pending], 'stage' => 1, 'owner' => 7])]);
    }

    protected static function optionPredicatesPage(): Page
    {
        $options = [SelectOption::make('a', 'Alpha'), SelectOption::make('b', 'Beta'), SelectOption::make('x', 'Explicit')->disabled()];
        $disable = static function (Context $context, string $value, string $label): bool {
            if (in_array($value, ['x', 'extra'], true) || $context->getString('mode') === 'predicate-error') {
                throw new RuntimeException('Predicate failed.');
            }
            $disabled = $context->getString('mode') === 'block' && $value === 'b' && $label === 'Beta';
            $context->set('mode', 'mutated');

            return $disabled;
        };
        $source = static function (Context $context) use ($options): array {
            $context->set('mode', 'mutated');

            return $options;
        };
        $remote = static fn (string $name): Select => Select::make($name)
            ->searchable()->options(static fn (Context $context, ?string $search): array => $search === null ? [] : $source($context))
            ->getOptionLabelsUsing(static function (Context $context) use ($options): array {
                $mode = $context->getString('mode');
                $context->set('mode', 'mutated');

                return match ($mode) {
                    'error' => throw new RuntimeException('Resolver failed.'),
                    'conflict' => [SelectOption::make('a', 'Alpha'), SelectOption::make('a', 'Alpha')->disabled()],
                    'conflict-label' => [SelectOption::make('a', 'Alpha'), SelectOption::make('a', 'Changed')],
                    'explicit' => [SelectOption::make('b', 'Beta')->disabled()],
                    'identities' => ['0' => 'Zero', '00' => 'Leading zero', '1' => 'One', '01' => 'Leading one'],
                    'aliases' => ['0' => 'Zero', '1' => 'One'],
                    default => [$options[2], $options[1], $options[0], $options[0], SelectOption::make('extra', 'Unrequested')],
                };
            })->disableOptionWhen($disable);

        return Page::make('option-predicates')->content([static::recordingForm('choices', [
            TextInput::make('mode')->live(),
            Select::make('fixed')->options($options)
                ->disableOptionWhen(static fn (): never => throw new RuntimeException('Replaced predicate ran.'))->disableOptionWhen($disable),
            Select::make('callback')->multiple()->options($source)->disableOptionWhen($disable),
            Select::make('expression')->options(Expression::when(Expression::state('mode')->is('empty'), then: [], otherwise: $options))->disableOptionWhen($disable),
            $remote('remote'),
            $remote('remotes')->multiple(),
            Repeater::make('rows')->defaultItems(0)->schema([
                TextInput::make('mode')->live(),
                Select::make('local')->options($options)->disableOptionWhen($disable),
                $remote('remote'),
            ]),
        ])]);
    }

    protected static function sectionsPage(): Page
    {
        return Page::make('sections')->content([
            Section::make('Default'),
            Section::make()->description('Description only'),
            Section::make('Billing')->headingLevel(HeadingLevel::H3)->aside(true),
            Section::make('Reset')
                ->headingLevel(static fn (): never => throw new RuntimeException('replaced heading level ran'))
                ->headingLevel(HeadingLevel::H2)
                ->aside(static fn (): never => throw new RuntimeException('replaced aside ran'))->aside(false),
            Section::make('Styled')->label('Account')->icon(Heroicon::CreditCard)->iconColor('primary')->iconSize(IconSize::Medium)
                ->aside()->contentBefore()->compact()->secondary()->divided()->contained(false),
            Section::make('Unstyled')
                ->label(static fn (): never => throw new RuntimeException('replaced label ran'))->label('')
                ->icon(static fn (): never => throw new RuntimeException('replaced icon ran'))->icon('')
                ->iconColor(static fn (): never => throw new RuntimeException('replaced icon color ran'))->iconColor(null)
                ->iconSize(static fn (): never => throw new RuntimeException('replaced icon size ran'))->iconSize(null)
                ->contentBefore(static fn (): never => throw new RuntimeException('replaced content before ran'))->contentBefore(false)
                ->compact(static fn (): never => throw new RuntimeException('replaced compact ran'))->compact(false)
                ->secondary(static fn (): never => throw new RuntimeException('replaced secondary ran'))->secondary(false)
                ->divided(static fn (): never => throw new RuntimeException('replaced divided ran'))->divided(false)
                ->contained(static fn (): never => throw new RuntimeException('replaced contained ran'))->contained(),
            Section::make('Blank')->icon(static fn (): string => ''),
            Section::make('Server')->icon(static fn (): string => 'heroicon-credit-card')->iconColor(static fn (): Color => Color::Indigo)->iconSize(static fn (): IconSize => IconSize::Small)
                ->compact(static fn (): bool => true)->contained(static fn (): bool => false),
            Section::make('Positions')->key('positions')->label('Owner')
                ->afterHeader(Text::make('After header'))->footer(static fn (): string => 'Footer')
                ->beforeLabel('Before label')->afterLabel(static fn (): Text => Text::make('After label'))
                ->aboveContent(['Above content'])->belowContent('Below content'),
            Form::make('presentation')->schema([
                TextInput::make('layout')->default('card')->live(),
                Section::make('Billing')->key('expression')
                    ->heading(Expression::when(Expression::state('layout')->is('headerless'), then: '', otherwise: 'Billing'))
                    ->headingLevel(Expression::when(Expression::state('layout')->is('aside'), then: HeadingLevel::H4, otherwise: HeadingLevel::H3))
                    ->aside(Expression::state('layout')->is('aside'))
                    ->schema([TextInput::make('name')->default('Ada')]),
                Section::make('Notes')->key('callback')
                    ->headingLevel(static fn (Context $context): HeadingLevel => $context->getString('layout') === 'aside' ? HeadingLevel::H5 : HeadingLevel::H2)
                    ->aside(static fn (Context $context): bool => $context->getString('layout') === 'aside'),
            ]),
        ]);
    }

    protected static function calloutsPage(): Page
    {
        return Page::make('callouts')->content([
            Callout::make('Read this first'),
            Callout::make()->description('Save your work.')->warning()->color(null),
            Callout::make('Removed')->headingLevel(HeadingLevel::H3)->danger()->status('')
                ->footer('Old')->footer(null)->controls('Old')->controls(null),
            Callout::make('Storage almost full')->key('storage')->controls('2 GB left')
                ->actions([ActionGroup::make('plans')->actions([Action::make('upgrade')->url('/plans')])]),
            Callout::make('Need help?')->key('support')->headingLevel(static fn (): HeadingLevel => HeadingLevel::H2)
                ->footer('Contact support')->actions([Action::make('ignored')]),
            Callout::make('Trial ending')->key('trial')->info()
                ->actions([Action::make('upgrade')->action(static fn (): string => 'Upgraded')])
                ->footerActions([static fn (): Action => Action::make('compare')->button()->url('/plans')])
                ->footerActionsAlignment(Expression::when(Expression::all(), then: Alignment::Right, otherwise: Alignment::Center))
                ->controlActions([Action::make('dismiss')->action(static fn (): string => 'Dismissed')])
                ->controlActions([Action::make('delete')->authorize(false)->action(static fn (): string => 'Deleted')]),
            Callout::make('Old')->key('backup')->danger()->success()
                ->heading(new HtmlString('Backup <strong>complete</strong>'))
                ->description(static fn (): HtmlString => new HtmlString('Saved <em>today</em>.'))
                ->icon(Heroicon::Clock)->iconColor(Color::Indigo)->iconSize(IconSize::Small)->color(Color::Primary)
                ->actions([Action::make('old')])
                ->footer(static fn (): Schema => Schema::between([new ConformanceNode('help'), Action::make('view')->url('/backups')]))
                ->controls(new ConformanceNode('details')),
            Form::make('profile')->schema([
                TextInput::make('name')->default('Ada'),
                Callout::make(static fn (Get $get): string => 'Name: ' . $get('name'))
                    ->status(Expression::when(Expression::state('name')->isFilled(), then: 'success', otherwise: 'danger'))
                    ->extraAttributes(['role' => 'status']),
            ]),
        ]);
    }

    protected static function emptyStatesPage(): Page
    {
        return Page::make('empty-states')->content([
            EmptyState::make('No results')->footer('Old')->footer(null),
            EmptyState::make('Members')->key('members')
                ->heading(new HtmlString('No <strong>members</strong> yet'))->headingLevel(HeadingLevel::H3)
                ->description(static fn (): HtmlString => new HtmlString('Invite a <em>teammate</em>.'))
                ->icon(Heroicon::OutlinedUsers)->iconColor(Color::Indigo)->iconSize(IconSize::Medium)
                ->compact()->contained(false)
                ->footer(static fn (): array => [
                    new ConformanceNode('help'),
                    Action::make('invite')->action(static fn (): string => 'Invited'),
                    Action::make('import')->authorize(false)->action(static fn (): string => 'Imported'),
                ]),
            Form::make('search')->schema([
                TextInput::make('query')->default('Ada'),
                EmptyState::make(Expression::when(Expression::state('query')->isFilled(), then: 'No matches', otherwise: 'No users'))
                    ->description(static fn (Get $get): string => 'Search: ' . $get('query'))
                    ->compact(Expression::state('query')->isFilled()),
            ]),
        ]);
    }

    protected static function iconsPage(): Page
    {
        $filled = Expression::state('name')->isFilled();

        return Page::make('icons')->content([
            Icon::make(Heroicon::Clock),
            Icon::make('old')->icon('modal.close-button')->color('brand')->size(IconSize::TwoExtraLarge)
                ->extraAttributes(['aria-label' => 'Dismissed']),
            static::recordingForm('profile', [
                TextInput::make('name')->default('Ada'),
                Icon::make(Expression::when($filled, then: Heroicon::CheckCircle, otherwise: Heroicon::Clock))->key('status')
                    ->color(Expression::when($filled, then: Color::Success, otherwise: Color::Warning))
                    ->size(Expression::when($filled, then: IconSize::Large, otherwise: IconSize::ExtraSmall))
                    ->tooltip(Expression::when($filled, then: 'Complete', otherwise: 'Missing name')),
                Icon::make(static fn (Get $get): string => $get('name') === 'Ada' ? 'brand-mark' : '')
                    ->tooltip(static fn (Get $get): string => 'Member: ' . $get('name')),
            ]),
        ]);
    }

    protected static function schemaImagesPage(): Page
    {
        return Page::make('schema-images')->content([
            Image::make('/images/banner.png', 'Team at the launch')->key('banner'),
            Image::make('/images/texture.png', '')->key('decoration')->imageSize(48)->circular()->alignCenter(),
            Form::make('images')->schema([
                TextInput::make('title')->default('North')->live(),
                Image::make(
                    static fn (Context $context): string => '/images/' . $context->getString('title') . '.png',
                    static fn (Context $context): string => $context->getString('title') . ' office',
                )->key('dynamic')->imageWidth(240)->imageHeight('auto')->alignEnd()
                    ->tooltip(static fn (Context $context): string => $context->getString('title') . ' details')
                    ->extraAttributes(['data-image' => 'office']),
            ]),
        ]);
    }

    protected static function textPresentationPage(): Page
    {
        return Page::make('text-presentation')->content([
            Text::make('28o.-AK%D')->fontFamily(FontFamily::Mono)->tooltip('Your secret recovery code')
                ->copyable()->copyMessage('Code copied'),
            Text::make('Warning')->color('warning')->badge()
                ->icon(Heroicon::ExclamationTriangle)->iconPosition(IconPosition::After)->iconSize(IconSize::Medium),
            Text::make('Plain')->tooltip(static fn (): string => 'Draft')->copyable(static fn (): bool => false),
            UnorderedList::make(['Tables', Text::make('Schemas')->fontFamily('mono')]),
            Text::make(new HtmlString('<strong>A<em>da</em></strong>&nbsp;&amp; Lin<br>Owner<ul></ul>&#x2713;')),
            Text::make('Old')->content(static fn (): HtmlString => new HtmlString('<p>Read <a href="/help">help</a></p><p>2 &lt; 3</p><script>ignored</script>'))->copyable(),
            Text::make(new HtmlString('<b>Old</b>'))->content('<b>Plain</b> &amp; text'),
        ]);
    }

    protected static function unorderedListPage(): Page
    {
        return Page::make('unordered-list')->content([
            UnorderedList::make(),
            UnorderedList::make(static fn (): array => ['Terms'])->size('md')->columns(2),
            static::recordingForm('plan', [
                UnorderedList::make()
                    ->size(static fn (Context $context): string => $context->getString('tier') === 'plus' ? 'lg' : 'xs')
                    ->schema([TextInput::make('tier')->default('basic')->required()->live()]),
                UnorderedList::make()->key('benefits')
                    ->size(Expression::when(Expression::state('tier')->is('plus'), then: 'xl', otherwise: 'sm'))
                    ->schema(static function (Context $context): array {
                        $reports = Text::make('Reports <CSV>')->key('reports')->size('lg')->hidden(Expression::state('tier')->is('trial'));
                        $access = new ConformanceNode('wrap')->key('access')->schema([
                            Text::make(static fn (Context $context): string => 'Access: ' . $context->getString('tier'))->key('label'),
                        ]);

                        return match ($context->getString('tier')) {
                            'none' => [],
                            'plus' => [$access, $reports],
                            default => [$reports, $access],
                        };
                    }),
            ]),
        ]);
    }

    protected static function sectionCollapsePage(): Page
    {
        return Page::make('section-collapse')->content([static::recordingForm('collapse', [
            TextInput::make('mode')->default('closed')->live(),
            Section::make('Fixed')->key('fixed')->collapsible(true)->collapsed(true)->persistCollapsed()
                ->afterHeader([TextInput::make('note')->default('Header')->required()])
                ->schema([TextInput::make('name')->default('Ada')->fillUsing(static fn (string $state): string => 'Filled ' . $state)->required()])
                ->footer([TextInput::make('note')->default('Footer')->required()]),
            Section::make('Initial only')->collapsed(true)->collapsible(false),
            Section::make('Toggle only')->collapsible(true)->collapsed(false),
            Section::make('Reset')
                ->collapsible(static fn (): never => throw new RuntimeException('replaced collapsible ran'))->collapsible(false)
                ->collapsed(static fn (): never => throw new RuntimeException('replaced collapsed ran'))->collapsed(false)
                ->persistCollapsed(static fn (): never => throw new RuntimeException('replaced persistence ran'))->persistCollapsed(false),
            Section::make('Implied')->collapsed(),
            Section::make('Expression')->key('expression')
                ->collapsible(Expression::state('mode')->is('closed'))
                ->collapsed(Expression::state('mode')->is('closed'))
                ->persistCollapsed(Expression::state('mode')->is('closed')),
            Section::make('Callback')->key('callback')
                ->collapsible(static fn (Context $context): bool => $context->getString('mode') === 'closed')
                ->collapsed(static fn (Context $context): bool => $context->getString('mode') === 'closed')
                ->persistCollapsed(static fn (Context $context): bool => $context->getString('mode') === 'closed'),
        ])]);
    }

    protected static function combinationsPage(): Page
    {
        $log = static fn (string $name): Closure => static fn (Context $context) => $context->set('/log', $context->getString('/log') . $name . ' ');
        $node = static fn (string $type, string $key): ConformanceNode => new ConformanceNode($type)->key($key);
        $on = Expression::state('mode')->is('on');
        $labels = 0;

        return Page::make('combinations')->title('Combinations')->content([
            static::recordingForm('values', [
                Select::make('empty_select')->options(['a' => 'A']), Select::make('null_select')->options(['a' => 'A']),
                TextInput::make('empty_text'), TextInput::make('null_text'), TextInput::make('zero'), TextInput::make('negative'),
                TextInput::make('fraction'), TextInput::make('whole'), TextInput::make('digits'),
                Select::make('yes')->options(['true' => 'Yes', 'false' => 'No']), TextInput::make('flag'),
                Select::make('repeated')->multiple()->options(['1' => 'One', '2' => 'Two']), Select::make('nothing')->multiple()->options(['1' => 'One']),
                Select::make('one')->multiple()->options(['x' => 'X']), Select::make('many')->options(['a' => 'A', 'b' => 'B']),
                ConformanceBag::make('bag'), Repeater::make('odd')->defaultItems(0)->schema([TextInput::make('label')]),
            ])->fillUsing(static fn (): array => [
                'empty_select' => '', 'null_select' => null, 'empty_text' => '', 'null_text' => null,
                'zero' => 0, 'negative' => -1, 'fraction' => 1.5, 'whole' => 1000.0, 'digits' => '12345678901234567890',
                'yes' => true, 'flag' => true, 'repeated' => [1, 1], 'nothing' => [], 'one' => 'x', 'many' => ['a', 'b'],
                'bag' => ['nested' => ['list' => [1, 'two']]],
                'odd' => ['' => ['label' => 'blank'], '10' => ['label' => 'ten'], '2' => ['label' => 'two'], 'a.b' => ['label' => 'dotted']],
            ]),
            Form::make('checks')->schema([
                TextInput::make('text'), Select::make('pick')->options(['1' => 'One']), Select::make('picks')->multiple()->options(['1' => 'One']),
                TextInput::make('short')->maxLength(3), TextInput::make('needed')->required(),
            ]),
            static::recordingForm('shapes', [
                TextInput::make('trigger')->afterStateUpdated(static function (Context $context): void {
                    foreach (['count' => 5, 'tags' => ['a'], 'cleared' => null, 'listed' => [['name' => 'x']], 'keyed' => ['k' => ['name' => 'y']], 'secret' => 'set', 'locked' => 'set'] as $name => $value) {
                        $context->set($name, $value);
                    }
                }),
                TextInput::make('count'), Select::make('tags')->multiple()->options(['a' => 'A']), Select::make('cleared')->multiple()->options(['a' => 'A']),
                Repeater::make('listed')->defaultItems(0)->schema([TextInput::make('name')]), Repeater::make('keyed')->defaultItems(0)->schema([TextInput::make('name')]),
                TextInput::make('secret')->hidden(static fn (): bool => true), TextInput::make('locked')->disabled(),
                Repeater::make('rows')->defaultItems(0)->schema([
                    TextInput::make('qty')->afterStateUpdated(static fn (Context $context) => $context->set('meta.note', $context->getString('qty') . ' ordered')),
                    Section::make('Meta')->statePath('meta')->schema([TextInput::make('note')]),
                ]),
                Repeater::make('list')->defaultItems(0)->afterStateUpdated($log('list'))->schema([
                    Section::make('Row')->afterStateUpdated($log('row'))->schema([
                        TextInput::make('clear')->afterStateUpdated(static fn (Context $context) => $context->set('../../list', [])),
                        TextInput::make('replace')->afterStateUpdated(static fn (Context $context) => $context->set('../../list', [['clear' => 'new', 'replace' => 'new']])),
                    ]),
                ]), TextInput::make('log'),
            ]),
            Form::make('branches')->schema([
                Repeater::make('items')->defaultItems(0)->schema([
                    Select::make('kind')->options(['person' => 'Person', 'company' => 'Company'])->live(), TextInput::make('summary'),
                    Section::make('Details')->key('details')->statePath('details')
                        ->afterStateUpdated(static fn (Context $context) => $context->set('summary', 'Details changed'))
                        ->schema(static fn (Context $context): array => $context->getString('kind') === 'company'
                            ? [TextInput::make('company')->default('Acme')]
                            : [TextInput::make('person')->default('Ada')->helperText(static fn (Context $context): string => 'Named ' . $context->getString('person'))]),
                ]),
                Section::make('Profile')->statePath('profile')->schema([
                    TextInput::make('mode')->live(), Section::make('Extra')->key('extra')->schema(static fn (Context $context): array => $context->getString('mode') === 'long'
                        ? [TextInput::make('bio')->default('A long bio')] : [TextInput::make('tagline')->default('Short')]),
                ]),
            ]),
            Form::make('paths')->schema([
                TextInput::make('title')->live(), TextInput::make('dup'),
                Repeater::make('rows')->defaultItems(0)->schema([
                    TextInput::make('note'), Section::make('Box')->key('box')->schema([TextInput::make('a')->live()->partiallyRenderComponentsAfterStateUpdated(['../note', '/title'])]),
                    Section::make('Meta')->statePath('meta')->schema([TextInput::make('b')->live()->partiallyRenderComponentsAfterStateUpdated(['note'])]),
                ]),
                Select::make('owner')->key('finder')->live()->partiallyRenderAfterStateUpdated()
                    ->searchable()->options(static fn (Context $context, ?string $search): array => $search === null ? [] : ['1' => $search . ' for ' . $context->getString('title')])
                    ->getOptionLabelsUsing(static fn (array $values): array => array_map(static fn (string $value): SelectOption => SelectOption::make($value, 'Owner ' . $value), $values)),
                Section::make('Twins')->schema(static fn (Context $context): array => $context->getString('dup') === 'yes'
                    ? [TextInput::make('twin'), TextInput::make('twin')] : [TextInput::make('twin')]),
            ]),
            Form::make('containers')->schema([
                Section::make('Team')->key('team')->statePath('team')->schema([Repeater::make('members')->defaultItems(0)->schema([TextInput::make('name')])]),
                Repeater::make('groups')->defaultItems(0)->cloneable()->schema([
                    TextInput::make('title'), Section::make('Info')->statePath('info')->schema([TextInput::make('note')]),
                    Repeater::make('subs')->defaultItems(0)->schema([TextInput::make('x')]),
                    $node('filler', 'filler')->methods(['fill' => Method::write(static function (Context $context): void {
                        $context->set('title', 'Filled');
                        $context->set('info.note', 'Noted');
                    })]),
                ]),
                Section::make('Frozen')->key('frozen')->disabled()->schema([Repeater::make('frozen_list')->defaultItems(0)->schema([TextInput::make('x')])]),
                Section::make('Gone')->key('gone')->hidden()->schema([Repeater::make('gone_list')->defaultItems(0)->schema([TextInput::make('x')])]),
            ]),
            Form::make('defaults')->schema([
                Select::make('picked')->options(['a' => 'A'])->default('a'), Select::make('unpicked')->options(['a' => 'A'])->default('a'),
                Repeater::make('rows')->defaultItems(0)->schema([
                    TextInput::make('base')->default('b'), TextInput::make('derived')->default(static fn (Context $context): string => $context->getString('base') . '!'),
                    Section::make('Meta')->statePath('meta')->schema([TextInput::make('inner')->default(static fn (Context $context): string => $context->getString('../base') . '?')]),
                    TextInput::make('locked')->disabled()->default('L'), TextInput::make('secret')->hidden(static fn (): bool => true)->default('S'),
                ]),
            ])->fillUsing(static fn (): array => ['picked' => null, 'rows' => [['base' => 'x']]]),
            static::recordingForm('nested_submission', [
                TextInput::make('show')->maxLength(3), Repeater::make('rows')->defaultItems(0)->schema([
                    TextInput::make('code'), TextInput::make('name')->submitUsing(static fn (Context $context, mixed $state): string => (is_string($state) ? $state : '') . '/' . $context->getString('code')),
                    Section::make('Meta')->statePath('meta')->schema([TextInput::make('note')->submitted(false), TextInput::make('kept')]),
                    Repeater::make('drafts')->defaultItems(0)->submitted(false)->schema([TextInput::make('d')]),
                    TextInput::make('locked')->disabled()->submittedWhenDisabled(static fn (Context $context): bool => $context->getString('code') === 'keep')
                        ->submitUsing(static fn (mixed $state): string => is_string($state) ? strtoupper($state) : ''),
                ]),
                Repeater::make('extras')->defaultItems(0)->hidden(Expression::state('show')->isBlank())->submittedWhenHidden()->schema([TextInput::make('e')]),
                Repeater::make('teams')->defaultItems(0)->hidden()->submittedWhenHidden()->schema(static fn (): array => [
                    TextInput::make('name'),
                    TextInput::make('role')->default('Member')->submitted(false),
                    Repeater::make('members')->defaultItems(0)->schema(static fn (): array => [TextInput::make('name')]),
                ]),
                TextEntry::make('preview')->state(static fn (Context $context): mixed => $context->get('note')),
                TextInput::make('note')->default('Draft')->visible(static fn (Context $context): bool => $context->get('teams.0.role') === 'Member'),
                Repeater::make('tags')->defaultItems(0)->submitUsing(static fn (array $state): string => count($state) . ' items')->schema([TextInput::make('t')]),
            ])->fillUsing(static fn (): array => [
                'rows' => [['code' => 'keep', 'locked' => 'first'], ['code' => 'drop', 'locked' => 'second']],
                'teams' => [['name' => 'Engineering', 'members' => [['name' => 'Ada']]]],
            ]),
            Form::make('liveness')->schema([
                TextInput::make('lock'), TextInput::make('hide'), TextInput::make('log'), TextInput::make('fixed_off')->live()->disabled(),
                TextInput::make('expr_off')->live()->disabled(Expression::state('lock')->isFilled()),
                TextInput::make('called')->live(onBlur: static fn (): bool => true), TextInput::make('both')->live(onBlur: true, debounce: 500), TextInput::make('zero')->live(debounce: 0),
                TextInput::make('shown')->live()->hidden(Expression::state('hide')->isFilled())->afterStateUpdated(static fn (Context $context) => $context->set('log', 'shown')),
                TextInput::make('concealed')->live()->hidden(static fn (): bool => true)->afterStateUpdated(static fn (Context $context) => $context->set('log', 'concealed')),
                Section::make('Locks')->key('locks')->disabled(Expression::state('lock')->isFilled())->schema([TextInput::make('inside')->live()]),
                TextInput::make('reset')->live(onBlur: true, debounce: 500)->live(),
                TextInput::make('blur_then_debounce')->live(onBlur: true)->live(debounce: 750),
                TextInput::make('debounce_then_blur')->live(debounce: 750)->live(onBlur: true),
                TextInput::make('disabled')->live(onBlur: true)->live(false),
                TextInput::make('reenabled')->live(false)->live(onBlur: true),
                TextInput::make('callback_replaced')->live(static fn (): never => throw new RuntimeException('Replaced live callback'))->live(debounce: 250),
                TextInput::make('dynamic')->live(condition: static fn (Context $context): bool => $context->getString('lock') !== 'yes', onBlur: true, debounce: static fn (): int => 350),
                TextInput::make('minimum')->live(debounce: 1),
            ]),
            static::recordingForm('everything', [
                TextInput::make('mode'), TextInput::make('text')->helperText(Expression::when($on, then: 'Help on', otherwise: 'Help off'))
                    ->placeholder(Expression::when($on, then: 'Place on', otherwise: ''))->prefix(Expression::when($on, then: 'pre', otherwise: ''))
                    ->suffix(Expression::when($on, then: 'suf', otherwise: ''))->maxLength(Expression::when($on, then: 2, otherwise: 0))
                    ->datalist(Expression::when($on, then: ['On'], otherwise: ['Off']))->revealable(Expression::when($on, then: true, otherwise: false)),
                Select::make('pick')->options(Expression::when($on, then: [SelectOption::make('on', 'On')], otherwise: [SelectOption::make('off', 'Off')])),
                Select::make('flex')->options(['a' => 'A'])->multiple(Expression::when($on, then: true, otherwise: false))->searchable(Expression::when($on, then: true, otherwise: false)),
                Repeater::make('rows')->defaultItems(0)->addActionLabel(Expression::when($on, then: 'Add row', otherwise: ''))->schema([
                    Text::make(Expression::when(Expression::state('../../mode')->is('on'), then: 'Row on', otherwise: 'Row off')),
                ]),
                Section::make('Head')->key('head')->heading(Expression::when($on, then: 'On', otherwise: 'Off'))->description(Expression::when($on, then: 'Described', otherwise: '')),
                TextInput::make('quiet')->submitted($on), TextInput::make('ghost')->hidden($on)->submittedWhenHidden($on), TextInput::make('own')->live()->partiallyRenderAfterStateUpdated($on),
                TextInput::make('seen')->visible($on)->required(),
            ]),
            Form::make('choices')->schema([
                TextInput::make('tier'), Select::make('plan')->options(static fn (Context $context): array => [SelectOption::make('free', 'Free'), SelectOption::make('pro', 'Pro')->disabled($context->getString('tier') === 'basic')]),
                Select::make('dup')->options([SelectOption::make('a', 'First')->disabled(), SelectOption::make('a', 'Second'), SelectOption::make('a', 'Third')]),
                Repeater::make('orders')->defaultItems(0)->schema([
                    Select::make('country')->options(['fr' => 'France', 'gb' => 'United Kingdom'])->live(),
                    Select::make('city')->options(static fn (Context $context): array => match ($context->getString('country')) {
                        'fr' => ['paris' => 'Paris'], 'gb' => ['london' => 'London'], default => [],
                    }),
                    Select::make('owner')->searchable()->options(static fn (Context $context, ?string $search): array => $search === null ? [] : ['1' => $search . ' in ' . ($context->getString('country') ?: '-')])
                        ->getOptionLabelsUsing(static fn (array $values): array => array_map(static fn (string $value): SelectOption => SelectOption::make($value, 'Owner ' . $value), $values)),
                ]),
                Select::make('people')->multiple()->searchable()->options(static fn (?string $search): array => [])->getOptionLabelsUsing(static function (array $values) use (&$labels): array {
                    $call = ++$labels;

                    return array_map(static fn (string $value): SelectOption => SelectOption::make($value, 'Person ' . $value . ', call ' . $call), $values);
                }),
                Text::make(static function () use (&$labels): string {
                    return $labels . ' labels';
                })->key('labels'),
            ]),
            static::recordingForm('customs', [
                ConformanceStars::make('score')->required()->label('Score')->live(onBlur: true)->afterStateUpdated(static fn (Context $context) => $context->set('summary', json_encode($context->old()) . ' to ' . json_encode($context->get('score')))),
                TextInput::make('summary'), ConformanceChecklist::make('checks')->schema([TextInput::make('entry')])->maxItemsForProcessing(2),
                Repeater::make('rows')->defaultItems(0)->schema([ConformanceBag::make('bag')]),
                $node('card', 'card')->statePath('card')->schema(static fn (): array => [TextInput::make('title')->default('Untitled')]),
                $node('cloak', 'cloak')->methods(['ping' => Method::make(static fn (): string => 'pong')])->hidden(static fn (): bool => true),
            ]),
            Form::make('bubbling')->afterStateUpdated($log('old-form'))->clearAfterStateUpdatedHooks()->afterStateUpdated($log('form'))->schema([
                TextInput::make('log'), Section::make('Outer')->afterStateUpdated($log('old-section'))->clearAfterStateUpdatedHooks()->afterStateUpdated($log('outer'))->schema([
                    Section::make('Inner')->afterStateUpdated($log('inner'))->schema([
                        TextInput::make('a')->afterStateUpdated($log('first'))->afterStateUpdated($log('second'))->clearAfterStateUpdatedHooks()->afterStateUpdated($log('a')),
                        TextInput::make('b')->afterStateUpdated($log('old'))->afterStateUpdated(null)->afterStateUpdated($log('b')),
                    ]),
                    Repeater::make('rows')->defaultItems(0)->partiallyRenderComponentsAfterStateUpdated(['/log'])->afterStateUpdated($log('rows'))->schema([Section::make('Row')->afterStateUpdated($log('row'))->schema([TextInput::make('x')->required()->afterStateUpdated($log('x'))])]),
                ]),
                $node('wrap', 'wrap')->afterStateUpdated($log('wrap'))->schema([Repeater::make('list')->defaultItems(0)->afterStateUpdated($log('list'))->schema([TextInput::make('y')])]),
            ]),
        ]);
    }

    protected static function fillCallbacksPage(): Page
    {
        $source = static function (Context $context): array {
            $item = ['_record' => 7, 'name' => 'Original', 'removed' => 'Original'];

            return $context->request->header('X-Fill-Source-Object') === 'true' ? ['original' => $item] : [$item];
        };
        $rejectRows = static fn (array $data): never => throw ValidationException::withMessages(['rows' => json_encode($data['rows'], JSON_THROW_ON_ERROR)]);

        return Page::make('fill-callbacks')->content([
            Form::make('items')->fillUsing(static fn (Context $context): array => ['rows' => $source($context)])->submitUsing($rejectRows)->schema([
                Repeater::make('rows')->defaultItems(0)->recordIdentity()->fillUsing(static fn (): never => throw new RuntimeException('replaced callback ran'))
                    ->fillUsing(static function (Context $context, mixed $state) use ($source): array {
                        expect($state)->toBe($source($context));
                        $context->set('injected', true);

                        return ['kept' => ['_record' => 7, 'name' => 42, 'parts' => [['_record' => 9, 'name' => 'Nested']]]];
                    })->schema([
                        TextInput::make('name')->fillUsing(static function (Context $context, mixed $state): int {
                            expect($context->get('/injected'))->toBeNull();
                            expect($state)->toBe(42);

                            return 43;
                        }),
                        TextInput::make('removed')->default('Default'),
                        Repeater::make('parts')->defaultItems(0)->recordIdentity()->fillUsing(static function (mixed $state): array {
                            expect($state)->toBe([['_record' => 9, 'name' => 'Nested']]);

                            return ['child' => ['_record' => 9, 'name' => 'Changed']];
                        })->schema([
                            TextInput::make('name')->fillUsing(static function (Context $context, string $state): string {
                                expect($context->getString('../../name'))->toBe('43');

                                return 'filled:' . $state;
                            }),
                        ]),
                    ]),
            ]),
            Form::make('defaults')->submitUsing($rejectRows)->schema([
                Repeater::make('rows')->defaultItems(0)->schema([
                    Repeater::make('parts')->defaultItems(0)->disabled()->submittedWhenDisabled()->fillUsing(static fn (): array => [['name' => 'Server']])->schema([
                        TextInput::make('name')->default('Unused')->fillUsing(static fn (string $state): string => 'filled:' . $state),
                    ]),
                ]),
            ]),
            Form::make('restored')->fillUsing(static fn (): array => ['outer' => [['name' => 'Ada']]])
                ->submitUsing(static fn (array $data): never => throw ValidationException::withMessages(['outer' => json_encode($data['outer'], JSON_THROW_ON_ERROR)]))->schema([
                    TextInput::make('mode')->default('off'), Repeater::make('outer')->defaultItems(0)->disabled()->submittedWhenDisabled()->schema([
                        TextInput::make('name'), Section::make('Details')->schema(static fn (Context $context): array => $context->getString('/mode') === 'on'
                            ? [TextInput::make('t')->default('D')->fillUsing(static fn (string $state): string => 'filled:' . $state)] : []),
                    ]),
                ]),
        ]);
    }

    protected static function persistencePage(): Page
    {
        $mapping = static fn (): ModelPersistence => ModelPersistence::make()
            ->authorizeUsing(static fn (Context $context): bool => $context->request->header('X-Persistence-Access') !== 'denied')
            ->saveUsing(static function (?ConformanceEloquentPost $subject, array $data): ConformanceEloquentPost {
                $subject ??= new ConformanceEloquentPost;
                $subject->id ??= 10;
                $subject->title = $data['headline'];
                $subject->owner = 'not for the browser';
                $subject->save();

                return $subject;
            });
        $fields = static fn (): array => [
            TextInput::make('headline')->attribute('title')->required(),
            Text::make(static fn (?ConformanceEloquentPost $subject): string => $subject === null ? 'new' : (string) $subject->getKey()),
        ];

        return Page::make('persistence')->content([
            Form::make('create')->subject(ConformanceEloquentPost::class)->persistence($mapping())->schema($fields()),
            Form::make('edit')->subject(static fn (): ConformanceEloquentPost => ConformanceEloquentPost::findOrFail(7))->persistence($mapping())->protectAgainstConflicts()->schema($fields()),
            Form::make('details')->subject(static fn (): ConformanceEloquentPost => ConformanceEloquentPost::findOrFail(7))->persistence($mapping())->protectAgainstConflicts()->schema([
                TextInput::make('mode')->submitted(false),
                TextInput::make('confirmation')->required()->live()->submitted(false),
                Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [TextInput::make('headline')->attribute('title')] : []),
            ]),
            Form::make('direct')->submitDirectly()->subject(ConformanceEloquentPost::class)->persistence($mapping())->schema($fields()),
        ]);
    }

    protected static function manualEditPage(): Page
    {
        $project = (object) ['headline' => 'Original', 'summary' => 'Initial'];

        return Page::make('manual-edit')->content([
            Form::make('project')
                ->subject(static fn (): stdClass => clone $project)
                ->subjectKey('projects.7')
                ->fillUsing(static fn (stdClass $subject): array => (array) $subject)
                ->protectAgainstConflicts()
                ->schema([TextInput::make('headline'), TextInput::make('summary')])
                ->submitUsing(static function (array $data) use ($project): void {
                    $project->headline = $data['headline'];
                    $project->summary = $data['summary'];
                }),
        ]);
    }

    protected static function subjectPage(): Page
    {
        $existing = static function (Context $context): ConformancePost {
            abort_if($context->request->header('X-Subject-Access') === 'denied', 403);
            abort_if($context->request->header('X-Subject-Access') === 'missing', 404);

            return new ConformancePost('0', 'Original');
        };
        $description = static function (Context $context): string {
            if ($context->getSubjectType() === null) {
                return 'data-only';
            }
            $subject = $context->getSubject(ConformancePost::class);

            return $subject === null ? 'type-only' : $subject->id . ':' . $subject->title;
        };
        $snapshot = static fn (): Text => Text::make($description);
        $probe = static fn (): Text => Text::make('Probe')->key('probe')->methods([
            'inspect' => Method::make($description),
            'readonly' => Method::make(static fn (Context $context) => $context->replaceSubject(new ConformancePost('read', ''))),
            'wrong' => Method::make(static fn (Context $context) => $context->getSubject(stdClass::class)),
            'replace' => Method::write(static function (Context $context) use ($description): string {
                $context->replaceSubject(new ConformancePost('written', 'From a method'));

                return $description($context);
            }),
            'switch' => Method::write(static fn (Context $context) => $context->set('headline', 'second')),
            'change' => Method::write(static function (Context $context) use ($description): string {
                $context->set('headline', 'changed');
                $context->replaceSubject(new ConformancePost('written', 'From a method'));

                return $description($context);
            }),
            'overflow' => Method::write(static function (Context $context): void {
                $context->set('rows', ['a', 'b']);
                $context->replaceSubject(new ConformancePost('rejected', 'Too many items'));
            }),
        ]);
        $dependent = static fn (ConformancePost $subject): ConformancePost => new ConformancePost('child-' . $subject->id, $subject->title);
        $shared = ConformancePost::class;

        return Page::make('subjects')->content([
            Form::make('bound')->subject($existing)
                ->fillUsing(static fn (ConformancePost $subject): array => ['headline' => $subject->title, 'body' => null, 'locked' => 'server', 'members' => [[], []]])
                ->submitUsing(static function (Context $context, ConformancePost $subject, array $data): void {
                    $context->replaceSubject(new ConformancePost($subject->id, $data['headline']));

                    if ($data['headline'] === 'fail') {
                        throw ValidationException::withMessages(['headline' => 'Try another headline.']);
                    }

                    if (array_key_exists('locked', $data)) {
                        throw new LogicException('Locked field reached submission.');
                    }
                })->schema([
                    TextInput::make('headline')->required(static fn ($subject): bool => $subject !== null)->live()
                        ->afterStateUpdated(static fn (Context $context) => $context->set('seen', $description($context))),
                    TextInput::make('body')->default('fallback'),
                    TextInput::make('missing')->default($description),
                    TextInput::make('locked')->disabled(),
                    TextInput::make('seen'), $snapshot(),
                    Section::make('Inherited')->statePath('meta')->schema([$snapshot()]),
                    Section::make('New child')->subject(ConformancePost::class)->schema([$snapshot()]),
                    Section::make('Data')->subject(null)->schema([$snapshot()]),
                    Section::make('Child')->subject($dependent)->schema(static fn (Context $context): array => [Text::make($description($context))]),
                    Repeater::make('members')->defaultItems(0)->schema([TextInput::make('name')->default($description)]),
                    Form::make('independent')->schema([$snapshot()]),
                ]),
            Form::make('create')->subject(ConformancePost::class)
                ->fillUsing(static fn (?ConformancePost $subject): ?array => $subject === null ? null : ['headline' => $subject->title])
                ->submitUsing(static fn (Context $context, array $data) => $context->replaceSubject(new ConformancePost('created', $data['headline'])))
                ->schema([TextInput::make('headline'), $snapshot()]),
            Form::make('data')->schema([$snapshot()]),
            Form::make('methods')->subject($existing)->schema([
                TextInput::make('headline'), $probe(), Text::make(static fn (Context $context): string => $description($context) . '|' . $context->getString('headline')),
                Select::make('lookup')->searchable()->options(static fn (Context $context, ?string $search): array => $search === null ? [] : ['0' => $description($context)])
                    ->getOptionLabelsUsing(static fn (Context $context): array => ['0' => $description($context)])
                    ->disableOptionWhen(static fn (Context $context, string $value, string $label): bool => $value !== '0' || $label !== $description($context)),
                Section::make('Selected')->key('selected')->subject(static fn (Context $context): ConformancePost => new ConformancePost($context->getString('headline'), 'Selected'))->schema([$snapshot()]),
            ]),
            Form::make('nested')->maxItemsForProcessing(1)->schema([
                TextInput::make('headline'),
                Section::make('Parent')->key('parent')->subject($existing)->schema([
                    Section::make('Nested')->key('scope')->subject($existing)->schema([$probe(), $snapshot()]),
                ]),
                Repeater::make('rows')->defaultItems(0)->schema([TextInput::make('name')]),
            ]),
            Form::make('roles')->schema([
                TextInput::make('headline'),
                Section::make('Dynamic')->schema(static fn (Context $context): array => [
                    Section::make('Role')->key($context->getString('headline'))->schema([
                        Section::make('Scope')->key('scope')->subject($shared)->schema([$probe(), $snapshot()]),
                    ]),
                ]),
            ]),
            $probe()->subject(ConformancePost::class),
        ]);
    }

    /** @param list<Component> $components */
    /** Repeaters whose operations are restricted, decided for each item, or insert between items. */
    protected static function repeaterOperationsPage(): Page
    {
        $rows = static fn (string ...$names): Closure => static fn (): array => ['rows' => array_map(static fn (string $name): array => ['name' => $name], $names)];

        return Page::make('repeater-operations')->content([
            Form::make('defaults')->schema([Repeater::make('rows')->defaultItems(0)->schema([TextInput::make('name')])])->fillUsing($rows('Ada')),
            static::recordingForm('fixed', [
                Repeater::make('rows')->defaultItems(0)
                    ->addable(false)
                    ->deletable(false)
                    ->cloneable(false)
                    ->reorderable(false)
                    ->addActionAlignment(Alignment::End)
                    ->schema([TextInput::make('name')]),
            ])->fillUsing($rows('Ada', 'Grace')),
            Form::make('per_item')->schema([
                TextInput::make('mode'),
                Repeater::make('rows')->defaultItems(0)
                    ->addable(static fn (Context $context): bool => $context->getString('mode') !== 'closed')
                    ->deletable(static fn (Context $context): bool => $context->getString('status') !== 'locked')
                    ->cloneable(Expression::state('status')->isNot('locked'))
                    ->schema([TextInput::make('status')]),
            ])->fillUsing(static fn (): array => ['rows' => [['status' => 'open'], ['status' => 'locked']]]),
            Form::make('between')->schema([
                Repeater::make('rows')->defaultItems(0)
                    ->addBetween()
                    ->addBetweenActionLabel('Add a row here')
                    ->maxItemsForProcessing(4)
                    ->afterStateUpdated(static fn (Context $context) => $context->set('touched', 'yes'))
                    ->schema([TextInput::make('name')->default('New')]),
                TextInput::make('touched'),
            ])->fillUsing($rows('A', 'B', 'C')),
        ]);
    }

    /** `b` is protected only once `a` holds its server value, so `x`'s default must come from the settled pass. */
    protected static function settledDefaultsForm(string $key, bool $hiddenSibling, bool $viaHelper = false): Form
    {
        $source = $viaHelper ? '../../helper' : '../../b';

        return static::recordingForm($key, [
            TextInput::make('a')->hidden()->submittedWhenHidden(),
            TextInput::make('b')->disabled(static fn (Context $context): bool => $context->get('a') === 'real')->submittedWhenDisabled(),
            ...($viaHelper ? [TextInput::make('helper')->default(static fn (Context $context): string => $context->getString('b'))] : []),
            Repeater::make('items')->defaultItems(0)->schema([
                ...($hiddenSibling ? [TextInput::make('y')->hidden()] : []),
                TextInput::make('x')->disabled($hiddenSibling ? static fn (Context $context): bool => $context->get('../../a') === 'real' : true)->submittedWhenDisabled()
                    ->default(static fn (Context $context): string => 'x-from-' . $context->getString($source)),
            ]),
            TextInput::make('trigger')->afterStateUpdated(static fn (Context $context) => $context->set('seen', $context->getString('items.n1.x'))),
            TextInput::make('seen'),
        ])->fillUsing(static fn (): array => ['a' => 'real', 'b' => 'server']);
    }

    /** Simple repeaters, each item holding one field: a text input, simple repeaters inside one, a custom field, and one whose items a hook sets. */
    protected static function repeaterSimplePage(): Page
    {
        return Page::make('repeater-simple')->content([
            static::recordingForm('emails', [
                Repeater::make('emails')->defaultItems(0)->cloneable()->simple(TextInput::make('email')->email()->required())->maxItemsForProcessing(3),
            ])->fillUsing(static fn (): array => ['emails' => ['dan@example.com', 'ryan@example.com']]),
            static::recordingForm('matrix', [
                Repeater::make('rows')->defaultItems(0)->simple(Repeater::make('cells')->defaultItems(0)->simple(TextInput::make('cell'))),
            ])->fillUsing(static fn (): array => ['rows' => [['a', 'b'], ['c']]]),
            static::recordingForm('ratings', [
                Repeater::make('ratings')->defaultItems(0)->simple(ConformanceStars::make('stars')),
            ])->fillUsing(static fn (): array => ['ratings' => [4, 5]]),
            static::recordingForm('hooked', [
                TextInput::make('seed')->live()->afterStateUpdated(static fn (Context $context) => $context->set('tags', [['tag' => $context->get('seed')]])),
                Repeater::make('tags')->defaultItems(0)->simple(TextInput::make('tag')),
            ]),
            static::recordingForm('paths', [
                Repeater::make('emails')->defaultItems(0)->simple(TextInput::make('contact.email')),
                Repeater::make('rows')->defaultItems(0)->simple(Repeater::make('meta.cells')->defaultItems(0)->simple(TextInput::make('value.cell'))),
                Repeater::make('contacts')->defaultItems(0)->simple(TextInput::make('obsolete'))->schema(static fn (): array => [TextInput::make('email')]),
                Repeater::make('tags')->defaultItems(0)->schema(static fn (): never => throw new RuntimeException('The replaced schema callback ran.'))->simple(TextInput::make('tag')),
            ])->fillUsing(static fn (): array => [
                'emails' => ['first@example.com', 'second@example.com'],
                'rows' => [['north', 'east'], ['south']],
                'contacts' => [['email' => 'alpha@example.com'], ['email' => 'beta@example.com']],
                'tags' => ['red', 'blue'],
            ]),
        ]);
    }

    /**
     * @param  list<Component>  $components
     * @param  ?array<string, mixed>  $initial
     */
    protected static function recordingForm(string $key, array $components, ?array $initial = null): Form
    {
        $received = null;
        $form = Form::make($key);

        if ($initial !== null) {
            $form->fillUsing(static function () use (&$received, $initial): array {
                return $received ?? $initial;
            });
        }

        return $form->submitUsing(function (Context $context, array $data) use (&$received, $components): void {
            // PHP arrays represent records and lists alike; JSON item records are objects.
            static::encodeEmptyItems($components, $context, $data);
            $received = $data;
        })->schema([
            ...$components,
            Text::make(function () use (&$received): string {
                if ($received === null) {
                    return 'Nothing received';
                }
                $flat = Arr::dot($received);
                ksort($flat);
                $lines = [];

                foreach ($flat as $path => $value) {
                    $lines[] = $path . ': ' . json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }

                return implode(', ', $lines);
            })->key('received'),
        ]);
    }

    protected static function dynamicItemsPage(): Page
    {
        return Page::make('dynamic-items')->content([static::recordingForm('items', [
            TextInput::make('prefix')->default('root'),
            Repeater::make('rows')->defaultItems(0)->cloneable()->addBetween()->gap()->dense()->schema(static function (Context $context): Schema {
                $kind = $context->getString('kind');

                if ($kind === 'duplicate-key') {
                    return Schema::from([TextInput::make('same'), TextInput::make('same')]);
                }

                if ($kind === 'overlap') {
                    return Schema::from([TextInput::make('value'), TextInput::make('value.child')]);
                }

                return Schema::make()->columns($kind === 'company' ? 2 : 1)->gap(false)->components([
                    TextInput::make('kind')->default('person')->live()->afterStateUpdated(static function (Context $context): void {
                        if ($context->getString('kind') === 'hook') {
                            $context->set('kind', 'company');
                        }
                    }),
                    Text::make($context->getItemKey() . ':' . $context->getItemIndex() . ':' . $context->getString('../../prefix'))->key('position'),
                    $kind === 'company'
                        ? TextInput::make('company')->default('Acme')->required()->helperText(static fn (Context $context): string => $context->getString('company'))
                        : TextInput::make('name')->default('Ada')->required()->helperText(static fn (Context $context): string => $context->getString('name')),
                    ConformanceChecklist::make('parts')->schema(static fn (Context $context): array => [
                        TextInput::make('value')->default($context->getString('../../kind')),
                        Text::make($context->getItemKey() . ':' . $context->getItemIndex())->key('position'),
                    ]),
                ]);
            }),
        ])]);
    }

    protected static function schemaLayoutPage(): Page
    {
        return Page::make('schema-layout')->content(Schema::make()->columns(['md' => 2, 'xl' => 3])->dense()->components([
            Section::make('Empty')->key('empty')->columns(4),
            Section::make('Hidden')->key('hidden')->hidden()->columnSpanFull()->schema(Schema::make()->columns(4)->components([Text::make('Never sent')])),
            Form::make('layout')->columnSpan(2)->columnSpanFull()->fillUsing(static fn (): array => ['contacts' => ['i1' => []]])
                ->columns(['md' => 2])->gap(false)->schema([
                    TextInput::make('mode')->default('wide')->live()->partiallyRenderComponentsAfterStateUpdated(['details']),
                    Section::make('Details')->key('details')->columnSpan(['md' => 2, 'xl' => 'full'])
                        ->schema(static function (Context $context): Schema {
                            $schema = Schema::make()->components([
                                TextInput::make('first')->columnSpan(2)->default('Ada'),
                                TextInput::make('last')->default('Lovelace'),
                            ]);

                            return $context->getString('mode') === 'wide' ? $schema->columns(3)->dense() : $schema;
                        }),
                    Repeater::make('contacts')->defaultItems(0)->cloneable()->schema([
                        TextInput::make('city')->default('York'), TextInput::make('country')->default('GB'),
                    ])->columns(2),
                ]),
            Form::make('other')->schema([TextInput::make('first')->default('Separate')]),
        ]));
    }

    protected static function gridPage(): Page
    {
        $wide = Expression::state('mode')->is('wide');

        return Page::make('grid')->content(Schema::make()->rootHeadingLevel(3)->components([
            Form::make('profile')->columns(static fn (Get $get): int => $get('address.mode') === 'wide' ? 3 : 1)->schema([
                SchemaGroup::make([
                    TextInput::make('mode')->default('wide')->live()->partiallyRenderComponentsAfterStateUpdated(['fields']),
                    Grid::make()->key('fields')
                        ->gridContainer(static fn (Get $get): bool => $get('mode') === 'wide')
                        ->columns(['@md' => 2, '!@md' => 2])
                        ->columns(static fn (Get $get): int => $get('mode') === 'wide' ? 4 : 1)
                        ->gap(static fn (Get $get): bool => $get('mode') === 'wide')->dense()
                        ->schema([
                            TextInput::make('city')->default('York')
                                ->columnSpan(['sm' => 1])->columnSpan(Expression::when($wide, then: 2, otherwise: ['default' => 'full']))
                                ->columnStart(static fn (Get $get): int => $get('mode') === 'wide' ? 2 : 1)
                                ->columnOrder(['@md' => -1, '!@md' => 0]),
                            app(ConformanceNode::class, ['type' => 'custom'])->key('summary')
                                ->columnSpan(static fn (Get $get): int => $get('mode') === 'wide' ? 1 : 2)
                                ->columnOrder(static fn (Get $get): int => $get('mode') === 'wide' ? 0 : -1)
                                ->columns(Expression::when($wide, then: ['@lg' => 2], otherwise: 1))
                                ->schema([Section::make('Address')->headingLevel(HeadingLevel::H2)]),
                        ]),
                ])->key('contact')->statePath('address')->extraAttributes(['data-group' => 'contact']),
                Grid::make()->schema([Section::make('Notes')]),
            ]),
        ]));
    }

    protected static function flexLayoutPage(): Page
    {
        return Page::make('flex-layout')->content([
            static::recordingForm('profile', [
                TextInput::make('mode')->default('wide')->live()->partiallyRenderComponentsAfterStateUpdated(['row']),
                Flex::make(Schema::make()->dense()->components([
                    TextInput::make('name')->default('Ada')->required()->grow(Expression::state('/mode')->is('wide')),
                    app(ConformanceNode::class, ['type' => 'custom'])->key('custom')->grow(static fn (Context $context): bool => $context->getString('/mode') !== 'wide')->schema([
                        TextInput::make('city')->default('York')->required()->grow(false),
                        TextInput::make('secret')->default('Hidden')->hidden(),
                    ]),
                ]))->key('row')->statePath('details')
                    ->from(Expression::when(Expression::state('/mode')->is('wide'), then: Breakpoint::Md, otherwise: 'xl'))
                    ->alignment(static fn (Context $context): Alignment => $context->getString('/mode') === 'wide' ? Alignment::Between : Alignment::End)
                    ->verticallyAlignEnd(),
                Flex::make([Text::make('Intrinsic')->grow(false)->grow(null), Action::make('save'), ActionGroup::make('more')->grow()])->key('defaults')
                    ->from('xl')->from(null)->alignCenter()->alignment(null)->verticallyAlignEnd()->verticalAlignment(null),
            ]),
        ]);
    }

    protected static function actionsPage(): Page
    {
        $rename = static function (Context $context, Action $action, array $data): bool {
            $context->set('title', $data['title']);

            if ($data['title'] === 'Cancel') {
                $action->cancel();
            }

            return false;
        };

        return Page::make('actions')->content([
            Action::make('viewProjects')->link()->color(static fn (): string => 'navy')->url('/admin/projects'),
            Form::make('settings')->schema([
                TextInput::make('title'),
                TextInput::make('other')->required(),
                Action::make('reset')->iconButton()->icon('heroicon-trash')->color('danger')
                    ->modal(Modal::make()
                        ->submitAction(static fn (Action $action): Action => $action->link())
                        ->extraFooterActions([
                            Action::make('delete')->requiresConfirmation()->cancelParentActions('reset')->cancelParentActionsOnClose()
                                ->action(static fn (): bool => true),
                        ]))
                    ->requiresConfirmation(Expression::state('title')->is('Draft'))
                    ->modal(static fn (Modal $modal): Modal => $modal->heading('Reset title?'))
                    ->action(static function (Context $context): bool {
                        $context->set('title', 'Reset');

                        return true;
                    }),
                Action::make('editTitle')
                    ->color(Expression::when(Expression::state('title')->is('Draft'), then: 'success', otherwise: 'warning'))
                    ->modal(Modal::make()->slideOver()->lazy(false)->unsavedChangesAlert()->closeAfterSubmit(false)
                        ->alignment(Alignment::Center)->slideOverPosition(Expression::when(Expression::state('title')->is('Draft'), then: SlideOverPosition::Start, otherwise: SlideOverPosition::End))
                        ->stickyHeader()->stickyFooter()->closeButton(false)->closeByClickingAway(false)
                        ->closeByEscaping(false)->autofocus(false)->icon('pencil')->eyebrow('Settings')
                        ->footerActions([
                            Action::make('apply')->submit(),
                            Action::make('cancel')->close(),
                            Action::make('review')->requiresConfirmation()->validateParentForm()->action(static function (Context $context, array $parentData): string {
                                $context->set('title', 'Reviewed');

                                return $parentData['title'];
                            }),
                            Action::make('independent')->parentForm(false)->action(static fn (): bool => true),
                        ]))
                    ->schema([
                        Section::make('Details')->schema(Schema::make()->fromState()->components([
                            TextInput::make('title')->required()->label(static function (Context $context): string {
                                abort_if($context->get('title') === 'Unrenderable', 403);

                                return 'Title';
                            }),
                            TextEntry::make('title'),
                            Section::make('Organization')->schema(static fn (Context $context): array => $context->get('title') === 'Business'
                                ? [TextInput::make('company')->required()->default('Acme')]
                                : []),
                        ]))->afterStateUpdated(static fn (Context $context) => $context->set('title', ltrim($context->getString('title'), '#'))),
                        Action::make('rename')->schema([TextInput::make('title')->required()])
                            ->action(static function (Context $context, array $data, array $arguments): array {
                                $previous = $context->get('title');
                                $context->set('title', $data['title']);

                                if ($data['title'] === 'Taken') {
                                    throw ValidationException::withMessages(['title' => 'Unavailable']);
                                }

                                return ['previous' => $previous, 'mount' => (object) $arguments];
                            }),
                    ])
                    ->fillForm(['title' => Expression::state('title')])
                    ->modal(static fn (Modal $modal): Modal => $modal->width(Expression::when(Expression::state('title')->is('Draft'), then: Width::FiveExtraLarge, otherwise: Width::Large)))
                    ->action($rename),
                Repeater::make('members')->defaultItems(0)->cloneable()->schema([TextInput::make('name')])
                    ->afterStateUpdated(static function (Context $context): void {
                        $context->set('other', 'Changed');
                    })
                    ->deletable(static fn (Context $context): bool => $context->getItemIndex() !== 0)
                    ->cloneable(static fn (Context $context): bool => $context->getItemKey() !== 'first')
                    ->addAction(static fn (Action $action): Action => $action->requiresConfirmation())
                    ->deleteAction(static fn (Action $action): Action => $action->label('Remove')->requiresConfirmation()),
                Section::make('Locked')->disabled()->schema([
                    Action::make('visit')->url('/admin')->disabled(Expression::state('title')->is('locked')),
                ]),
                Section::make('Draft')->schema(static fn (Context $context): array => $context->get('title') === 'Done' ? [] : [
                    Action::make('finish')->action(static function (Context $context): void {
                        $context->set('title', 'Done');
                    }),
                ])->afterStateUpdated(static function (Context $context): void {
                    $context->set('other', 'Finished');
                }),
                ActionGroup::make('tools')->icon('heroicon-plus')->color('warning')->trigger(Button::make()->badge('3'))
                    ->dropdown(static fn (Dropdown $dropdown): Dropdown => $dropdown->placement('bottom-end')->width(Width::ExtraSmall)->maxHeight('20rem'))
                    ->disabled(Expression::state('title')->is('Locked'))->actions([
                        ActionGroup::make('reports')->buttonGroup()->dropdown(false)->actions([
                            Action::make('export')->arguments(['format' => 'csv'])
                                ->action(static function (Context $context, Action $action, array $arguments): mixed {
                                    if (! array_key_exists('format', $arguments)) {
                                        $context->set('title', 'Discarded');
                                        $action->halt();
                                    }

                                    if ($arguments['format'] === 'review') {
                                        $action->replace('preview', ['format' => 'csv']);
                                    }

                                    return $arguments['format'];
                                }),
                        ]),
                    ]),
            ])->submitUsing(static function (array $data, array $arguments): void {
                if (($arguments['publish'] ?? false) === true && $data['title'] === 'Draft') {
                    throw ValidationException::withMessages(['title' => 'Choose a title before publishing.']);
                }
            }),
            Section::make('History')->key('history')->surface('details', Modal::make()->key('v2')
                ->schema(static fn (array $arguments): Schema => Schema::make()
                    ->subject(['title' => $arguments['title'] ?? 'Unknown'])
                    ->inlineLabel()
                    ->components([
                        Text::make($arguments['title'] ?? 'Unknown'),
                        TextEntry::make('title'),
                        Action::make('peek')->action(Method::make(static fn (): string => 'Read')),
                        Action::make('archive')->action(static fn (): string => 'Archived'),
                    ]))),
            Action::make('settings.preview')->action(Method::make(static fn (): string => 'Preview')),
            Action::make('filter')->icon('heroicon-funnel')
                ->trigger(Button::make()->hiddenLabel()->size(Size::Large)->iconSize(IconSize::Small)->iconPosition(IconPosition::After)->labeledFrom('xl')->badge('5')->badgeColor('success'))
                ->url('/admin/filters', shouldOpenInNewTab: true)->failureRedirectUrl('/admin/failed'),
        ]);
    }

    protected static function fieldSlotsPage(): Page
    {
        return Page::make('field-slots')->content([static::recordingForm('slots', [
            Repeater::make('members')->schema([
                TextInput::make('name')
                    ->fillUsing(static fn (string $state): string => strtoupper($state))
                    ->afterStateUpdated(static fn (Get $get, Set $set, ?string $old, string $state) => $set('log', $get('log') . "name:{$old}:{$state};"))
                    ->belowContent(static fn (?string $state): array => [
                        Text::make("Name: {$state}")->key('preview')->methods([
                            'peek' => Method::make(static fn (Context $context, Get $get): array => [$context->getParentRepeaterItemKey(), $context->getParentRepeaterItemIndex(), $get('alias')]),
                        ]),
                        TextInput::make('alias')->default(static fn (Get $get): string => $get('name') . '!')->required()->live()
                            ->helperText(static fn (Get $get, string $state): string => $get('name') . '/' . $state)
                            ->afterStateUpdated(static fn (Get $get, Set $set, ?string $old, string $state) => $set('log', $get('log') . "alias:{$old}:{$state};")),
                        Action::make('copy')->action(static function (Context $context, string $state, Get $get, Set $set): array {
                            $set('alias', $state);

                            return [$context->getItemKey(), $context->getItemIndex(), $get('alias')];
                        }),
                    ]),
                TextInput::make('log')->submitted(false),
            ]),
            TextInput::make('secret')->hidden()
                ->belowContent(static fn (): never => throw new RuntimeException('Hidden slot evaluated'))
                ->afterLabel(Action::make('show')->action(static fn (): string => 'Hidden')),
        ])->fillUsing(static fn (): array => ['members' => ['first' => ['name' => 'Ada']]])]);
    }

    protected static function sectionSlotsPage(): Page
    {
        $tool = static fn (): Component => (new class extends Component
        {
            public function getType(): string
            {
                return 'tool';
            }
        })->key('tool')->methods(['peek' => Method::make(static fn (Context $context): mixed => $context->get('note'))]);

        return Page::make('section-slots')->content([static::recordingForm('slots', [
            Section::make('Billing')->key('billing')->statePath('billing')
                ->afterStateUpdated(static fn (Context $context) => $context->set('event', $context->get('billing.afterHeader.echo')))
                ->afterHeader(static fn (): never => throw new RuntimeException('Replaced slot evaluated'))
                ->afterHeader(static fn (Context $context): Schema => Schema::make()->columns(2)->components($context->getString('mode') === 'empty' ? [] : [
                    TextInput::make('note')->default('Header')->required()->live()->partiallyRenderAfterStateUpdated()
                        ->afterStateUpdated(static fn (Context $context) => $context->set('echo', 'Seen ' . $context->getString('note'))),
                    TextInput::make('echo'),
                    $tool(),
                    Text::make('Plan')->content(static fn (Context $context): string => 'Plan: ' . $context->getString('../mode'))->key('status'),
                ]))
                ->footer([TextInput::make('note')->default('Footer')->required(), $tool()])
                ->schema([TextInput::make('mode')->default('monthly')->live()->partiallyRenderComponentsAfterStateUpdated(['afterHeader'])]),
            TextInput::make('event'),
            Repeater::make('rows')->defaultItems(0)->schema([
                Section::make('Row')->key('card')
                    ->afterHeader(Schema::start([TextInput::make('note')->default('Row'), $tool(), Action::make('save')->submit()]))
                    ->footer(Schema::between([
                        Text::make(static fn (Context $context): string => $context->getString('../label')),
                        ActionGroup::make('tools')->actions([
                            Action::make('inspect')->action(Method::make(static fn (Context $context): mixed => $context->get('../label'))),
                        ]),
                    ]))
                    ->schema([TextInput::make('label')]),
            ]),
            Section::make('Hidden')->key('secret')->hidden()
                ->afterHeader(static fn (): never => throw new RuntimeException('Hidden slot evaluated'))
                ->footer([$tool()]),
            (new class extends Component
            {
                public function getType(): string
                {
                    return 'section';
                }

                public function getProps(Context $context): array
                {
                    return ['heading' => 'Custom', 'description' => null];
                }
            })->key('custom')->slot('header', Schema::center([Text::make('Custom summary')])),
        ])->fillUsing(static fn (): array => ['rows' => ['i1' => ['label' => 'First']]])]);
    }

    /**
     * @param  list<Component> | Schema  $components
     * @param  array<string, mixed>  $data
     */
    protected static function encodeEmptyItems(array | Schema $components, Context $context, array &$data, string $container = ''): void
    {
        foreach (Schema::from($components)->getComponents() as $component) {
            $path = trim($container . '.' . ($component instanceof Field ? $component->getName() : $component->getStatePath()), '.');

            if ($component instanceof Field) {
                if (($schema = $component->getItemSchema()) === null) {
                    continue;
                }
                $items = Arr::get($data, $path);

                if (! is_array($items) || ! array_is_list($items)) {
                    continue;
                }

                foreach ($items as $index => $item) {
                    if ($item === []) {
                        Arr::set($data, $path . '.' . $index, (object) []);
                    } else {
                        static::encodeEmptyItems($schema, $context, $data, $path . '.' . $index);
                    }
                }
            } else {
                static::encodeEmptyItems($component->getSchema($context->at(new FormState($data), $path)), $context, $data, $path);
            }
        }
    }

    public static function match(mixed $expected, mixed $actual, string $path = '$'): void
    {
        if ($expected === '$any') {
            return;
        }

        if ($expected instanceof stdClass) {
            expect($actual)->toBeInstanceOf(stdClass::class, $path);
            $keys = array_keys(get_object_vars($expected));

            if (! ($expected->{'$etc'} ?? false)) {
                $actualKeys = array_keys(get_object_vars($actual));
                sort($keys);
                sort($actualKeys);
                expect($actualKeys)->toBe($keys, $path);
            }

            foreach (get_object_vars($expected) as $key => $value) {
                if ($key === '$etc') {
                    continue;
                }
                expect(property_exists($actual, $key))->toBeTrue($path . '.' . $key);
                static::match($value, $actual->{$key}, $path . '.' . $key);
            }
        } elseif (is_array($expected)) {
            expect($actual)->toBeArray()->toHaveCount(count($expected));

            foreach ($expected as $index => $value) {
                static::match($value, $actual[$index], $path . '.' . $index);
            }
        } else {
            expect($actual)->toBe($expected, $path);
        }
    }
}

class ConformancePost
{
    public function __construct(
        public string $id,
        public string $title,
    ) {}
}

class ConformanceEloquentPost extends Model
{
    public $timestamps = false;
}

class ConformanceMember extends Model
{
    public $timestamps = false;

    protected $table = 'conformance_members';

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(ConformanceRole::class, 'conformance_member_role', 'member_id', 'role_id')->withPivot('source');
    }
}

class ConformanceRole extends Model
{
    public $timestamps = false;

    protected $table = 'conformance_roles';
}

class ConformanceStrictData
{
    public function __construct(
        public ?string $name,
        public string $secret,
    ) {}
}

class ConformanceScore extends Entry
{
    protected int $maximum = 10;

    public function maximum(int $maximum): static
    {
        $this->maximum = $maximum;

        return $this;
    }

    public function getType(): string
    {
        return 'score';
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'maximum' => $this->maximum];
    }
}

class ConformanceNode extends Component
{
    public function __construct(
        protected string $type,
    ) {}

    public function getType(): string
    {
        return $this->type;
    }
}

class ConformanceBag extends Field
{
    public function getType(): string
    {
        return 'bag';
    }
}

class ConformanceEmptyList extends Field
{
    public function getType(): string
    {
        return 'emptyList';
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return $value ?? [];
    }
}

class ConformanceStars extends Field
{
    public function getType(): string
    {
        return 'stars';
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'most' => 5];
    }

    protected function getTypeRules(Context $context): array
    {
        return [function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            if ((! is_int($value) && ! is_float($value)) || $value != (int) $value || $value < 1 || $value > 5) {
                $fail('The ' . $this->getValidationAttribute($context) . ' field must be between 1 and 5 stars.');
            }
        }];
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value == (int) $value ? (int) $value : $value;
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $this->toBrowser($context, $value);
    }
}

class ConformanceChecklist extends Field
{
    public function getType(): string
    {
        return 'checklist';
    }

    public function getItemSchema(?Context $context = null): ?Schema
    {
        return $this->getSchema($context);
    }

    public function getItemProps(Context $context): array
    {
        return ['done' => $context->getString('entry') === 'done'];
    }
}

enum ShippingStatus: string implements HasColor, HasDescription, HasIcon, HasLabel
{
    case AwaitingPickup = 'pending';
    case Shipped = 'sent';

    public function getLabel(): ?string
    {
        return $this === self::Shipped ? 'Shipped' : null;
    }

    public function getColor(): ?string
    {
        return $this === self::Shipped ? 'success' : null;
    }

    public function getIcon(): ?string
    {
        return $this === self::Shipped ? 'heroicon-truck' : null;
    }

    public function getDescription(): string
    {
        return $this === self::Shipped ? 'On its way to the customer.' : 'Ready for the carrier to collect.';
    }
}

enum OrderStatus: string implements HasLabel
{
    case Pending = 'pending';
    case Shipped = 'shipped';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Shipped => 'Shipped',
        };
    }
}
